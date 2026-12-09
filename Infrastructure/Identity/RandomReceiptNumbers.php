<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Infrastructure\Identity;

use Plugins\SchoolFees\Application\Contracts\ReceiptNumbers;
use Plugins\SchoolFees\Domain\ValueObjects\PaymentId;

/**
 * Ten random digits, `addPayment.php`'s formula unchanged.
 *
 * `random_int` and not `mt_rand`: the number is handed to a parent and accepted
 * back on an endpoint that addresses a row by it, so it must not be predictable
 * from another receipt issued the same second. The legacy already uses
 * `random_int` here and is right to.
 */
final readonly class RandomReceiptNumbers implements ReceiptNumbers
{
    public function next(): PaymentId
    {
        return PaymentId::generate();
    }
}
