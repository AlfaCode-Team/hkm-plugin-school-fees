<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\API\DTO;

/**
 * One page of the payments ledger.
 *
 * `has_more` is derived from total, page and per_page, never stored, so it
 * cannot disagree with them. `per_page` is the size the repository ACTUALLY
 * served after clamping — a pager computed from a size the query did not use
 * reaches page counts that do not exist.
 */
final readonly class PaymentLedgerPageView
{
    /** @param list<PaymentRowView> $rows */
    private function __construct(
        public array $rows,
        public int $total,
        public int $page,
        public int $perPage,
    ) {}

    /** @param list<PaymentRowView> $rows */
    public static function of(array $rows, int $total, int $page, int $perPage): self
    {
        return new self($rows, $total, $page, $perPage);
    }

    public function hasMore(): bool
    {
        return $this->page * $this->perPage < $this->total;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'rows'     => array_map(static fn (PaymentRowView $r): array => $r->toArray(), $this->rows),
            'total'    => $this->total,
            'page'     => $this->page,
            'per_page' => $this->perPage,
            'has_more' => $this->hasMore(),
        ];
    }
}
