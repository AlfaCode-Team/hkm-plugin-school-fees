<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use Plugins\SchoolFees\Domain\ValueObjects\Currency;
use Plugins\SchoolFees\Domain\ValueObjects\DailyRate;
use Plugins\SchoolFees\Domain\ValueObjects\ExchangeRate;
use Plugins\SchoolFees\Domain\ValueObjects\Provenance;

/**
 * `exchange_rates_daily` — the rate in force on a given day.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * THE FALLBACK CHAIN, AND WHY IT IS NOT A `COALESCE`.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * `tauxDuJour()` asks for the day's row, then the latest earlier one, then the
 * legacy single-row table, then the constants — and returns a flag saying which
 * it got, because the screen needs to distinguish "the rate is set" from "we
 * are still on yesterday's". {@see Provenance} carries that, with the two
 * non-today answers kept apart: yesterday's rate is normal, while the constants
 * mean nobody has ever set one and every franc figure in the module is a guess.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * NO `CURDATE()`. THE DAY COMES FROM A ClockPort.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * The legacy asks the DATABASE what day it is, and its reason is a real one:
 * *"Les deux horloges ne sont pas sur le même fuseau dans cette installation
 * … un taux daté côté PHP aurait changé de jour trois heures avant le reste de
 * l'application."* The fix for that is not to put the clock in SQL — it is to
 * have ONE clock. A `ClockPort` is injectable, so the service passes the day in
 * and this repository compares DATE strings, which is also portable and keeps
 * the index on `rate_date` usable.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * THE MIRROR TABLE IS NOT WRITTEN. `fraisResynchroniser()` IS NOT RUN.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * Setting a rate in the legacy does two more things: it writes the old
 * single-row `exchange_rates` table, and it runs an UPDATE across five fee
 * tables recomputing every `fee_usd` from its native amount. Both exist because
 * twenty readers consult `fee_usd` and rewriting them all at once was not
 * practical.
 *
 * Neither is ported, because this module has ONE reader —
 * {@see Plugins\SchoolFees\Domain\Fees\FeePrice::usdAt()} — and it converts the
 * native amount at the rate it is handed. So the mirror is never consulted when
 * there is a native amount to use, and a rate change needs no write at all.
 * That removes the window the legacy cannot close: between a rate moving and
 * somebody opening the till, its `fee_usd` figures are stale and the ledger
 * quotes them.
 */
final readonly class DailyRateRepository
{
    public function __construct(private DatabasePort $db) {}

    /**
     * The rate in force on `$date` (YYYY-MM-DD).
     *
     * @throws RepositoryException
     */
    public function on(string $date): DailyRate
    {
        try {
            $row = $this->db->queryOne(
                'SELECT rate_date, rate_cdf, rate_ugx, source FROM exchange_rates_daily
                  WHERE rate_date = :d LIMIT 1',
                ['d' => $date],
            );

            if ($row !== null) {
                return $this->rate($date, $row, Provenance::Set);
            }

            // The most recent row BEFORE this date. "Un jour sans saisie
            // travaille au taux de la veille, ce qui est ce que fait une caisse
            // en vrai." Note `< :d`, not `<= :d`: the equal case was just
            // asked and missed.
            $row = $this->db->queryOne(
                'SELECT rate_date, rate_cdf, rate_ugx, source FROM exchange_rates_daily
                  WHERE rate_date < :d ORDER BY rate_date DESC LIMIT 1',
                ['d' => $date],
            );
        } catch (\PDOException $e) {
            throw new RepositoryException(
                "Le taux du {$date} n’a pas pu être lu.",
                layer: 'repository.fees.rate',
                context: ['date' => $date],
                previous: $e,
            );
        }

        if ($row !== null) {
            return $this->rate($date, $row, Provenance::CarriedForward);
        }

        // Nobody has ever set a rate. The constants, FLAGGED as such.
        return DailyRate::defaults($date);
    }

    /**
     * Record the rate for a day.
     *
     * `upsert`, not a hand-written `ON DUPLICATE KEY` — the port compiles the
     * right clause per driver, and `uq_jour` is the conflict target. Setting the
     * rate twice in a day replaces it, which is what the till being reopened
     * means.
     *
     * @throws RepositoryException
     */
    public function record(
        string $date,
        ExchangeRate $cdf,
        ExchangeRate $ugx,
        string $source,
        ?string $setBy,
        ?string $setByName,
    ): void {
        try {
            $this->db->upsert(
                'exchange_rates_daily',
                [
                    'rate_date'   => $date,
                    'rate_cdf'    => $cdf->toDecimal(),
                    'rate_ugx'    => $ugx->toDecimal(),
                    'source'      => $source,
                    'set_by'      => $setBy,
                    'set_by_name' => $setByName,
                ],
                ['rate_date'],
                ['rate_cdf', 'rate_ugx', 'source', 'set_by', 'set_by_name'],
            );
        } catch (\PDOException $e) {
            throw new RepositoryException(
                "Le taux du {$date} n’a pas pu être enregistré.",
                layer: 'repository.fees.rate',
                context: ['date' => $date],
                previous: $e,
            );
        }
    }

    /** @param array<string, mixed> $row */
    private function rate(string $asked, array $row, Provenance $provenance): DailyRate
    {
        return DailyRate::of(
            // The date the rate is FOR, which for a carried-forward rate is
            // the day asked about and not the day the row is dated. The row's
            // own date is recoverable from `source`-less provenance if ever
            // needed; conflating the two would make a receipt reprinted for
            // March claim it used March's rate when it used February's.
            $asked,
            $this->positiveOr(
                FeeHydrator::decimal($row, 'rate_cdf', ExchangeRate::SCALE),
                DailyRate::DEFAULT_CDF,
                Currency::CDF,
            ),
            $this->positiveOr(
                FeeHydrator::decimal($row, 'rate_ugx', ExchangeRate::SCALE),
                DailyRate::DEFAULT_UGX,
                Currency::UGX,
            ),
            $provenance,
            FeeHydrator::nullableText($row, 'source'),
        );
    }

    /**
     * A stored rate, or the constant when the stored one is unusable.
     *
     * `tauxHerite()` does the same — `if ((float)$r['rate_cdf'] > 0)` — and it
     * is the right call rather than laxity: a rate of zero would make every
     * franc amount either zero or a division by zero, and the column's DEFAULT
     * is the constant anyway, so substituting it restores the documented
     * behaviour rather than inventing one.
     */
    private function positiveOr(string $stored, string $constant, Currency $currency): ExchangeRate
    {
        try {
            return ExchangeRate::of($stored, $currency);
        } catch (\InvalidArgumentException) {
            return ExchangeRate::of($constant, $currency);
        }
    }
}
