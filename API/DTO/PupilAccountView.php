<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\API\DTO;

use Plugins\SchoolFees\Domain\Ledger\PupilAccount;

/**
 * What a pupil owes, derived.
 *
 * `printed_balance` and `printed_drift` are carried because a parent holding a
 * receipt is entitled to find its figure in the system, and because a non-zero
 * drift is worth a school knowing about — it means a price changed since the
 * receipt, or the browser's arithmetic differed from the schedule's, or a
 * figure was posted that the schedule never produced. The module cannot tell
 * which, so it reports rather than reconciles.
 *
 * Both are null for a pupil with no payments on file, which is NOT a drift of
 * zero: there is nothing to compare against.
 */
final readonly class PupilAccountView
{
    /** @param array<string, array{charged: string, paid: string, outstanding: string}> $byType */
    private function __construct(
        public string $studentId,
        public string $className,
        public string $charged,
        public string $paid,
        public string $outstanding,
        public bool $settled,
        public bool $overpaid,
        public array $byType,
        public ?string $printedBalance,
        public ?string $printedDrift,
    ) {}

    public static function from(PupilAccount $account): self
    {
        $raw = $account->toArray();

        /** @var array<string, array{charged: string, paid: string, outstanding: string}> $byType */
        $byType = [];
        foreach (array_keys($account->chargedByType()) as $type) {
            $byType[$type] = [
                'charged'     => $account->chargedByType()[$type]->toDecimal(),
                'paid'        => ($account->paidByType()[$type] ?? null)?->toDecimal() ?? '0.00000000',
                'outstanding' => $account->outstandingFor($type)->toDecimal(),
            ];
        }

        return new self(
            studentId: $account->studentId,
            className: $account->className,
            charged: $account->charged->toDecimal(),
            paid: $account->paid->toDecimal(),
            outstanding: $account->outstanding()->toDecimal(),
            settled: $account->isSettled(),
            overpaid: $account->isOverpaid(),
            byType: $byType,
            printedBalance: $raw['printed_balance'],
            printedDrift: $raw['printed_drift'],
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'student_id'      => $this->studentId,
            'class_level'     => $this->className,
            'charged'         => $this->charged,
            'paid'            => $this->paid,
            'outstanding'     => $this->outstanding,
            'settled'         => $this->settled,
            'overpaid'        => $this->overpaid,
            'by_type'         => $this->byType,
            'printed_balance' => $this->printedBalance,
            'printed_drift'   => $this->printedDrift,
        ];
    }
}
