<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\ValueObjects;

/**
 * The three currencies the schema accepts.
 *
 * A CLOSED SET, matching `ENUM('USD','CDF','UGX')` on `payments`, every fee
 * table and `salaries`. `addPayment.php` normalises anything unrecognised to
 * 'USD' and says nothing:
 *
 *     if (!in_array($currency, ['USD', 'CDF', 'UGX'], true)) $currency = 'USD';
 *
 * That is a silent reinterpretation of an amount. A request carrying 'EUR'
 * meant the operator typed a figure in euros, and recording it as the same
 * number of DOLLARS is a real error in the school's books — the opposite of
 * safe, because the figure looks plausible. {@see tryFrom()} keeps the lenient
 * reading where a MISSING value genuinely means "the default"; a value that is
 * present and unknown is refused by {@see fromInput()}.
 *
 * USD is first because it is the canonical unit, and `addPayment.php` states
 * the contract: *"All monetary values (payment, balance) are stored in USD. The
 * currency column records which currency the accountant used so the UI can
 * reconstruct the display amount."* The native figure is never stored on a
 * payment at all — only the currency it was handed over in — so a receipt is
 * reprinted by multiplying back up, which is why the rate of the day the
 * payment was received has to stay retrievable. {@see DailyRate}.
 */
enum Currency: string
{
    case USD = 'USD';
    case CDF = 'CDF';
    case UGX = 'UGX';

    /**
     * Read a currency the caller supplied.
     *
     * An absent or empty value takes the school's canonical unit. A PRESENT
     * but unrecognised one is refused rather than coerced.
     *
     * @throws \InvalidArgumentException
     */
    public static function fromInput(?string $raw): self
    {
        $text = strtoupper(trim((string) $raw));

        if ($text === '') {
            return self::USD;
        }

        return self::tryFrom($text) ?? throw new \InvalidArgumentException(
            "Devise inconnue : {$text}. Les devises acceptées sont USD, CDF et UGX.",
        );
    }

    /**
     * Read a currency that came out of the database.
     *
     * Falls back to USD, because the column's ENUM already constrains it and
     * an unreadable value here means the row predates a schema change rather
     * than that someone typed something wrong. Refusing would make one bad row
     * unreadable instead of merely wrong.
     */
    public static function stored(?string $raw): self
    {
        return self::tryFrom(strtoupper(trim((string) $raw))) ?? self::USD;
    }

    /** Is this already the canonical unit, so no conversion is needed? */
    public function isCanonical(): bool
    {
        return $this === self::USD;
    }
}
