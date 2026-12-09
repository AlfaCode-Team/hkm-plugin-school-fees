<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\Ledger;

use Plugins\SchoolFees\Domain\Entities\Payment;
use Plugins\SchoolFees\Domain\ValueObjects\Usd;

/**
 * Money received, totalled — the figure `school.expenses` gates spending on.
 *
 * ══════════════════════════════════════════════════════════════════════════
 *  THE LEGACY HAS TWO OF THESE AND THEY DISAGREE IN THREE WAYS.
 * ══════════════════════════════════════════════════════════════════════════
 *
 *                      `exp_treasury()`              `accounter_dash.php:29`
 *                      the spending ceiling          the head teacher's KPI
 *   ─────────────────────────────────────────────────────────────────────────
 *   precision          CAST(... DECIMAL(18,4))       CAST(... DECIMAL(10,2))
 *   status filter      NOT IN ('deleted','cancelled') = 'active'
 *   individual types   included                      EXCLUDED ($excluIndv)
 *
 * Three independent differences, so the two numbers are not "the same figure
 * rounded differently" — they are different quantities with the same name on
 * the same screen.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * WHICH ONE IS RIGHT, AND WHY THE LEGACY KNOWS.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * `exp_treasury()`'s docblock records its own bug fix:
 *
 *   *"'archived' payments were excluded. Archiving files away a past school
 *   year; it is not a reversal, and the money was still received. One school
 *   read as $58 collected against $99,038 actually taken in, which silently
 *   refused every expense above fifty dollars."*
 *
 * So the archived-payments bug was found, understood, and fixed — in ONE of the
 * two places. `accounter_dash.php` still filters `status = 'active'`, so the
 * head teacher's "Total encaissé" is still the $58 figure while the spending
 * ceiling is the $99,038 one.
 *
 * This port has one answer, {@see Payment::countsAsCollected()}, and it is the
 * treasury's. The two divergences that follow from choosing it:
 *
 *   • an ARCHIVED payment counts. It was received.
 *   • a payment of an `is_individual` fee type counts. The dashboard excludes
 *     those so its per-class figures add up to its total; a treasury that
 *     excluded them would let a school spend money it had taken in.
 *
 * Both are measured against the legacy's own SQL on identical rows in
 * {@see tests/Integration/CollectedTotalTest}.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * AND THE PRECISION, WHICH IS A SEPARATE DEFECT FROM THE FILTERS.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * `CAST(payment AS DECIMAL(10,2))` ROUNDS each row to the cent BEFORE adding
 * it. Payments are stored to eight places — `round($paymentUSD, 8)` — because
 * a franc amount divided by a rate does not land on a cent. So the dashboard
 * total is off by up to half a cent per row, in whichever direction each row
 * happens to round, and `DECIMAL(18,4)` is off by up to half a hundredth of a
 * cent. Neither is the sum of what was received.
 *
 * This class sums EXACT INTEGERS, in PHP, over rows the repository returns
 * individually. That is the expensive choice — one row per payment instead of
 * one aggregate — and it is made deliberately: the figure decides whether a
 * school may spend, and a SQL `SUM` over a `DECIMAL` is exact on MySQL and
 * drifting on SQLite, so the error would be invisible in production and only
 * visible in the test suite. Wrong way round.
 */
final readonly class CollectedTotal
{
    private function __construct(
        public Usd $total,
        public int $payments,
        public int $excluded,
    ) {}

    /** @param iterable<Payment> $payments every payment on file */
    public static function over(iterable $payments): self
    {
        $total    = Usd::zero();
        $counted  = 0;
        $excluded = 0;

        foreach ($payments as $payment) {
            if (! $payment->countsAsCollected()) {
                $excluded++;
                continue;
            }

            $total = $total->plus($payment->amount());
            $counted++;
        }

        return new self($total, $counted, $excluded);
    }

    /**
     * Total the narrow rows the repository returns, without hydrating entities.
     *
     * This is the one query whose row count scales with the school's entire
     * history, so building a {@see Payment} per row to add up one column would
     * be the expensive mistake. The filter is the SAME rule as
     * {@see Payment::countsAsCollected()} — stated twice, which is a cost, and
     * cheaper than the alternative. {@see tests/Unit/CollectedTotalTest} pins
     * the two against each other over every combination of the two columns, so
     * they cannot drift silently.
     *
     * @param iterable<array{payment: string, status: string, record_state: string}> $rows
     */
    public static function fromRows(iterable $rows): self
    {
        $total    = Usd::zero();
        $counted  = 0;
        $excluded = 0;

        foreach ($rows as $row) {
            if (! self::rowCounts($row['status'], $row['record_state'])) {
                $excluded++;
                continue;
            }

            $total = $total->plus(Usd::stored($row['payment']));
            $counted++;
        }

        return new self($total, $counted, $excluded);
    }

    /** The rule, on raw column values. Mirrors Payment::countsAsCollected(). */
    public static function rowCounts(string $status, string $recordState): bool
    {
        if (strtolower(trim($recordState)) === 'trashed') {
            return false;
        }

        return ! in_array(strtolower(trim($status)), ['deleted', 'cancelled'], true);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'collected' => $this->total->toDecimal(),
            'payments'  => $this->payments,
            // Named so a reader can tell "no money came in" from "every row
            // was binned", which the legacy's bare total cannot.
            'excluded'  => $this->excluded,
        ];
    }
}
