<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\ValueObjects;

/**
 * The receipt number. `payments.payment_id`.
 *
 * ══════════════════════════════════════════════════════════════════════════
 *  TEN RANDOM DIGITS, NO UNIQUENESS CHECK, NO UNIQUE KEY.
 * ══════════════════════════════════════════════════════════════════════════
 *
 * `addPayment.php`, in one line:
 *
 *     $paymentId = str_pad((string) random_int(0, 9999999999), 10, '0', STR_PAD_LEFT);
 *
 * and then it inserts. There is no `SELECT` to see whether the number is taken,
 * and no `UNIQUE KEY` on the column anywhere in the tree — eleven
 * `ALTER TABLE payments` statements add columns and two indexes, none unique.
 *
 * This is the receipt number a parent is given, the key
 * `deletePayment.php` and `restorePayment.php` address a row by, the value
 * `export_receipt_pdf.php` prints, and the column
 * `payment_groups.payment_id` joins to. A duplicate is not cosmetic.
 *
 * The collision probability is the birthday problem over 10^10, and the table
 * is NOT scoped per school, so every school in an installation draws from one
 * space:
 *
 *     10 000 payments  →  ~0.5 %
 *     50 000 payments  →  ~12 %
 *     100 000 payments →  ~39 %
 *
 * Computed as `1 − exp(−n²/2N)` and verified by simulation in
 * {@see tests/Unit/PaymentIdTest}, because a probability quoted in a comment
 * nobody can run is a probability nobody should believe.
 *
 * What a collision does, in order: the INSERT succeeds; two live rows now carry
 * one receipt number; `deletePayment.php`'s `WHERE payment_id = :pid` bins
 * whichever the engine returns first; the receipt PDF prints one pupil's
 * payment under the other pupil's number; and `payment_groups`' `uq_pg
 * (group_id, payment_id)` — the ONE unique key in this corner of the schema —
 * silently refuses the second row of a group.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * THE FIX IS THE UNIQUE KEY, NOT A LONGER ID.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * The format stays TEN DIGITS, because a parent reads this number off a slip
 * and quotes it on the phone, and because every historical row has it. What
 * changes is that `uq_payment_id` now exists, so a collision is a failed INSERT
 * that {@see Plugins\SchoolFees\Application\Services\PaymentService} retries
 * with a fresh number — bounded, and loud if the bound is reached. Ten digits
 * with a unique key is fine; ten digits without one is the defect.
 *
 * `random_int` is kept over a sequence on purpose: a receipt number that
 * increments tells a parent how many payments the school took today, and a
 * guessable one lets anybody enumerate receipts on an endpoint that takes the
 * id directly.
 */
final readonly class PaymentId
{
    public const LENGTH = 10;

    /**
     * Exactly ten digits, anchored with \A and \z.
     *
     * NOT `^...$`: PCRE's `$` matches immediately before a trailing newline, so
     * `^\d{10}$` accepts `"1234567890\n"`. That string then round-trips through
     * a VARCHAR, a URL and a PDF as a different value from the one it compares
     * equal to. Measured in school.expenses, which had the same bug in
     * `ExpenseId` until a test found it.
     */
    public const PATTERN = '/\A\d{10}\z/';

    private function __construct(public string $value) {}

    /** @throws \InvalidArgumentException */
    public static function of(string $value): self
    {
        $value = trim($value);

        if (preg_match(self::PATTERN, $value) !== 1) {
            throw new \InvalidArgumentException(
                "Numéro de reçu invalide : « {$value} ». Attendu exactement "
                . self::LENGTH . ' chiffres.',
            );
        }

        return new self($value);
    }

    /**
     * A fresh number. `addPayment.php`'s formula, unchanged.
     *
     * `random_int` and not `mt_rand`: this value is handed to a parent and
     * accepted back on an endpoint, so it must not be predictable from another
     * receipt issued the same second.
     */
    public static function generate(): self
    {
        return new self(str_pad(
            (string) random_int(0, 9_999_999_999),
            self::LENGTH,
            '0',
            STR_PAD_LEFT,
        ));
    }

    /**
     * A number that came out of a stored row.
     *
     * Rows predating any validation may hold something else — the column has no
     * constraint — so this does not refuse. A row whose id cannot be read is
     * still money the school received, and losing it from every total to
     * enforce a format would be the more expensive answer.
     */
    public static function stored(?string $value): self
    {
        return new self(trim((string) $value));
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
