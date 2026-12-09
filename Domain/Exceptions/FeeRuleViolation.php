<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\Exceptions;

/**
 * A fee or payment rule said no.
 *
 * Domain-layer, so it extends PHP's own `\DomainException` and imports nothing
 * — `Domain/` imports nothing outside `Domain/`, and that includes the kernel's
 * exception hierarchy. {@see Plugins\SchoolFees\Application\Services
 * \PaymentService} translates it at the boundary.
 *
 * `$reasonCode` is NOT named `$code`. `\Exception` already has a `$code`
 * property, typed `int`, and shadowing it with a string is a fatal in PHP 8 —
 * found the hard way in `school.expenses`' `ExpenseRuleViolation`.
 *
 * The STATUS lives on the violation rather than on the service, because the
 * distinction is a property of the rule: "this amount is not a number" is a
 * malformed request (422) and "this payment is already in the bin" is a
 * conflict with a state the caller could not have known (409). Deciding that at
 * the catch site means every catch site has to re-derive it.
 */
final class FeeRuleViolation extends \DomainException
{
    private function __construct(
        string $message,
        public readonly int $status,
        public readonly string $reasonCode,
    ) {
        parent::__construct($message);
    }

    /** The request cannot be honoured as stated. */
    public static function invalid(string $message, string $reasonCode = 'fees.invalid'): self
    {
        return new self($message, 422, $reasonCode);
    }

    /** The row is not in a state where this is possible. */
    public static function conflict(string $message, string $reasonCode = 'fees.conflict'): self
    {
        return new self($message, 409, $reasonCode);
    }

    /** Asked for something that is not there. */
    public static function missing(string $message, string $reasonCode = 'fees.not_found'): self
    {
        return new self($message, 404, $reasonCode);
    }
}
