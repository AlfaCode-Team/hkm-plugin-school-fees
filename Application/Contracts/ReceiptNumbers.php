<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Application\Contracts;

use Plugins\SchoolFees\Domain\ValueObjects\PaymentId;

/**
 * Mints receipt numbers.
 *
 * A seam for two reasons, and the second is the one that matters here.
 *
 * FIRST, `random_int()` is not available to a Domain class under the import
 * rule, and that constraint is right rather than merely binding: a value object
 * that mints its own identity needs a second constructor that does not, so a
 * stored row can be rebuilt.
 *
 * SECOND, AND THE REASON THIS INTERFACE EXISTS RATHER THAN A STATIC CALL: the
 * duplicate-receipt-number retry in
 * {@see Plugins\SchoolFees\Application\Services\FeeService::receivePayment()}
 * is unreachable in a test unless the numbers can be FIXED. A collision in ten
 * random digits happens once in 10^10 draws, so a test that waits for a real
 * one never finishes — and an untested retry on a money write is a retry that
 * might loop, might lose the amount, or might silently give up. With this seam
 * a fake returns the same number twice and the branch runs.
 *
 * The format itself is `addPayment.php`'s and is kept — ten digits, because a
 * parent reads this number off a slip and quotes it on the phone. What changed
 * is the `uq_payment_id` key behind it; see {@see PaymentId} for what a
 * collision did without one.
 */
interface ReceiptNumbers
{
    public function next(): PaymentId;
}
