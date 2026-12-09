<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\API\Contracts;

use Plugins\SchoolFees\API\DTO\CollectedTotalView;
use Plugins\SchoolFees\API\DTO\FeeAmountView;
use Plugins\SchoolFees\API\DTO\FeeScheduleView;
use Plugins\SchoolFees\API\DTO\PaymentLedgerPageView;
use Plugins\SchoolFees\API\DTO\JournalRow;
use Plugins\SchoolFees\API\DTO\PaymentView;
use Plugins\SchoolFees\API\DTO\PupilAccountView;

/**
 * Published contract for `school.fees`.
 *
 * ══════════════════════════════════════════════════════════════════════════
 *  THIS IS THE ONLY WAY ANOTHER MODULE LEARNS WHAT A PUPIL OWES OR WHAT THE
 *  SCHOOL HAS TAKEN IN.
 * ══════════════════════════════════════════════════════════════════════════
 *
 * Two other modules in this port were BLOCKED waiting for it, and each left a
 * named seam rather than reaching into `payments`:
 *
 *   `school.expenses`     every write returns 503 until something implements
 *                         its `TreasuryLedger`. `collected()` is the income
 *                         half of `collected − spent − payroll`.
 *   `accounting.ohada`    its `JournalSource` inverts the legacy's direction so
 *                         each module contributes its own entries.
 *                         `journalBetween()` is this module's contribution.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * THE ADAPTERS LIVE IN THE CONSUMER OR THE PROJECT, NOT HERE, AND THAT IS
 * DELIBERATE.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * It would be shorter for this plugin to implement
 * `Plugins\SchoolExpenses\Application\Contracts\TreasuryLedger` and
 * `Plugins\AccountingOhada\Application\Contracts\JournalSource` directly. It
 * would also be wrong twice over:
 *
 *   • those interfaces live in the consumers' `Application/Contracts/`, which
 *     is their INTERNAL layer. Importing one would make this plugin depend on
 *     another plugin's internals — the thing `bindInternal()` exists to prevent
 *     — and `composer.json` would have to require a sibling repo;
 *   • `JournalSource::entriesBetween()` returns
 *     `AccountingOhada\Domain\Journal\JournalEntry`, so implementing it would
 *     put another plugin's DOMAIN type in this plugin's signatures. Domain
 *     layers do not cross module boundaries.
 *
 * So this contract returns PRIMITIVES and plain DTOs, and the thirty-line
 * adapters that wrap it belong to whoever is consuming. The project wires
 * them; see docs/PORT.md for both, written out.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * EVERY AMOUNT CROSSES THIS BOUNDARY AS AN EXACT DECIMAL STRING.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * Not a float, and not a `Usd` — a `Usd` is a Domain type. A string like
 * `'94000.00000000'` is exact, has no precision ini behind it, and cannot be
 * accidentally added to a figure of a different scale. A consumer parses it
 * into its own money type, which is what both consumers already have.
 *
 * Nothing here takes or returns a `Request`, a `Response`, or any kernel type.
 */
interface SchoolFeesContract
{
    /**
     * What one fee costs for one pupil, and WHICH rule decided it.
     *
     * `$term` is 1-based — `class_term_fees.terme` — or null for a fee that is
     * not billed by term. Passing the 0-based rank that
     * `trimestreDuMois()` returns asks for the wrong term; see
     * `Domain/Calendar/Term`.
     */
    public function feeFor(
        string $studentId,
        string $className,
        string $feeType,
        ?int $term = null,
    ): FeeAmountView;

    /**
     * What a pupil owes for the year: charged, paid, outstanding.
     *
     * DERIVED from the fee schedule and the ledger. It is NOT
     * `payments.balance`, which is a figure the browser posted — see
     * `Domain/Ledger/PupilAccount`.
     *
     * @param list<string> $feeTypes the labels this pupil is charged. The
     *                               CALLER decides, because whether a pupil
     *                               boards is `school.boarding`'s answer and
     *                               this module must not assume it.
     */
    public function accountFor(string $studentId, string $className, array $feeTypes): PupilAccountView;

    /**
     * Record money received.
     *
     * The balance printed on the receipt is DERIVED here, not accepted from the
     * caller. `addPayment.php` takes it off the request body, which is how a
     * payment of one dollar can mark a pupil fully paid.
     *
     * @param list<int>    $months   month indices, 0 = January
     * @param list<string> $feeTypes as {@see accountFor()}
     */
    public function receivePayment(
        string $studentId,
        string $className,
        string $feeType,
        string $amountUsd,
        array $months,
        array $feeTypes,
        string $currency = 'USD',
        string $method = 'cash',
        string $reference = '',
        ?string $schoolYear = null,
        ?string $familyBatchId = null,
    ): PaymentView;

    /** Put a payment in the bin. A reason is required. */
    public function trashPayment(string $paymentId, string $reason): PaymentView;

    /** Take a payment back out of the bin. */
    public function restorePayment(string $paymentId): PaymentView;

    /** One payment, by receipt number. */
    public function payment(string $paymentId): PaymentView;

    /** @return list<PaymentView> every payment on file for a pupil, newest first */
    public function paymentsFor(string $studentId): array;

    /**
     * Total money received — the income half of the spending ceiling.
     *
     * ONE definition, the treasury's: everything not deleted, not cancelled and
     * not binned, ARCHIVED INCLUDED. `exp_treasury()` fixed the
     * archived-exclusion bug and recorded what it cost — *"One school read as
     * $58 collected against $99,038 actually taken in, which silently refused
     * every expense above fifty dollars"* — while the dashboard still has it.
     * See `Domain/Ledger/CollectedTotal` for all three divergences.
     */
    public function collected(?string $schoolYear = null): CollectedTotalView;

    /**
     * This module's contribution to the OHADA journal, as plain rows.
     *
     * COLLECTION ONLY — the `5xx/411` leg, one entry per payment received. The
     * BILLING leg (`411/70x`) is not produced here, and that is a scope
     * decision rather than an omission: billing requires the enrolment roster
     * (who was enrolled, from when) which lives in `school.people`, and
     * inventing it from the payments that happen to exist would understate
     * revenue by exactly the amount nobody has paid yet. docs/PORT.md records
     * it as the next thing this module owes.
     *
     * Dates are `Y-m-d`. Accounts are left to the consumer to classify: this
     * module knows the fee LABEL, and turning a label into an account is
     * `accounting.ohada`'s job and nobody else's.
     *
     * @return list<JournalRow>
     */
    public function journalBetween(string $from, string $to): array;

    /**
     * The exchange rate in force on a date, and where it came from.
     *
     * @return array{date: string, cdf: string, ugx: string, provenance: string, source: ?string}
     */
    public function rateOn(string $date): array;

    /**
     * The school's billing currency, as an ISO code. USD when none was chosen.
     * Read without a permission.
     */
    public function schoolCurrency(): string;

    /**
     * Choose the school's billing currency. Needs `fees:currency`.
     *
     * Never rewrites a stored amount: see docs/PORT.md §16.
     *
     * @throws \Plugins\SchoolFees\API\Exceptions\FeeRefused 403 / 422 / 503
     */
    public function changeSchoolCurrency(?string $currency): string;

    /**
     * Fee configuration that cannot be reached, because another class name
     * folds onto the same key.
     *
     * The question `_diag_frais.php` exists as a separate page to answer,
     * available as data. Empty is the normal case.
     *
     * @return list<array{map: string, key: string, kept: string, dropped: string}>
     */
    public function unreachableFeeRows(): array;

    /**
     * One page of the payments ledger, newest first.
     *
     * Filters: `state` (`live` by default, `trashed` for the bin), `status`
     * (`all` by default, or `active|archived|deleted|cancelled`), `from` and
     * `to` (`YYYY-MM-DD`, on the day received), `school_year`, and `q` (matched
     * against the receipt number, the pupil id and the payment reference).
     *
     * Read-only. The rows carry no printed balance and no free-text note.
     *
     * @param array{status?:string,state?:string,from?:?string,to?:?string,school_year?:string,q?:string} $filters
     */
    public function ledger(array $filters = [], int $page = 1, int $perPage = 25): PaymentLedgerPageView;

    /**
     * The fee configuration: the fee types, every class × type price, and the
     * rate those USD figures were converted at today. The grid's USD column is
     * the resolver's own rung-4/5 answer, so it cannot disagree with a price
     * check on the same class.
     */
    public function schedule(): FeeScheduleView;
}
