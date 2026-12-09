# Changelog

All notable changes to `hkm-plugin-school-fees`.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and
the project uses [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [0.2.0] — 2026-12-09
### Fixed

- **`class_term_fees` had no unique constraint on SQLite, and the migration
  reported success.** It declared its unique as `uq_ctf` — the name
  `class_type_fees` had already taken — and in SQLite an index name is unique
  per DATABASE, not per table. `SQLiteGrammar::compileIndexStatements()` emits
  `CREATE UNIQUE INDEX IF NOT EXISTS`, the first table's index satisfied it,
  and the statement was skipped:

  ```
  select name,tbl_name from sqlite_master where name='uq_ctf'
  → uq_ctf|class_type_fees        and nothing else
  ```

  So a school database accepted duplicate (class_level, payment_type, terme)
  rows. That matters here more than most places: `FeeTable` keeps
  first-writer-wins on a duplicate key, because the legacy system it ports did,
  and its docblock argued a collision "can only arrive in data that predates
  this port's migrations" on the strength of this constraint. On SQLite new
  duplicates could be written, and the screen and the ledger could then pick
  different rows for the same class with neither pick stable across two runs.

  Both uniques are now named for their table — `uq_class_type_fees` and
  `uq_class_term_fees`. MySQL scopes index names per table so nothing was ever
  skipped there; PostgreSQL refuses a duplicate relation name, so the second
  migration failed loudly instead.

- **`2026_11_30_000001_repair_skipped_fee_indexes` — the half the rename cannot
  do.** A renamed index in a create migration helps only databases that have
  not run it yet: a migration recorded as applied is never read again, so every
  existing school database keeps the missing constraint. This creates it, and
  checks for the CONSTRAINT rather than for a name (`PRAGMA index_list` +
  `PRAGMA index_info`, comparing columns), so a database that already got
  `uq_class_term_fees` from the create migration gains nothing instead of a
  second unique index on the same columns. SQLite only. No `down()`.

  It is refused if a school already holds a duplicate key, which is the right
  outcome: those rows need a human to choose between them, and
  `FeeTable::collisions()` reports exactly which keys.

### Changed

- **Per-school tables are no longer created in the central database.** Nine migrations: `payments`, `payment_types`, `class_fees`, `class_type_fees`,
  `class_term_fees`, `individual_fees`, `internat_fees`, `payment_groups` and
  `exchange_rates_daily` were
  shipped to `database/migrations/` as well as `database/tenant-template/`, so every
  school's fee ledger was also created centrally, where no school's rows belong.
  `database/migrations/` now holds only a `.gitkeep`; the tables are created by
  `tenant:migrate` in each school's database.
- `MigrationParityTest` asserts the exact tenant and central lists, and fails if a
  per-school migration is copied into `database/migrations/`.
- Without the Tenancy plugin these tables are not created at all, because there is no
  school database to hold them. Such a deployment must run Tenancy, or apply
  `database/tenant-template` to its database by hand.

### Added

- `ContractWiringTest::the_connection_is_SHARED_even_when_the_port_binding_is_transient`.
  The connection was already bound with `shared: true`; this pins it against a
  transient `DatabasePort`, which the existing wiring test (one shared port) could not see.

## [0.2.0] — 2026-11-08

The fee catalogue, the payments ledger, and **one** fee resolver replacing the
legacy's two.

### Added

- **Nine migrations**, shipped twice and byte-identically (central +
  tenant-template): `payments`, `payment_types`, `class_fees`,
  `class_type_fees`, `class_term_fees`, `individual_fees`, `internat_fees`,
  `payment_groups`, `exchange_rates_daily`. One school is one database — no
  `school_id`, and every index loses that prefix.

  `payments`, `payment_types` and `class_fees` have **no `CREATE TABLE` anywhere
  in the legacy tree**; their schemas are reconstructed from `ALTER` statements
  and `INSERT` column lists, with the source of every column named in the
  migration.

- **`FeeResolver`** — the single resolver. Individual (presence, `0` = exemption)
  → class+term → `__global__`+term → class+type → `__global__`+type → boarding →
  zero. `explain()` says which rung answered, so a figure can be explained to a
  parent. Proved identical to the real `ohadaFrais()` over 20,875 lookups, and
  verified to catch five injected slips.

- **`ClassKey`** — folds a class name the way the database's accent- and
  case-insensitive collation does, so a price filed under one spelling is found
  under another. Deliberately stronger than all three legacy normalisers, and
  independent of the `intl` extension.

- **`PupilAccount`** — what a pupil owes, **derived** from the fee schedule and
  the ledger. The stored `payments.balance` is kept so a receipt reprints its own
  figure, exposed as `printed_balance`, and reported against the derived one as
  `printed_drift`.

- **`SchoolFeesContract`** — 11 methods, every amount an exact decimal string.
  `collected()` closes the fees half of `school.expenses`' `TreasuryLedger`
  refusal; `journalBetween()` is this module's `accounting.ohada` contribution.
  Both adapters belong to the consumer or the project; `docs/PORT.md` writes
  them out.

- **`DailyRate` + `Provenance`** — the rate in force on a day, and whether it was
  set, carried forward from an earlier day, or is the hard-coded constant nobody
  chose. The legacy returns all three indistinguishably.

- **`uq_payment_id`** on `payments`. The legacy generated a random ten-digit
  receipt number with no uniqueness check and no unique key; at 50,000 payments
  the collision probability is ~12%. A collision now fails the `INSERT` and the
  service retries with a fresh number.

- Three further constraints the legacy compensated for in PHP or on every boot:
  `uq_class_fee`, `uq_payment_type_label`, and `fk_pg_payment` (which replaces an
  `ALTER TABLE … CONVERT TO CHARACTER SET` run on every request).

- 97 tests, 27,518 assertions. The unit suite loads the **real, unmodified**
  `_ohada.php` and `_rates_lib.php` and diffs against them; without the Elimu
  tree the differential tests **skip** rather than pass.

### Changed — divergences from the legacy, each measured

- **The server computes the balance.** `addPayment.php` reads both money figures
  off the request body and never consults a fee table, so
  `{"payment": 1, "balance": 0}` records a pupil as fully paid for one dollar.
  The amount still comes from the caller; the balance is derived inside a
  transaction with the pupil's rows locked.

- **One collected total, the treasury's.** The legacy's two differ in three ways
  — precision, status filter, and whether `is_individual` types count — and on
  identical rows measure **$700 against $100**. Archived payments count: the
  money was received.

- **Totals are summed in PHP, over exact integers.** The legacy sums
  `payments.payment` in SQL at four different precisions; a `CAST` to
  `DECIMAL(10,2)` rounds each row before adding it. A thousand single-franc
  payments total $0.35714 exactly, $0.00 at the dashboard's precision and $0.40
  at the treasury's.

- **A franc price is authoritative; the `fee_usd` mirror is derived.** The screen
  divides the native amount by today's rate while the ledger reads only the
  mirror, so after a rate move they quote different prices for the same fee.

- **A boarding fee's periodicity is read from its own table.** `cycleFrais()`
  cannot see it — boarding labels are absent from `payment_types` — so a fee set
  to `unique` was billed ten times.

- **A per-term fee is summed across the terms it covers**, not multiplied by a
  count. For 70 / 55 / 55 the year is $180; the legacy's shape gives $210.

- **A receipt reprints at the rate of the day it was received**, not today's.

- **An empty billing calendar yields no terms.** Both legacy implementations
  silently substitute September–June, and the guard that looks like it handles
  this is unreachable because `?:` tests falsiness.

- **A month index that is not a month is refused**, not coerced. Every rejected
  value reaches `(int)` as `0` in the legacy, which is January.

- **A duplicated month is dropped.** `occurrencesFrais()` is `liste.length` with
  no de-duplication, so `[8,8,8]` billed three months for one.

- **`trashPayment()` carries its expected state and checks the affected row
  count**, so two accountants binning the same payment no longer both succeed
  with the second overwriting the first's reason.

- **Three request fields are no longer read**: `balance`, `types_count` (which
  let a caller authorise a payment of zero) and `notify` (which let a caller
  suppress the parent's notification).

### Not ported

The plaintext five-character PIN comparison (`staff.pass VARCHAR(10)`, with an
unused `pass_hash` beside it, no `hash_equals()`, no attempt limit, compared in
an accent-insensitive collation); the `exchange_rates` mirror table;
`fraisResynchroniser()`; the degraded `catch (PDOException)` re-INSERT that drops
five columns on any failure; and the `error_log`-and-continue notification.
`docs/PORT.md` §5 gives the reasoning for each.

### Known gaps

The billing leg of the journal (needs the enrolment roster from
`school.people`); `payment_delay`; the multi-type write path (`payment_groups` is
migrated, the writer is not); a payment-recorded integration event; and all UI.
`class_term_fees` and `individual_fees` can only hold USD, because no migration
ever gave them the `fee_currency` column `fraisResynchroniser()` looks for.

## [0.1.0] — 2026-11-05

- Scaffold.
