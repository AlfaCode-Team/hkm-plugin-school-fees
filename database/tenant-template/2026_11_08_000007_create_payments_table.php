<?php

declare(strict_types=1);

use AlfaCode\LetMigrate\Contract\MigrationInterface;
use AlfaCode\LetMigrate\Contract\SchemaBuilderInterface;

/**
 * THE LEDGER. Every franc the school took in.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * THERE IS NO `CREATE TABLE payments` ANYWHERE IN THE LEGACY TREE.
 * ────────────────────────────────────────────────────────────────────────────
 *
 * Not in `public/db.php`, not in `accounter/_bootstrap.php`, not in
 * `admin_archive.sql`, not in any migration — this is the oldest table in the
 * application and it was created by hand before the install script existed.
 * Eleven `ALTER TABLE payments` statements patch it; none creates it.
 *
 * So the schema below is RECONSTRUCTED, and because it is a MONEY table the
 * provenance of every column is given. Two sources, and they are of different
 * strength:
 *
 * ATTESTED BY DDL — type, width and position all stated in an ALTER:
 *
 *   payment_method   `_bootstrap.php:210`  ENUM('cash','bank','mobile',
 *                                          'cheque','other') NOT NULL
 *                                          DEFAULT 'cash' AFTER `currency`
 *   payment_ref      `_bootstrap.php:211`  VARCHAR(128) NOT NULL DEFAULT ''
 *                                          AFTER `payment_method`
 *   status           `_bootstrap.php:237`  VARCHAR(20) NOT NULL DEFAULT
 *                                          'active' AFTER `edited`
 *                                          (+ INDEX idx_pay_status)
 *   record_state     `_bootstrap.php:316`  ENUM('live','trashed') NOT NULL
 *                                          DEFAULT 'live' AFTER `status`
 *   trashed_at                             DATETIME NULL
 *   trashed_by                             VARCHAR(128) NULL
 *   trash_reason                           TEXT NULL
 *                                          (+ INDEX idx_pay_recordstate)
 *   recorded_by      `_bootstrap.php:233`  VARCHAR(128) NULL AFTER `edited`
 *   recorded_by_name                       VARCHAR(255) NULL
 *   recorded_by_role                       ENUM('comptable','admin') NULL
 *
 * ATTESTED BY USE ONLY — the column provably exists because a statement names
 * it, but its type is inferred from the module's conventions elsewhere:
 *
 *   payment_id       `api/addPayment.php` INSERT; built as
 *                    `str_pad((string) random_int(0, 9999999999), 10, '0',
 *                     STR_PAD_LEFT)` → exactly 10 digits, so VARCHAR(20)
 *                    (the width `payment_groups.payment_id` declares for the
 *                    same value, which is the one place the legacy DOES state it)
 *   student_id       INSERT; `individual_fees.student_id` is VARCHAR(64)
 *   motife           INSERT; truncated to 100 chars by addPayment.php itself
 *                    (`if (strlen($motife) > 100) $motife = substr(...)`), so
 *                    VARCHAR(100) — the code states the width the schema does not
 *   school_year      INSERT, nullable (`$schoolYear ?: null`)
 *   months           INSERT; a JSON array of month indices, `json_decode`d on
 *                    every read, stored as text
 *   currency         INSERT; sanitised to ['USD','CDF','UGX'] by addPayment.php
 *   family_batch_id  INSERT, nullable (`$familyBatchId ?: null`)
 *   payment, balance INSERT, `round($paymentUSD, 8)` — scale 8; DECIMAL(15,8)
 *                    is the width every other USD column in the module uses
 *                    (`salaries.payment`, `individual_fees.fee_usd`,
 *                     `payment_delay.amount_usd`)
 *   edited           named as the anchor of two `AFTER` clauses, so it exists
 *                    and sits before `status`; nothing reveals its type, and a
 *                    TINYINT(1) flag is the reading its name and position
 *                    support
 *   time_inserted    INSERT as `NOW()`
 *   id               `accounter_dash.php` `MAX(id)`, `p1.id = p2.li`
 *
 * PHYSICAL COLUMN ORDER IS NOT DETERMINABLE and this migration does not claim
 * it. `status` and `recorded_by` are both declared `AFTER edited` by two
 * different blocks, so which one ends up adjacent to `edited` depends on which
 * ran first on that install — and `status` is ALSO added by
 * `admin_MainArchive.php:62` and `admin_AutoArchive.php:159`, so three files
 * race for it. The order below follows `_bootstrap.php`'s execution order,
 * which is what a database provisioned by the installer gets. The parity test
 * asserts the column SET, not the sequence; see tests/Integration.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * ONE ADDED CONSTRAINT: `uq_payment_id`. The legacy has NO unique key on it.
 * ────────────────────────────────────────────────────────────────────────────
 *
 * `payment_id` is the receipt number. It is what `export_receipt_pdf.php`
 * prints, what `deletePayment.php` and `restorePayment.php` address a row by,
 * and what `payment_groups.payment_id` joins to. It is generated as a random
 * 10-digit number with no uniqueness check and no index behind it.
 *
 * The collision probability is not negligible — it is the birthday problem over
 * 10^10 values, and the table is NOT scoped per school, so every school in the
 * installation draws from the same space:
 *
 *     n = 10 000 payments  → ~0.5 %
 *     n = 50 000 payments  → ~12 %
 *     n = 100 000 payments → ~39 %
 *
 * A collision inserts a SECOND row carrying an existing receipt number, with no
 * error. From then on `deletePayment.php` bins whichever of the two the
 * database returns first, the receipt PDF prints one pupil's payment under the
 * other's number, and `payment_groups.uq_pg (group_id, payment_id)` silently
 * refuses the second row of a group. A unique key turns all of that into one
 * failed INSERT, which the service retries with a fresh id —
 * {@see Application/Services/PaymentService}.
 *
 * ────────────────────────────────────────────────────────────────────────────
 * `balance` IS STORED, CLIENT-SUPPLIED, AND NEVER RECONCILED.
 * ────────────────────────────────────────────────────────────────────────────
 *
 * `addPayment.php` reads both figures straight off the request body —
 * `$paymentUSD = (float)($body['payment'] ?? 0)` — validates only that they are
 * not negative, and inserts them. The server never consults the fee tables. So
 * what a pupil "owes" is whatever the browser last calculated and posted, and
 * the fee catalogue is advisory.
 *
 * The column is kept, because a receipt must reprint the figure that was
 * actually handed over and printed at the time. It is NOT the answer to "what
 * does this pupil owe": {@see Domain/Ledger/PupilAccount} derives that from the
 * fee schedule and the sum of payments, and the service records the derived
 * figure here instead of trusting the caller's. docs/PORT.md lists the four
 * mutually inconsistent ways the legacy reads this column back.
 */
return new class implements MigrationInterface {
    public function up(SchemaBuilderInterface $schema): void
    {
        $schema->create('payments', static function ($t) {
            $t->unsignedInteger('id')->autoIncrement()->primary();
            $t->string('payment_id', 20);
            $t->string('student_id', 64);
            // The fee type, stored as its LABEL — never payment_types.id.
            // Every lookup in the module keys on this text, which is why
            // renaming a type orphans its history. Kept as-is: making it a
            // foreign key would change what a historical row means.
            $t->string('motife', 100)->default('Minerval');
            $t->string('school_year', 20)->nullable();
            // JSON array of month indices, 0 = January. NOT a `json` column:
            // addPayment.php stores the raw request string after a
            // `json_decode` validity check, and an older row may hold '[]' or
            // a value a strict JSON column would now reject on read.
            $t->text('months')->nullable();
            $t->enum('currency', ['USD', 'CDF', 'UGX'])->default('USD');
            $t->enum('payment_method', ['cash', 'bank', 'mobile', 'cheque', 'other'])
                ->default('cash');
            $t->string('payment_ref', 128)->default('');
            // One payment covering several siblings. Nullable because most
            // payments are for one pupil.
            $t->string('family_batch_id', 64)->nullable();

            // BOTH IN USD, ALWAYS. addPayment.php's own storage contract:
            // "All monetary values (payment, balance) are stored in USD. The
            // currency column records which currency the accountant used so
            // the UI can reconstruct the display amount."
            $t->decimal('payment', 15, 8)->default(0);
            $t->decimal('balance', 15, 8)->default(0);

            $t->boolean('edited')->default(false);

            // 'active' | 'archived' | 'deleted' | 'cancelled' — a VARCHAR, not
            // an enum, in the legacy, and the four values are the union of what
            // three different files test for. Kept as a string: constraining it
            // now would reject rows a live database already holds.
            $t->string('status', 20)->default('active');

            // Deliberately NOT the same question as `status`. The legacy says
            // it plainly: "`status` already answers 'active or archived?';
            // this answers a different question — 'is this row in the bin?' —
            // and the two are read together everywhere money is totalled."
            $t->enum('record_state', ['live', 'trashed'])->default('live');
            $t->dateTime('trashed_at')->nullable();
            $t->string('trashed_by', 128)->nullable();
            $t->text('trash_reason')->nullable();

            // WHO TOOK THE MONEY. Null on every row written before the column
            // existed, and left null on purpose — the legacy's reasoning is
            // exactly right: "on ne devine pas rétroactivement qui a encaissé
            // en mars", and showing "non enregistré" is the truth rather than
            // attributing those payments to whoever holds the till today.
            $t->string('recorded_by', 128)->nullable();
            $t->string('recorded_by_name', 255)->nullable();
            $t->enum('recorded_by_role', ['comptable', 'admin'])->nullable();

            $t->timestamp('time_inserted')->useCurrent();

            $t->unique(['payment_id'], 'uq_payment_id');
            // Both legacy indexes, minus their `school_id` prefix.
            $t->index(['status'], 'idx_pay_status');
            $t->index(['record_state'], 'idx_pay_recordstate');
            // New. Every balance question in the module is "this pupil's
            // payments, newest first", and the legacy answers it with a
            // correlated MAX() over an unindexed column.
            $t->index(['student_id', 'time_inserted'], 'idx_pay_student_time');
        });
    }

    public function down(SchemaBuilderInterface $schema): void
    {
        $schema->dropIfExists('payments');
    }
};
