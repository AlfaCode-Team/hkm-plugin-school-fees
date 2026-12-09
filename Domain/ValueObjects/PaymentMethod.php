<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\ValueObjects;

/**
 * How the money physically moved. `ENUM('cash','bank','mobile','cheque','other')`.
 *
 * `payments.payment_method`, added with its reason stated: *"Defaults to 'cash',
 * which is what every payment recorded before this existed effectively was — so
 * no historical row changes meaning. Anything other than cash carries a
 * reference (transaction id, numéro mobile money, numéro de chèque) so the
 * entry can be reconciled with the bank."*
 *
 * Unlike {@see Currency}, coercing an unknown value to the default is harmless
 * and so is kept from `addPayment.php`'s `in_array(...) ? : 'cash'`: the method
 * is a label on a movement, not a multiplier on its value. Getting it wrong
 * mislabels one row; getting a currency wrong misprices it.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * THE COLUMN WAS DEAD FOR TEN WEEKS AND THE LEGACY SAYS SO.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * `addPayment.php` carries the confession beside the fix:
 *
 *   *"Read from $body (the decoded request). Until 2026-11-03 this read an
 *   undefined $data, so every payment since 2026-08-23 was filed as cash with
 *   no reference, whatever the accountant chose."*
 *
 * Ten weeks of bank transfers and mobile money recorded as cash, with the
 * selector on screen working perfectly. Worth keeping next to the enum because
 * it is what a reconciliation against that period will find, and because the
 * shape of the bug — a typo'd variable name inside a `??` that makes the
 * expression harmless-looking and always-default — is one `declare(strict_types)`
 * does not catch and a linter reports as an undefined variable nobody read.
 */
enum PaymentMethod: string
{
    case Cash   = 'cash';
    case Bank   = 'bank';
    case Mobile = 'mobile';
    case Cheque = 'cheque';
    case Other  = 'other';

    public static function fromInput(?string $raw): self
    {
        return self::tryFrom(strtolower(trim((string) $raw))) ?? self::Cash;
    }

    public function label(): string
    {
        return match ($this) {
            self::Cash   => 'Espèces',
            self::Bank   => 'Banque',
            self::Mobile => 'Mobile money',
            self::Cheque => 'Chèque',
            self::Other  => 'Autre',
        };
    }
}
