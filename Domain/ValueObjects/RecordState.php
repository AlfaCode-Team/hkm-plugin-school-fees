<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\ValueObjects;

/**
 * Is the payment in the books, or in the bin? `ENUM('live','trashed')`.
 *
 * IT IS NOT THE SAME QUESTION AS `status`, and the legacy is emphatic about
 * that, in the ALTER that adds it:
 *
 *   *"`record_state` is deliberately NOT `status`. `status` already answers
 *   'active or archived?'; this answers a different question — 'is this row in
 *   the bin?' — and the two are read together everywhere money is totalled.
 *   Deleting a payment now flips this flag and stores WHY, instead of dropping
 *   the row, so the history survives and the reason can be shown in the bin."*
 *
 * So the two columns are orthogonal and both are consulted on every total: an
 * ARCHIVED payment is money the school received in a past year, a TRASHED one
 * is a mistake that was undone. {@see Plugins\SchoolFees\Domain\Entities
 * \Payment::countsAsCollected()} is the one place that combines them, and its
 * docblock records that the legacy combines them two different ways.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * THERE IS NO PURGE. A PAYMENT IS NEVER DESTROYED.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * `school.expenses` has three verbs — trash, restore, purge — because a
 * dépense is the school's own decision and a mistaken one can be erased by the
 * administrator. A PAYMENT is a receipt issued to a parent. The parent holds
 * the slip; the school cannot unilaterally decide the transaction left no
 * record. So `restore()` exists and nothing deletes.
 *
 * `restorePayment.php` in the legacy agrees by omission: there is a
 * `deletePayment.php` (which trashes) and a `restorePayment.php`, and no purge
 * endpoint for payments at all — while `deleteExpense.php` has one.
 */
enum RecordState: string
{
    case Live    = 'live';
    case Trashed = 'trashed';

    public static function stored(?string $raw): self
    {
        return self::tryFrom(strtolower(trim((string) $raw))) ?? self::Live;
    }

    public function isLive(): bool
    {
        return $this === self::Live;
    }
}
