<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\ValueObjects;

/**
 * The exchange rate in force on one day, and how it got there.
 *
 * `exchange_rates_daily`, one row per day, set by the accountant when they open
 * the till. The legacy's `tauxDuJour()` is the model, including its fallback
 * chain and — importantly — its `exact` flag.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * THE FALLBACK CHAIN IS FOUR DEEP, AND WHICH RUNG YOU LANDED ON MATTERS.
 * ──────────────────────────────────────────────────────────────────────────
 *
 *   1. today's row                       {@see Provenance::Set}
 *   2. the most recent row BEFORE today  {@see Provenance::CarriedForward}
 *   3. the module-wide defaults          {@see Provenance::Default}
 *
 * The legacy has a fourth rung between 2 and 3 — the single-row legacy
 * `exchange_rates` table — which this port does not have, because it does not
 * carry that mirror. See the `exchange_rates_daily` migration for why.
 *
 * Rung 2 is not a degradation, it is correct behaviour, and the legacy says so:
 * *"un jour sans saisie travaille au taux de la veille, ce qui est ce que fait
 * une caisse en vrai."* A till that has not been opened is still working at
 * yesterday's rate.
 *
 * Rung 3 is different in kind, and this is why `provenance` is on the object
 * rather than discarded. CDF 2800 / UGX 3700 are HARD-CODED CONSTANTS from
 * `tauxDefauts()`. Reaching them means the school has never once set a rate, so
 * every franc amount in the module is being converted at a number nobody chose.
 * The legacy returns it indistinguishably from a real rate; here a caller can
 * ask, and the fee screens can say "taux par défaut" instead of implying the
 * figure was agreed.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * WHY NOT A ClockPort: this object is handed its date; it does no arithmetic on
 * instants. The REPOSITORY needs the clock, to know which day to ask for — and
 * the legacy makes that call explicitly and for a reason worth keeping: *"Les
 * deux horloges ne sont pas sur le même fuseau dans cette installation … un
 * taux daté côté PHP aurait changé de jour trois heures avant le reste de
 * l'application."* It asks the DATABASE (`SELECT CURDATE()`). This port injects
 * a `ClockPort` instead, which is the same decision made explicit and testable;
 * what it must not do is let PHP's default timezone decide silently.
 */
final readonly class DailyRate
{
    /** `tauxDefauts()`: the constants a school that never set a rate gets. */
    public const DEFAULT_CDF = '2800.0000';
    public const DEFAULT_UGX = '3700.0000';

    private function __construct(
        public string $date,
        public ExchangeRate $cdf,
        public ExchangeRate $ugx,
        public Provenance $provenance,
        /** 'saisi' | 'report' | 'marche' — only meaningful when Set. */
        public ?string $source = null,
    ) {}

    public static function of(
        string $date,
        ExchangeRate $cdf,
        ExchangeRate $ugx,
        Provenance $provenance,
        ?string $source = null,
    ): self {
        if ($cdf->currency !== Currency::CDF) {
            throw new \InvalidArgumentException(
                'Le taux CDF doit porter la devise CDF, reçu ' . $cdf->currency->value . '.',
            );
        }

        if ($ugx->currency !== Currency::UGX) {
            throw new \InvalidArgumentException(
                'Le taux UGX doit porter la devise UGX, reçu ' . $ugx->currency->value . '.',
            );
        }

        return new self($date, $cdf, $ugx, $provenance, $source);
    }

    /** The hard-coded constants. Reaching these is a fact worth reporting. */
    public static function defaults(string $date): self
    {
        return new self(
            $date,
            ExchangeRate::of(self::DEFAULT_CDF, Currency::CDF),
            ExchangeRate::of(self::DEFAULT_UGX, Currency::UGX),
            Provenance::Default,
        );
    }

    /** The rate for one currency. USD is parity and needs no row. */
    public function for(Currency $currency): ExchangeRate
    {
        return match ($currency) {
            Currency::USD => ExchangeRate::parity(),
            Currency::CDF => $this->cdf,
            Currency::UGX => $this->ugx,
        };
    }

    /** Convert a native amount to dollars at this day's rate. */
    public function toUsd(Money $amount): Usd
    {
        return $this->for($amount->currency)->toUsd($amount);
    }

    /** Did a human actually set a rate for the day this was asked about? */
    public function wasSetForTheDay(): bool
    {
        return $this->provenance === Provenance::Set;
    }

    /** Is the school running on constants nobody chose? */
    public function isDefaulted(): bool
    {
        return $this->provenance === Provenance::Default;
    }
}
