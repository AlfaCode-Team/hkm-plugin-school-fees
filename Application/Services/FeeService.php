<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Application\Services;

use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ServiceException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;
use Plugins\SchoolFees\API\Contracts\SchoolFeesContract;
use Plugins\SchoolFees\API\DTO\CollectedTotalView;
use Plugins\SchoolFees\API\DTO\FeeAmountView;
use Plugins\SchoolFees\API\DTO\FeeScheduleRowView;
use Plugins\SchoolFees\API\DTO\FeeScheduleView;
use Plugins\SchoolFees\API\DTO\FeeTypeView;
use Plugins\SchoolFees\API\DTO\PaymentLedgerPageView;
use Plugins\SchoolFees\API\DTO\PaymentRowView;
use Plugins\SchoolFees\API\DTO\JournalRow;
use Plugins\SchoolFees\API\DTO\PaymentView;
use Plugins\SchoolFees\API\DTO\PupilAccountView;
use Plugins\SchoolFees\API\Exceptions\FeeRefused;
use Plugins\SchoolFees\Application\Contracts\ReceiptNumbers;
use Plugins\SchoolFees\Domain\Calendar\SchoolCalendar;
use Plugins\SchoolFees\Domain\Calendar\Term;
use Plugins\SchoolFees\Domain\Entities\Payment;
use Plugins\SchoolFees\Domain\Exceptions\FeeRuleViolation;
use Plugins\SchoolFees\Domain\Fees\FeeResolver;
use Plugins\SchoolFees\Domain\Fees\FeeTable;
use Plugins\SchoolFees\Domain\Ledger\CollectedTotal;
use Plugins\SchoolFees\Domain\Ledger\PaymentMonths;
use Plugins\SchoolFees\Domain\Ledger\PupilAccount;
use Plugins\SchoolFees\Infrastructure\Persistence\SchoolCurrencyRepository;
use Plugins\SchoolFees\Domain\ValueObjects\Actor;
use Plugins\SchoolFees\Domain\ValueObjects\Currency;
use Plugins\SchoolFees\Domain\ValueObjects\DailyRate;
use Plugins\SchoolFees\Domain\ValueObjects\PaymentId;
use Plugins\SchoolFees\Domain\ValueObjects\PaymentMethod;
use Plugins\SchoolFees\Domain\ValueObjects\Usd;
use Plugins\SchoolFees\Infrastructure\Persistence\DailyRateRepository;
use Plugins\SchoolFees\Infrastructure\Persistence\FeeCatalogueRepository;
use Plugins\SchoolFees\Infrastructure\Persistence\PaymentRepository;

/**
 * The fee and payment use cases.
 *
 * ══════════════════════════════════════════════════════════════════════════
 *  THE SERVER COMPUTES THE BALANCE. THAT IS THE POINT OF THIS CLASS.
 * ══════════════════════════════════════════════════════════════════════════
 *
 * `addPayment.php` takes both money figures off the request body, validates
 * only that they are not negative, and inserts. {@see receivePayment()} takes
 * the AMOUNT from the caller — the accountant did count the notes — and DERIVES
 * the balance from the fee schedule and the ledger, inside a transaction, with
 * the pupil's ledger rows locked.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * WHY THE LOCK IS NOT OPTIONAL HERE.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * Deriving a balance means READING the pupil's history and then WRITING a row
 * that changes it. Two payments recorded at the same instant both read the same
 * outstanding figure and both print it, so the second receipt understates what
 * is still owed — by the amount of the first payment. `addPayment.php` cannot
 * have this bug because it never reads; it just stores whatever it is told.
 * Deriving is the better answer and it brings its own hazard with it, so the
 * hazard is handled rather than discovered later.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * A ClockPort IS INJECTED, AND THE RULE SAYS WHEN THAT IS RIGHT.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * This module only RECORDS instants — when a payment arrived, which day's rate
 * applies. It does no arithmetic ON instants (no debounce window, no overdue
 * calculation), so a clock here is a value to be supplied rather than a
 * behaviour to be hidden. `school.transport` refuses one for the opposite
 * reason.
 *
 * It also replaces `SELECT CURDATE()`. The legacy asks the DATABASE what day it
 * is because *"les deux horloges ne sont pas sur le même fuseau dans cette
 * installation"* — a real problem whose fix is one clock, not a clock in SQL.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * THE CATALOGUE IS LOADED ONCE PER INSTANCE, NEVER INTO A STATIC.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * Memoised on `$this`, so one request pays for one load however many pupils it
 * prices — `ohadaEcritures()` prices every pupil × every type × every month,
 * and reloading five tables per lookup would be unusable. A `static` would leak
 * one school's fee catalogue into the next request under OpenSwoole, which in a
 * database-per-tenant deployment means pricing one school's pupils at another
 * school's rates.
 */
final class FeeService implements SchoolFeesContract
{
    private ?FeeTable $catalogue = null;

    /** @var array<string, DailyRate> */
    private array $rates = [];

    public function __construct(
        private readonly FeeCatalogueRepository $catalogueRepository,
        private readonly PaymentRepository $payments,
        private readonly DailyRateRepository $ratesRepository,
        private readonly TransactionManager $transaction,
        private readonly ReceiptNumbers $receipts,
        private readonly ClockPort $clock,
        private readonly Identity $identity,
        private readonly SchoolCalendar $calendar,
        /**
         * The school's billing currency. Optional: without it the currency is
         * USD, which is what the legacy showed when nothing had been saved.
         */
        private readonly ?SchoolCurrencyRepository $currencies = null,
    ) {}

    /**
     * The school's billing currency. USD until somebody chooses another.
     *
     * Read without a permission: the code names a currency, not an amount, and
     * the legacy screens that display it were never gated on it.
     */
    public function schoolCurrency(): string
    {
        return $this->currencies?->current()?->value ?? Currency::USD->value;
    }

    /**
     * Choose the school's billing currency.
     *
     * Changes the default for new payments and how amounts are rendered from now
     * on. It never rewrites a stored amount — see docs/PORT.md §16.
     *
     * @throws FeeRefused 403 without `fees:currency`, 422 for an unknown code, 503 unwired
     */
    public function changeSchoolCurrency(?string $raw): string
    {
        // Checked first, so a refused caller learns nothing about the code they sent.
        if (! $this->identity->hasPermission('fees:currency')) {
            throw FeeRefused::forbidden(
                'Seul le comptable ou l’administrateur de l’école change la devise.',
                'fees.currency.forbidden',
            );
        }

        // `Currency::fromInput('')` answers USD, which is right for a PAYMENT that
        // named no currency. For the school's own setting a blank must not quietly
        // reset the currency, so it is refused here instead of defaulted.
        if (trim((string) $raw) === '') {
            throw FeeRefused::malformed('La devise de l’école est requise.');
        }

        return $this->translating(function () use ($raw): string {
            $currency = Currency::fromInput($raw);

            $repository = $this->currencies
                ?? throw FeeRefused::unavailable('La devise de l’école n’est pas branchée.');

            $repository->save($currency, $this->identity->userId, $this->clock->now()->format('Y-m-d H:i:s'));

            return $currency->value;
        });
    }

    public function feeFor(
        string $studentId,
        string $className,
        string $feeType,
        ?int $term = null,
    ): FeeAmountView {
        return $this->translating(function () use ($studentId, $className, $feeType, $term): FeeAmountView {
            $resolver = $this->resolver();
            $table    = $this->catalogue();
            // Term::storedNumber, not fromNumber: a caller passing 0 — which is
            // what `trimestreDuMois()` returns for the FIRST term — must not
            // throw out of a read. It means "no term", and the resolver then
            // skips the per-term rungs, which is the same answer a fee that is
            // not billed by term gets.
            $termObject = $term === null ? null : Term::storedNumber($term);

            $cycle = $table->cycleOf($feeType);

            return FeeAmountView::of(
                $studentId,
                $className,
                $feeType,
                $termObject?->number(),
                $resolver->resolve($className, $feeType, $studentId, $termObject),
                $resolver->explain($className, $feeType, $studentId, $termObject),
                $cycle->value,
                $cycle->occurrencesIn($this->calendar->months, $this->calendar),
            );
        });
    }

    /** @param list<string> $feeTypes */
    public function accountFor(string $studentId, string $className, array $feeTypes): PupilAccountView
    {
        return $this->translating(fn (): PupilAccountView => PupilAccountView::from(
            PupilAccount::build(
                $studentId,
                $className,
                $feeTypes,
                $this->payments->forPupil($studentId),
                $this->resolver(),
                $this->calendar,
            ),
        ));
    }

    /**
     * @param list<int>    $months
     * @param list<string> $feeTypes
     */
    public function receivePayment(
        string $studentId,
        string $className,
        string $feeType,
        string $amountUsd,
        array $months,
        array $feeTypes,
        ?string $currency = null,
        string $method = 'cash',
        string $reference = '',
        ?string $schoolYear = null,
        ?string $familyBatchId = null,
    ): PaymentView {
        $this->require('fees:collect');

        // A payment that names no currency is recorded in the school's own. Before
        // this, the default was a literal 'USD' in this signature, which ignored a
        // school that had chosen another.
        $currency ??= $this->schoolCurrency();

        return $this->translating(function () use (
            $studentId, $className, $feeType, $amountUsd, $months, $feeTypes,
            $currency, $method, $reference, $schoolYear, $familyBatchId,
        ): PaymentView {
            $amount = Usd::of($amountUsd, 'Le montant encaissé');
            $parsed = PaymentMonths::of($months);

            // A value that was not a month index is REFUSED, not dropped
            // silently. `addPayment.php` stores whatever decodes to an array,
            // which is how a month index of −1 reached the ledger and became
            // December of the previous year in the OHADA journal.
            if ($parsed->rejected() !== []) {
                throw FeeRuleViolation::invalid(
                    'Mois invalides : ' . implode(', ', array_map(
                        static fn (mixed $v): string => var_export($v, true),
                        $parsed->rejected(),
                    )) . '. Attendu des indices de 0 (janvier) à 11 (décembre).',
                );
            }

            $unbilled = $parsed->unbilled($this->calendar);
            if ($unbilled !== []) {
                throw FeeRuleViolation::invalid(
                    'Mois hors de l’année scolaire : ' . implode(', ', $unbilled)
                    . '. L’école facture de septembre à juin.',
                );
            }

            $this->transaction->begin();

            try {
                // Lock BEFORE reading, so the figure derived below is still
                // true when the row is written.
                $this->payments->lockPupilLedger($studentId);

                $before = PupilAccount::build(
                    $studentId,
                    $className,
                    $feeTypes,
                    $this->payments->forPupil($studentId),
                    $this->resolver(),
                    $this->calendar,
                );

                // THE BALANCE THE SERVER COMPUTED. Floored at zero for the
                // PRINTED figure only — a receipt saying "reste −15,00 USD"
                // reads as an error to a parent — while the account's own
                // `outstanding()` keeps the sign so an overpayment stays
                // reportable. Two different audiences, two renderings, one
                // underlying number.
                $after   = $before->outstanding()->minus($amount);
                $printed = $after->isNegative() ? Usd::zero() : $after;

                $payment = Payment::receive(
                    paymentId: $this->receipts->next(),
                    studentId: $studentId,
                    feeType: $feeType,
                    amount: $amount,
                    balance: $printed,
                    months: $parsed,
                    currency: Currency::fromInput($currency),
                    method: PaymentMethod::fromInput($method),
                    receivedAt: $this->clock->now(),
                    recordedBy: $this->actor(),
                    recorderRole: null,
                    reference: $reference,
                    schoolYear: $schoolYear,
                    familyBatchId: $familyBatchId,
                    partOfGroup: $familyBatchId !== null && trim($familyBatchId) !== '',
                );

                // RETRY ON A DUPLICATE RECEIPT NUMBER, bounded.
                //
                // Only possible because `uq_payment_id` now exists. Five
                // attempts is not a magic number: at the worst documented load
                // (100 000 payments, where a single draw collides with
                // probability ~1e-5) five independent draws fail together with
                // probability ~1e-25. If it ever exhausts, something other than
                // chance is wrong and a refusal is the correct answer.
                $stored = false;
                for ($attempt = 0; $attempt < 5; $attempt++) {
                    if ($this->payments->insert($payment)) {
                        $stored = true;
                        break;
                    }

                    $payment = Payment::receive(
                        paymentId: $this->receipts->next(),
                        studentId: $studentId,
                        feeType: $feeType,
                        amount: $amount,
                        balance: $printed,
                        months: $parsed,
                        currency: Currency::fromInput($currency),
                        method: PaymentMethod::fromInput($method),
                        receivedAt: $this->clock->now(),
                        recordedBy: $this->actor(),
                        recorderRole: null,
                        reference: $reference,
                        schoolYear: $schoolYear,
                        familyBatchId: $familyBatchId,
                        partOfGroup: $familyBatchId !== null && trim($familyBatchId) !== '',
                    );
                }

                if (! $stored) {
                    throw new ServiceException(
                        'fees.payment.id_exhausted',
                        layer: 'service.fees',
                        context: ['student_id' => $studentId],
                    );
                }

                $this->transaction->commit();
            } catch (\Throwable $e) {
                $this->transaction->rollback();
                throw $e;
            }

            return PaymentView::from($payment, $this->display($payment->amount(), $payment->currency(),
                $payment->receivedAt()->format('Y-m-d')));
        });
    }

    public function trashPayment(string $paymentId, string $reason): PaymentView
    {
        $this->require('fees:trash');

        return $this->translating(function () use ($paymentId, $reason): PaymentView {
            $payment = $this->payments->find(PaymentId::stored($paymentId))
                ?? throw FeeRuleViolation::missing("Paiement [{$paymentId}] introuvable.");

            $payment->trash($this->clock->now(), $this->identity->userId, $reason);

            // The UPDATE carries `record_state = 'live'`. A count of zero means
            // somebody else binned it between the read and the write — which
            // `deletePayment.php` cannot detect, because it never looks at the
            // count and both writers are told it worked.
            if (! $this->payments->writeTrash($payment)) {
                throw FeeRuleViolation::conflict(
                    'Ce paiement a été modifié entre-temps. Rechargez et réessayez.',
                );
            }

            return PaymentView::from($payment);
        });
    }

    public function restorePayment(string $paymentId): PaymentView
    {
        $this->require('fees:trash');

        return $this->translating(function () use ($paymentId): PaymentView {
            $payment = $this->payments->find(PaymentId::stored($paymentId))
                ?? throw FeeRuleViolation::missing("Paiement [{$paymentId}] introuvable.");

            $payment->restore();

            if (! $this->payments->writeRestore($payment)) {
                throw FeeRuleViolation::conflict(
                    'Ce paiement a été modifié entre-temps. Rechargez et réessayez.',
                );
            }

            return PaymentView::from($payment);
        });
    }

    public function payment(string $paymentId): PaymentView
    {
        return $this->translating(function () use ($paymentId): PaymentView {
            $payment = $this->payments->find(PaymentId::stored($paymentId))
                ?? throw FeeRuleViolation::missing("Paiement [{$paymentId}] introuvable.");

            return PaymentView::from($payment, $this->display(
                $payment->amount(),
                $payment->currency(),
                // THE RATE OF THE DAY IT WAS RECEIVED, not today's.
                // `addPayment.php` returns `display_payment` computed at
                // today's rate, so reprinting a March receipt after the rate
                // moved shows a franc figure nobody ever handed over.
                $payment->receivedAt()->format('Y-m-d'),
            ));
        });
    }

    /** @return list<PaymentView> */
    public function paymentsFor(string $studentId): array
    {
        return $this->translating(fn (): array => array_map(
            fn (Payment $p): PaymentView => PaymentView::from($p, $this->display(
                $p->amount(),
                $p->currency(),
                $p->receivedAt()->format('Y-m-d'),
            )),
            $this->payments->forPupil($studentId),
        ));
    }

    public function collected(?string $schoolYear = null): CollectedTotalView
    {
        return $this->translating(fn (): CollectedTotalView => CollectedTotalView::from(
            // Summed in the DOMAIN, over exact integers, never with SQL's
            // SUM(). See Domain/Ledger/CollectedTotal for the four precisions
            // the legacy uses for this one figure, and why a SQL sum would be
            // exact on MySQL and drifting on SQLite — wrong in production and
            // only detectable in the tests.
            CollectedTotal::fromRows($this->payments->collectedRows($schoolYear)),
            $schoolYear,
        ));
    }

    /** @return list<JournalRow> */
    public function journalBetween(string $from, string $to): array
    {
        return $this->translating(function () use ($from, $to): array {
            $rows = [];

            foreach ($this->payments->receivedBetween($from, $to) as $payment) {
                // A binned or reversed payment contributes NO entry. The ledger
                // and the treasury must answer the same question the same way,
                // which is `countsAsCollected()` in both cases.
                if (! $payment->countsAsCollected()) {
                    continue;
                }

                $rows[] = JournalRow::fromPayment($payment);
            }

            return $rows;
        });
    }

    /** @return array{date: string, cdf: string, ugx: string, provenance: string, source: ?string} */
    public function rateOn(string $date): array
    {
        return $this->translating(function () use ($date): array {
            $rate = $this->rate($date);

            return [
                'date'       => $rate->date,
                'cdf'        => $rate->cdf->toDecimal(),
                'ugx'        => $rate->ugx->toDecimal(),
                'provenance' => $rate->provenance->value,
                'source'     => $rate->source,
            ];
        });
    }

    /** @return list<array{map: string, key: string, kept: string, dropped: string}> */
    public function unreachableFeeRows(): array
    {
        return $this->translating(fn (): array => $this->catalogue()->collisions());
    }

    /** @param array{status?:string,state?:string,from?:?string,to?:?string,school_year?:string,q?:string} $filters */
    public function ledger(array $filters = [], int $page = 1, int $perPage = 25): PaymentLedgerPageView
    {
        return $this->translating(function () use ($filters, $page, $perPage): PaymentLedgerPageView {
            $result = $this->payments->ledgerPage($filters, $page, $perPage);

            return PaymentLedgerPageView::of(
                array_map(static fn (Payment $p): PaymentRowView => PaymentRowView::from($p), $result['rows']),
                $result['total'],
                $result['page'],
                $result['perPage'],
            );
        });
    }

    public function schedule(): FeeScheduleView
    {
        return $this->translating(function (): FeeScheduleView {
            // The SAME rate the resolver prices with, from the same clock.
            $rate = $this->today();

            $types = array_map(
                static fn (array $t): FeeTypeView => FeeTypeView::of(
                    $t['label'], $t['billingCycle'], $t['individual'], $t['isDefault'],
                ),
                $this->catalogueRepository->feeTypeRows(),
            );

            $rows = array_map(
                static fn (array $r): FeeScheduleRowView => FeeScheduleRowView::of(
                    $r['classLevel'], $r['paymentType'], $r['price'], $rate,
                ),
                $this->catalogueRepository->classTypeRows(),
            );

            return FeeScheduleView::of($rate, $types, $rows);
        });
    }

    // ── internals ────────────────────────────────────────────────────────────

    private function catalogue(): FeeTable
    {
        return $this->catalogue ??= $this->catalogueRepository->load();
    }

    private function resolver(): FeeResolver
    {
        return new FeeResolver($this->catalogue(), $this->today());
    }

    private function today(): DailyRate
    {
        return $this->rate($this->clock->now()->format('Y-m-d'));
    }

    private function rate(string $date): DailyRate
    {
        return $this->rates[$date] ??= $this->ratesRepository->on($date);
    }

    /** The native-currency rendering of a stored dollar amount, at a date's rate. */
    private function display(Usd $amount, Currency $currency, string $date): ?string
    {
        if ($currency->isCanonical()) {
            return $amount->toDecimal();
        }

        // amount × rate. Exact integers throughout: the rate is scale 4 and the
        // amount scale 8, and multiplying them as floats is how a receipt gains
        // a franc.
        $rate = $this->rate($date)->for($currency);

        return $rate->fromUsd($amount)->toDecimal();
    }

    private function actor(): Actor
    {
        return Actor::of($this->identity->userId, $this->identity->fullName);
    }

    /** @throws ServiceException 403 */
    private function require(string $permission): void
    {
        if (! $this->identity->hasPermission($permission)) {
            throw new ServiceException(
                "fees.{$permission}.unauthorized",
                layer: 'service.fees',
                context: ['permission' => $permission, 'user' => $this->identity->userId],
            );
        }
    }

    /**
     * Translate the domain's refusals into something the HTTP layer can carry.
     *
     * ONE helper rather than a try/catch per method, because every method needs
     * the same two translations and the eleventh one would be the one that
     * forgot. `FeeRuleViolation` carries its own status —
     * {@see FeeRefused} surfaces it — and an `InvalidArgumentException` from a
     * value object is always a malformed request, so it becomes a 422 rather
     * than reaching `ErrorStage` as a 500.
     *
     * @template T
     * @param  callable(): T $work
     * @return T
     */
    private function translating(callable $work): mixed
    {
        try {
            return $work();
        } catch (FeeRuleViolation $e) {
            throw FeeRefused::from($e);
        } catch (\InvalidArgumentException $e) {
            throw FeeRefused::malformed($e->getMessage(), $e);
        }
    }
}
