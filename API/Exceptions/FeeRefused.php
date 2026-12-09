<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\API\Exceptions;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\HttpStatusAware;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use Plugins\SchoolFees\Domain\Exceptions\FeeRuleViolation;

/**
 * A fee or payment rule refused the request, carried across the module
 * boundary with the status the rule chose.
 *
 * `HttpStatusAware` is the seam that makes this work: `ErrorStage` consults
 * `httpStatus()` before it falls back to the exception class's default, so a
 * `ServiceException` — normally a 422 or a 500 — can answer 409 for a conflict
 * and 404 for a missing row without a subclass per status.
 *
 * WHY THE STATUS BELONGS ON THE REFUSAL. "This amount is not a number" is a
 * malformed request the caller can fix (422); "this payment is already in the
 * bin" is a conflict with a state the caller could not have known (409);
 * "receipt 1234567890 does not exist" is a 404. Deciding that at the catch site
 * means every catch site has to re-derive it, and the eleventh one gets it
 * wrong — which in practice means a legitimate refusal surfacing as a 500 and
 * being read as a fault in the module.
 */
final class FeeRefused extends ServiceException implements HttpStatusAware
{
    private function __construct(
        string $message,
        private readonly int $status,
        string $reasonCode,
        ?\Throwable $previous = null,
    ) {
        parent::__construct(
            $message,
            layer: 'service.fees',
            context: ['reason' => $reasonCode],
            previous: $previous,
        );
    }

    public static function from(FeeRuleViolation $violation): self
    {
        return new self(
            $violation->getMessage(),
            $violation->status,
            $violation->reasonCode,
            $violation,
        );
    }

    /**
     * A value object refused its input — always a malformed request.
     *
     * Reaching `ErrorStage` untranslated, an `InvalidArgumentException` is a
     * 500: the kernel cannot know that "Devise inconnue : EUR" is the caller's
     * fault rather than the module's. The message is passed through because
     * these are written to be read by the accountant, in French, naming the
     * value that was refused.
     */
    public static function malformed(string $message, ?\Throwable $previous = null): self
    {
        return new self($message, 422, 'fees.malformed', $previous);
    }

    /**
     * The caller is identified and may not make this change. 403.
     *
     * The legacy refused the same callers with a 403 from `_auth_guard.php`
     * (`elimu_require_accounter_access`), a JSON body and an exit.
     */
    public static function forbidden(string $message, string $reasonCode): self
    {
        return new self($message, 403, $reasonCode);
    }

    /** A dependency this operation needs is not wired. 503, never a silent write to nowhere. */
    public static function unavailable(string $message): self
    {
        return new self($message, 503, 'fees.unavailable');
    }

    public function httpStatus(): int
    {
        return $this->status;
    }
}
