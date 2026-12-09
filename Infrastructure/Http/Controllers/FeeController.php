<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Infrastructure\Http\Controllers;

use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Request;
use AlfacodeTeam\PhpServicePlatform\Kernel\Http\Response;
use Plugins\SchoolFees\API\Contracts\SchoolFeesContract;
use Plugins\SchoolFees\Infrastructure\Http\LedgerQuery;

/**
 * HTTP for fees and the payments ledger. Translation only.
 *
 * NO REFUSAL IS CAUGHT HERE. Every one is a
 * {@see \Plugins\SchoolFees\API\Exceptions\FeeRefused}, which implements
 * `HttpStatusAware`, so `ErrorStage` reads the status off the exception and
 * renders the kernel's error envelope. A try/catch per method would be a
 * second mapping to keep in step with the first.
 *
 * That is a real change from the legacy. `addPayment.php` ends with
 *
 *     catch (PDOException $e) {
 *         http_response_code(500);
 *         echo json_encode(['error' => $e->getMessage()]);
 *     }
 *
 * which returns the driver's text — and on a prepared-statement failure the SQL
 * with it, table and column names included — straight to the browser, on the
 * endpoint that handles money. The envelope says what went wrong without
 * saying how the query was written.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * WHAT THE REQUEST IS NOT ALLOWED TO DECIDE.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * Three fields `addPayment.php` reads from the body are NOT read here, and
 * each one is a hole:
 *
 *   `balance`      the pupil's outstanding figure. Taken from the body there,
 *                  derived by the service here — the central fix of this port.
 *   `types_count`  decides whether a payment of ZERO is allowed
 *                  (`$zeroAutorise = $typesCount > 1`). Anyone can post
 *                  `types_count: 2` and record a payment of nothing. Here the
 *                  flag comes from whether the service is writing a group.
 *   `notify`       suppresses the parent's notification
 *                  (`!array_key_exists('notify', $body) || (bool)$body['notify']`).
 *                  A payment can be recorded with no alert to the family, at
 *                  the caller's discretion. Not accepted; notification is the
 *                  project's concern on its own seam.
 */
final class FeeController
{
    public function __construct(
        private readonly SchoolFeesContract $fees,
    ) {}

    public function fee(Request $request): Response
    {
        return Response::json($this->fees->feeFor(
            (string) $request->input('student_id', ''),
            (string) $request->input('class_level', ''),
            (string) $request->input('fee_type', ''),
            $request->filled('term') ? $request->integer('term') : null,
        )->toArray());
    }

    public function account(Request $request, string $studentId): Response
    {
        return Response::json($this->fees->accountFor(
            $studentId,
            (string) $request->input('class_level', ''),
            self::labels($request->input('fee_types')),
        )->toArray());
    }

    public function store(Request $request): Response
    {
        $view = $this->fees->receivePayment(
            studentId: (string) $request->input('student_id', ''),
            className: (string) $request->input('class_level', ''),
            feeType: (string) $request->input('fee_type', 'Minerval'),
            // A STRING, never `$request->float()`. The amount travels from the
            // browser to a DECIMAL(15,8) column, and a float in the middle
            // rounds at PHP's `precision` of 14 significant digits — which for
            // a franc amount divided by a rate is exactly where the eighth
            // decimal place lives.
            amountUsd: (string) $request->input('amount', '0'),
            months: self::months($request->input('months')),
            feeTypes: self::labels($request->input('fee_types')),
            currency: (string) $request->input('currency', 'USD'),
            method: (string) $request->input('method', 'cash'),
            reference: (string) $request->input('reference', ''),
            schoolYear: $request->filled('school_year')
                ? (string) $request->input('school_year')
                : null,
            familyBatchId: $request->filled('family_batch_id')
                ? (string) $request->input('family_batch_id')
                : null,
        );

        return Response::created($view->toArray(), location: '/api/fees/payments/' . $view->paymentId);
    }

    /** GET /api/fees/payments — the ledger list. Filters are read by {@see LedgerQuery}. */
    public function payments(Request $request): Response
    {
        return Response::json($this->fees->ledger(
            LedgerQuery::fromRequest($request),
            $request->integer('page') ?: 1,
            LedgerQuery::PER_PAGE,
        )->toArray());
    }

    public function show(Request $request, string $paymentId): Response
    {
        return Response::json($this->fees->payment($paymentId)->toArray());
    }

    public function history(Request $request, string $studentId): Response
    {
        return Response::json([
            'payments' => array_map(
                static fn ($view): array => $view->toArray(),
                $this->fees->paymentsFor($studentId),
            ),
        ]);
    }

    public function trash(Request $request, string $paymentId): Response
    {
        return Response::json($this->fees->trashPayment(
            $paymentId,
            (string) $request->input('reason', ''),
        )->toArray());
    }

    public function restore(Request $request, string $paymentId): Response
    {
        return Response::json($this->fees->restorePayment($paymentId)->toArray());
    }

    public function collected(Request $request): Response
    {
        return Response::json($this->fees->collected(
            $request->filled('school_year') ? (string) $request->input('school_year') : null,
        )->toArray());
    }

    public function currency(Request $request): Response
    {
        return Response::json(['currency' => $this->fees->schoolCurrency()]);
    }

    public function changeCurrency(Request $request): Response
    {
        return Response::json(['currency' => $this->fees->changeSchoolCurrency(
            $request->has('currency') ? (string) $request->input('currency') : null,
        )]);
    }

    public function rate(Request $request): Response
    {
        return Response::json($this->fees->rateOn(
            (string) $request->input('date', ''),
        ));
    }

    /**
     * Fee configuration no lookup can reach.
     *
     * The question `acc_diag_frais.php` exists as a whole page to answer, on an
     * endpoint, as data. Empty is the normal case and an empty list is the
     * correct answer to it — not a 404.
     */
    public function diagnostics(Request $request): Response
    {
        return Response::json(['unreachable' => $this->fees->unreachableFeeRows()]);
    }

    /**
     * Month indices from a request.
     *
     * Accepts a JSON string (what the legacy posts) or an array (what a typed
     * client sends). Values are NOT validated here —
     * {@see \Plugins\SchoolFees\Domain\Ledger\PaymentMonths} does that, and
     * refuses rather than coercing, so the controller must not quietly cast
     * them on the way past.
     *
     * @return list<mixed>
     */
    private static function months(mixed $raw): array
    {
        if (is_array($raw)) {
            return array_values($raw);
        }

        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);

            return is_array($decoded) ? array_values($decoded) : [$raw];
        }

        return [];
    }

    /**
     * The fee labels a pupil is charged.
     *
     * The CALLER supplies these, because whether a pupil boards is
     * `school.boarding`'s answer and this module must not assume it. An empty
     * list is legitimate: the account then shows nothing charged, which is the
     * truthful report of "nobody told us what this pupil is charged for".
     *
     * @return list<string>
     */
    private static function labels(mixed $raw): array
    {
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            $raw     = is_array($decoded) ? $decoded : [$raw];
        }

        if (! is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $value) {
            if (is_string($value) && trim($value) !== '') {
                $out[] = trim($value);
            }
        }

        return $out;
    }
}
