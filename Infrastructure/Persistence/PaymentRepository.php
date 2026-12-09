<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use Plugins\SchoolFees\Domain\Entities\Payment;
use Plugins\SchoolFees\Domain\ValueObjects\PaymentId;

/**
 * The ledger's reads and writes.
 *
 * ══════════════════════════════════════════════════════════════════════════
 *  NO `SUM()` ON A MONEY COLUMN. ROWS COME BACK AND PHP ADDS THEM.
 * ══════════════════════════════════════════════════════════════════════════
 *
 * The legacy sums `payments.payment` in SQL at four different precisions in
 * four files — see {@see Plugins\SchoolFees\Domain\Ledger\CollectedTotal}. Even
 * one consistent `CAST` would be wrong: rounding each row before adding it is
 * not the sum of what was received.
 *
 * And on SQLite, where this suite runs, `DECIMAL` realises as `REAL`, so a SQL
 * `SUM` DRIFTS while MySQL's is exact — which means a SQL sum would be wrong
 * in production and only detectably wrong in the tests. Wrong way round. One
 * row per payment is the price of an exact answer, and the queries are narrowed
 * to the columns the sum needs so the cost is one integer per row, not a
 * hydrated entity.
 *
 * ══════════════════════════════════════════════════════════════════════════
 *  EVERY CONDITIONAL WRITE CARRIES ITS EXPECTED STATE AND CHECKS THE COUNT.
 * ══════════════════════════════════════════════════════════════════════════
 *
 * `deletePayment.php` reads the row, compares `record_state` in PHP, then runs
 * an UPDATE whose affected-row count it never looks at. Two accountants binning
 * the same payment both pass the read, both run the UPDATE, and both are told
 * it worked — while the second one's `trash_reason` silently overwrites the
 * first's. Here the WHERE clause carries the state the caller believed, and a
 * count of zero is a conflict.
 */
final readonly class PaymentRepository
{
    public function __construct(private DatabasePort $db) {}

    /** @throws RepositoryException */
    public function find(PaymentId $id): ?Payment
    {
        try {
            $row = $this->db->queryOne(
                'SELECT * FROM payments WHERE payment_id = :pid LIMIT 1',
                ['pid' => $id->value],
            );
        } catch (\PDOException $e) {
            throw new RepositoryException(
                "Le paiement [{$id->value}] n’a pas pu être lu.",
                layer: 'repository.fees.payment',
                context: ['payment_id' => $id->value],
                previous: $e,
            );
        }

        return $row === null ? null : FeeHydrator::payment($row);
    }

    /**
     * Every payment on file for one pupil, newest first.
     *
     * NOT filtered by state here. {@see Payment::countsAsCollected()} decides
     * what counts, in one place, and a caller building a history screen needs
     * the binned rows too — `getTrashedPayments.php` is a separate endpoint in
     * the legacy precisely because the filter was baked into every query.
     *
     * @return list<Payment>
     * @throws RepositoryException
     */
    public function forPupil(string $studentId): array
    {
        try {
            $rows = $this->db->query(
                'SELECT * FROM payments WHERE student_id = :sid
                  ORDER BY time_inserted DESC, id DESC',
                ['sid' => $studentId],
            );
        } catch (\PDOException $e) {
            throw new RepositoryException(
                "L’historique de l’élève [{$studentId}] n’a pas pu être lu.",
                layer: 'repository.fees.payment',
                context: ['student_id' => $studentId],
                previous: $e,
            );
        }

        return array_map(
            static fn (array $row): Payment => FeeHydrator::payment($row),
            $rows,
        );
    }

    /**
     * Every payment, for the collected total.
     *
     * Narrow columns on purpose: this is the one query whose row count scales
     * with the school's whole history, and hydrating an entity per row to add
     * up one column would be the expensive mistake. The three columns are
     * exactly what `countsAsCollected()` reads plus the amount.
     *
     * @return list<array{payment: string, status: string, record_state: string}>
     * @throws RepositoryException
     */
    public function collectedRows(?string $schoolYear = null): array
    {
        $sql    = 'SELECT payment, status, record_state FROM payments';
        $params = [];

        if ($schoolYear !== null) {
            $sql .= ' WHERE school_year = :year';
            $params['year'] = $schoolYear;
        }

        try {
            $rows = $this->db->query($sql, $params);
        } catch (\PDOException $e) {
            throw new RepositoryException(
                'Le total encaissé n’a pas pu être calculé.',
                layer: 'repository.fees.payment',
                previous: $e,
            );
        }

        return array_map(
            static fn (array $row): array => [
                'payment'      => FeeHydrator::decimal($row, 'payment', 8),
                'status'       => FeeHydrator::text($row, 'status'),
                'record_state' => FeeHydrator::text($row, 'record_state'),
            ],
            $rows,
        );
    }

    /**
     * Payments received in a date range, for the OHADA journal.
     *
     * Compares `time_inserted` against DATE STRINGS rather than calling a
     * driver-specific date function. The legacy writes `DATE(time_inserted)
     * BETWEEN ... AND ...`, which is MySQL-shaped and also unindexable — the
     * function on the left of the comparison means the index on
     * `time_inserted` cannot be used. Comparing the raw column to
     * `'<date> 00:00:00'` and `'<date> 23:59:59'` is both portable and
     * index-friendly.
     *
     * @return list<Payment>
     * @throws RepositoryException
     */
    public function receivedBetween(string $from, string $to): array
    {
        try {
            $rows = $this->db->query(
                'SELECT * FROM payments
                  WHERE time_inserted >= :from AND time_inserted <= :to
                  ORDER BY time_inserted ASC, id ASC',
                ['from' => $from . ' 00:00:00', 'to' => $to . ' 23:59:59'],
            );
        } catch (\PDOException $e) {
            throw new RepositoryException(
                'Les paiements de la période n’ont pas pu être lus.',
                layer: 'repository.fees.payment',
                context: ['from' => $from, 'to' => $to],
                previous: $e,
            );
        }

        return array_map(
            static fn (array $row): Payment => FeeHydrator::payment($row),
            $rows,
        );
    }

    /** `status` values the ledger filters on. Unknown input means "all", never a guess. */
    private const STATUSES = ['active', 'archived', 'deleted', 'cancelled'];

    /**
     * A date the ledger accepts as a filter bound: `YYYY-MM-DD`, and a real day.
     *
     * Public so the request layer echoes back exactly what the query applied —
     * a page that shows "from 2026-02-30" while filtering on nothing is the
     * same lie as a filter that silently did not apply.
     */
    public static function isoDate(mixed $raw): ?string
    {
        if (! is_string($raw) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) !== 1) {
            return null;
        }

        [$y, $m, $d] = array_map('intval', explode('-', $raw));

        return checkdate($m, $d, $y) ? $raw : null;
    }

    /**
     * One page of the payments ledger, newest first.
     *
     * ══════════════════════════════════════════════════════════════════════
     *  THE LEDGER HAD NO READ MODEL. THIS IS IT.
     * ══════════════════════════════════════════════════════════════════════
     *
     * The only reads were one pupil's history ({@see forPupil()}) and the whole
     * history for the collected total. An accountant's screen needs "this
     * month's receipts, cash only, with this word in the receipt number", and
     * that is a list, which needed a count and a page.
     *
     * `state` is the bin, as on the register: `live` unless the caller asks for
     * `trashed`. `status` is the four-value column; `all` is the default, because
     * an archived payment is still money received and hiding it here would make
     * this list disagree with {@see collectedRows()}.
     *
     * There is NO class filter. A payment row carries no class — that lives on
     * the pupil, in `school.people`, which this plugin does not depend on. The
     * page says so rather than joining to a table it cannot see.
     *
     * LIMIT/OFFSET are interpolated after clamping to ints (bindings are not
     * accepted there on every driver). Every value is bound; the `ESCAPE '!'`
     * clause is on every LIKE.
     *
     * @param  array{status?:string,state?:string,from?:?string,to?:?string,school_year?:string,q?:string} $filters
     * @return array{rows:list<Payment>,total:int,page:int,perPage:int}
     * @throws RepositoryException
     */
    public function ledgerPage(array $filters = [], int $page = 1, int $perPage = 25): array
    {
        $page    = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $offset  = ($page - 1) * $perPage;

        $where  = [];
        $params = [];

        $where[]         = 'record_state = :state';
        $params['state'] = ($filters['state'] ?? 'live') === 'trashed' ? 'trashed' : 'live';

        $status = (string) ($filters['status'] ?? 'all');
        if (in_array($status, self::STATUSES, true)) {
            $where[]          = 'status = :status';
            $params['status'] = $status;
        }

        $from = self::isoDate($filters['from'] ?? null);
        if ($from !== null) {
            $where[]        = 'time_inserted >= :from';
            $params['from'] = $from . ' 00:00:00';
        }

        $to = self::isoDate($filters['to'] ?? null);
        if ($to !== null) {
            $where[]      = 'time_inserted <= :to';
            $params['to'] = $to . ' 23:59:59';
        }

        $year = trim((string) ($filters['school_year'] ?? ''));
        if ($year !== '') {
            $where[]         = 'school_year = :year';
            $params['year']  = $year;
        }

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            // Escape character `!`, not backslash — see the same clause in
            // VisitorRepository::page() for why the backslash is the wrong choice
            // on SQLite and MySQL at once.
            $where[]     = "(payment_id LIKE :q ESCAPE '!' OR student_id LIKE :q ESCAPE '!'"
                         . " OR payment_ref LIKE :q ESCAPE '!')";
            $params['q'] = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search) . '%';
        }

        $clause = 'WHERE ' . implode(' AND ', $where);

        try {
            $rows = $this->db->query(
                "SELECT * FROM payments {$clause}
                  ORDER BY time_inserted DESC, id DESC
                  LIMIT {$perPage} OFFSET {$offset}",
                $params,
            );

            $total = $this->db->queryOne("SELECT COUNT(*) AS n FROM payments {$clause}", $params);
        } catch (\Throwable $e) {
            // \Throwable, not \PDOException — the adapter wraps the driver's
            // exception, so a PDOException catch here would never fire.
            throw new RepositoryException(
                'Le journal des paiements n’a pas pu être lu.',
                layer: 'repository.fees.ledger',
                context: ['page' => $page, 'per_page' => $perPage, 'filters' => array_keys($filters)],
                previous: $e,
            );
        }

        return [
            'rows'    => array_map(static fn (array $row): Payment => FeeHydrator::payment($row), $rows),
            'total'   => (int) ($total['n'] ?? 0),
            'page'    => $page,
            'perPage' => $perPage,
        ];
    }

    /**
     * Insert a payment.
     *
     * RETURNS FALSE ON A DUPLICATE RECEIPT NUMBER rather than throwing, because
     * the caller's correct response is to try another number, not to fail. That
     * is only possible because `uq_payment_id` now exists — the legacy had no
     * unique key, so a collision inserted a second row and nothing could
     * detect it. See {@see PaymentId}.
     *
     * @throws RepositoryException on anything that is NOT a duplicate key
     */
    public function insert(Payment $payment): bool
    {
        try {
            $this->db->execute(
                'INSERT INTO payments
                    (payment_id, student_id, motife, school_year, months, currency,
                     payment_method, payment_ref, family_batch_id, payment, balance,
                     edited, status, record_state,
                     recorded_by, recorded_by_name, recorded_by_role, time_inserted)
                 VALUES
                    (:pid, :sid, :motife, :year, :months, :currency,
                     :method, :ref, :batch, :payment, :balance,
                     0, :status, :state,
                     :rby, :rbyname, :rbyrole, :at)',
                [
                    'pid'      => $payment->paymentId()->value,
                    'sid'      => $payment->studentId(),
                    'motife'   => $payment->feeType(),
                    'year'     => $payment->schoolYear(),
                    'months'   => $payment->months()->toJson(),
                    'currency' => $payment->currency()->value,
                    'method'   => $payment->method()->value,
                    'ref'      => $payment->reference(),
                    'batch'    => $payment->familyBatchId(),
                    // The exact decimal string, NEVER a float. A float bound
                    // here would be formatted by PDO at PHP's `precision` and
                    // lose the eighth place — the same defect as reading one.
                    'payment'  => $payment->amount()->toDecimal(),
                    'balance'  => $payment->printedBalance()->toDecimal(),
                    'status'   => $payment->status(),
                    'state'    => $payment->recordState()->value,
                    'rby'      => $payment->recordedBy()->id !== '' ? $payment->recordedBy()->id : null,
                    'rbyname'  => $payment->recordedBy()->name !== '' ? $payment->recordedBy()->name : null,
                    'rbyrole'  => $payment->recorderRole()?->value,
                    'at'       => $payment->receivedAt()->format('Y-m-d H:i:s'),
                ],
            );
        } catch (\PDOException $e) {
            if (self::isDuplicateKey($e)) {
                return false;
            }

            throw new RepositoryException(
                'Le paiement n’a pas pu être enregistré.',
                layer: 'repository.fees.payment',
                context: ['payment_id' => $payment->paymentId()->value],
                previous: $e,
            );
        }

        return true;
    }

    /**
     * Bin a payment. The WHERE carries the state the caller believed.
     *
     * @return bool false when no row was in the expected state
     * @throws RepositoryException
     */
    public function writeTrash(Payment $payment): bool
    {
        try {
            $affected = $this->db->execute(
                "UPDATE payments
                    SET record_state = 'trashed',
                        trashed_at   = :at,
                        trashed_by   = :by,
                        trash_reason = :reason
                  WHERE payment_id   = :pid
                    AND record_state = 'live'",
                [
                    'at'     => $payment->trashedAt()?->format('Y-m-d H:i:s'),
                    'by'     => $payment->trashedBy(),
                    'reason' => $payment->trashReason(),
                    'pid'    => $payment->paymentId()->value,
                ],
            );
        } catch (\PDOException $e) {
            throw new RepositoryException(
                'La mise à la corbeille a échoué.',
                layer: 'repository.fees.payment',
                context: ['payment_id' => $payment->paymentId()->value],
                previous: $e,
            );
        }

        return $affected === 1;
    }

    /**
     * Take a payment back out of the bin.
     *
     * `trash_reason` is NOT cleared — see {@see Payment::restore()}.
     *
     * @throws RepositoryException
     */
    public function writeRestore(Payment $payment): bool
    {
        try {
            $affected = $this->db->execute(
                "UPDATE payments
                    SET record_state = 'live',
                        trashed_at   = NULL,
                        trashed_by   = NULL
                  WHERE payment_id   = :pid
                    AND record_state = 'trashed'",
                ['pid' => $payment->paymentId()->value],
            );
        } catch (\PDOException $e) {
            throw new RepositoryException(
                'La restauration a échoué.',
                layer: 'repository.fees.payment',
                context: ['payment_id' => $payment->paymentId()->value],
                previous: $e,
            );
        }

        return $affected === 1;
    }

    /**
     * Lock this pupil's ledger rows for the length of the transaction.
     *
     * REFUSES TO RUN OUTSIDE A TRANSACTION, and that is not pedantry: outside
     * one, MySQL releases the locks the moment the statement ends, so the
     * clause is decoration — which is worse than no lock, because the calling
     * code reads as safe. The same guard is in `school.expenses`, for the same
     * reason.
     *
     * Needed because recording a payment reads the pupil's history to derive
     * the balance and then writes a row that changes it. Without the lock two
     * simultaneous payments both derive the same outstanding figure and both
     * print it, so the second receipt understates what is still owed.
     *
     * @throws \LogicException outside a transaction
     * @throws RepositoryException
     */
    public function lockPupilLedger(string $studentId): void
    {
        if (! $this->db->inTransaction()) {
            throw new \LogicException(
                'lockPupilLedger() must run inside a transaction; outside one the lock '
                . 'is released immediately and the code only LOOKS safe.',
            );
        }

        try {
            $this->db->query(
                'SELECT id FROM payments WHERE student_id = :sid'
                . RowLocking::for($this->db)->forUpdate(),
                ['sid' => $studentId],
            );
        } catch (\PDOException $e) {
            throw new RepositoryException(
                "Le verrou sur l’historique de [{$studentId}] n’a pas pu être pris.",
                layer: 'repository.fees.payment',
                context: ['student_id' => $studentId],
                previous: $e,
            );
        }
    }

    /**
     * Is this a unique-key violation rather than a real fault?
     *
     * SQLSTATE 23000 is "integrity constraint violation" on every driver, so it
     * is checked first; the driver codes narrow it to a DUPLICATE, because
     * 23000 also covers a NOT NULL or foreign-key failure, which must NOT be
     * swallowed as "try another id".
     */
    private static function isDuplicateKey(\PDOException $e): bool
    {
        $sqlState   = $e->errorInfo[0] ?? $e->getCode();
        $driverCode = $e->errorInfo[1] ?? null;
        $message    = strtolower($e->getMessage());

        if ((string) $sqlState !== '23000') {
            return false;
        }

        // MySQL 1062 ER_DUP_ENTRY; SQLite 19 SQLITE_CONSTRAINT with a message
        // naming the kind, because SQLite reports every constraint as 19.
        return $driverCode === 1062
            || (string) $driverCode === '1062'
            || str_contains($message, 'unique constraint failed')
            || str_contains($message, 'duplicate entry');
    }
}
