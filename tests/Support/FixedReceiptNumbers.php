<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Tests\Support;

use Plugins\SchoolFees\Application\Contracts\ReceiptNumbers;
use Plugins\SchoolFees\Domain\ValueObjects\PaymentId;

/**
 * Receipt numbers a test chooses.
 *
 * The reason {@see ReceiptNumbers} is a seam at all: a collision in ten random
 * digits happens about once in 10^10 draws, so a test that waits for a real one
 * never finishes — and an untested retry on a money write is a retry that might
 * loop forever, might lose the amount, or might silently give up. Handing out
 * the SAME number twice makes the branch run in microseconds.
 */
final class FixedReceiptNumbers implements ReceiptNumbers
{
    /** @var list<string> */
    private array $queue;

    private int $issued = 0;

    /** @param list<string> $numbers handed out in order, then the last repeats */
    public function __construct(array $numbers)
    {
        $this->queue = $numbers;
    }

    public function next(): PaymentId
    {
        $value = $this->queue[$this->issued]
            ?? $this->queue[count($this->queue) - 1]
            ?? '0000000001';

        $this->issued++;

        return PaymentId::of($value);
    }

    public function issued(): int
    {
        return $this->issued;
    }
}
