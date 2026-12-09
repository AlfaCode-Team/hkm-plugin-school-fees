# Porting `school.fees`

What was ported from the Elimu legacy, what diverges, and what is still owed.

---

## 1. The schema

Nine tables. **Three have no `CREATE TABLE` anywhere in the legacy tree** and
are reconstructed; each migration names the statement that attests every column.

| Table | Source | Legacy cols | Here |
|---|---|---|---|
| `class_term_fees` | `CREATE`, `_bootstrap.php:183` | 7 | 6 |
| `class_type_fees` | `CREATE` `:244` + `ALTER` `:247` | 8 | 7 |
| `individual_fees` | `CREATE` `:492` | 9 | 8 |
| `internat_fees` | `CREATE` `:481` + `ALTER` `:207` | 9 | 8 |
| `payment_groups` | `CREATE` `:281` | 7 | 6 |
| `exchange_rates_daily` | `CREATE`, `_rates_lib.php:66` | 12 | 11 |
| **`payments`** | **no CREATE** — 11 `ALTER`s + the `INSERT` | — | 22 |
| **`payment_types`** | **no CREATE** — 2 `ALTER`s + `getPaymentTypes.php` | — | 5 |
| **`class_fees`** | **no CREATE** — `saveClassFee.php` + 2 `ALTER`s | — | 6 |

One school is one database: no `school_id`, and every index loses that prefix.
Every table is per school, so the migrations live in `database/tenant-template`
only; `database/migrations` (central) is empty. `MigrationParityTest` pins that,
and `SchemaParityTest` asserts the absence of a tenancy column and the column
lists.

**Column ORDER is asserted for the six tables with a real `CREATE`, and for
`payment_types` and `class_fees` whose `ALTER`s state their positions. It is NOT
asserted for `payments`**, because it is genuinely not determinable: `status`
and `recorded_by` are both declared `AFTER edited` by different blocks, and
`status` is added by three different files (`_bootstrap.php:237`,
`admin_MainArchive.php:62`, `admin_AutoArchive.php:159`).

### Four constraints the legacy does not have

| Constraint | What it replaces |
|---|---|
| `uq_payment_id` on `payments` | nothing. The receipt number was random with no uniqueness check — see §3 |
| `uq_class_fee` on `class_fees` | `classeEnConflit()`, a check-then-act in `saveClassFee.php` |
| `uq_payment_type_label` | a PHP existence check in `savePaymentType.php` |
| `fk_pg_payment` | an `ALTER TABLE … CONVERT TO CHARACTER SET` run on **every boot** to make the join work |

---

## 2. The resolver — one, replacing two

`PORT-PLAN.md` §1.5 set the task: *"That duplication is a defect the port must
remove, not reproduce: one FeeResolver in school.fees, consumed by both the
accountant screens and the OHADA ledger."*

The legacy's two copies each warn about the other:

- `obtenirFraisClasse()` (JS, `accounter_dash.php:1045`) — *"it has to stay the
  same or the screen and the ledger will disagree."*
- `ohadaFrais()` (PHP, `_ohada.php:343`) — *"une divergence ici ferait que les
  comptes ne correspondent pas aux soldes que le comptable voit à l'écran."*

**They disagree anyway**, and not because the order drifted — which is what both
warnings are about — but because one reads a column the other does not. See §4.1.

### Proved identical to the ledger's copy

`FeeResolutionParityTest` loads the **real, unmodified** `_ohada.php` and diffs:

| Diffed | Cases |
|---|---|
| full resolution order | 5 classes × 7 types × 5 pupils × 5 terms = **875** |
| randomised catalogues | 40 rounds × 500 lookups = **20,000** |
| zero as exemption, per-term asymmetry, boarding `??`, loose class names | named cases |

**Verified falsifiable.** Five plausible slips, each caught:

| Injected slip | Failures |
|---|---|
| individual rung tests `> 0` instead of presence | 2 |
| term rungs test `> 0` instead of presence | 2 |
| individual rung moved after the term rungs | 3 |
| boarding takes the first positive row instead of the class row | 1 |
| `__global__` consulted before the class | 2 |

### Not provable the same way

`obtenirFraisClasse()` is **JavaScript**, inside a `<script>` block in a PHP
template. There is no Node on this machine and no JS engine in PHP, so it cannot
be executed as an oracle. `FeeResolutionTranscriptTest` asserts against values
read off it **by hand**, and quotes the source line each case was read from
through `LegacyFees::sourceContains()` — so the test fails if the line moves,
rather than continuing to assert something about code that no longer exists.
That test claims agreement with my *reading* of the screen, and says so.

---

## 3. The receipt number

```php
$paymentId = str_pad((string) random_int(0, 9999999999), 10, '0', STR_PAD_LEFT);
```

No `SELECT` to see whether it is taken, and **no unique key** on the column
anywhere in the tree. The table is not scoped per school, so every school in an
installation draws from one space of 10^10:

| Payments | P(collision) |
|---|---|
| 10,000 | ~0.50% |
| 50,000 | ~11.75% |
| 100,000 | ~39.35% |

Computed as `1 − exp(−n²/2N)` and **verified against a brute-force simulation**
on a space small enough to draw from exhaustively (`PaymentIdTest`).

A collision inserts a second live row with the same receipt number:
`deletePayment.php` bins whichever the engine returns first, the receipt PDF
prints one pupil's payment under another's number, and `payment_groups`' `uq_pg`
— the one unique key in this corner of the schema — silently refuses the second
row of a group.

**The fix is the unique key, not a longer id.** The format stays ten digits
(a parent reads it off a slip and quotes it on the phone, and every historical
row has it). `uq_payment_id` turns a collision into a failed `INSERT` that the
service retries with a fresh number, bounded at five attempts, loud if exhausted.
`ReceiptNumbers` is a seam so the retry is testable — a real collision is a
1-in-10^10 event, so a test that waits for one never finishes.

---

## 4. Divergences, every one measured

### 4.1 The screen and the ledger quote different prices for a franc fee

`class_fees`, `class_type_fees` and `internat_fees` each carry a triplet:
`fee_amount` + `fee_currency` (what the accountant typed — 40,000 CDF) and
`fee_usd` (a derived mirror).

- the **screen** reads the native amount and divides by **today's** rate;
- the **ledger** reads `fee_usd` and nothing else — `ohadaChargerFrais()` does
  not even `SELECT` the native columns.

`fraisResynchroniser()` keeps the mirror current, but only when a human opens
the day's till. **Measured**: at a rate of 2,800 both say $14.28571429; at
3,100 the screen says $12.90322581 and the ledger still says $14.28571429.

**This port takes the native amount as authoritative.** A price is a decision —
a school that set boarding at 40,000 CDF did not agree to a figure that drifts
with the dollar — and it makes the mirror what it claims to be, so a stale
`fee_usd` can no longer change anybody's balance.

### 4.2 Two collected totals, differing three ways

| | `exp_treasury()` — the spending ceiling | `accounter_dash.php:29` — the KPI |
|---|---|---|
| precision | `CAST(… DECIMAL(18,4))` | `CAST(… DECIMAL(10,2))` |
| status | `NOT IN ('deleted','cancelled')` | `= 'active'` |
| individual types | included | **excluded** |

`CollectedTotalTest` runs both queries **verbatim** against the same rows and
measures **$700 against $100**.

`exp_treasury()`'s own docblock records the bug it fixed — *"One school read as
$58 collected against $99,038 actually taken in, which silently refused every
expense above fifty dollars"* — in **one** of the two places.

This port has one answer and it is the treasury's. Archived payments count: the
money was received.

**And the precision is a separate defect from the filters.** A `CAST` to
`DECIMAL(10,2)` rounds each row to the cent before adding it. Measured on a
thousand single-franc payments ($0.00035714 each): the true total is $0.35714,
`DECIMAL(10,2)` gives **$0.00**, `DECIMAL(18,4)` gives **$0.40**. This port sums
exact integers in PHP — one row per payment instead of one aggregate.

### 4.3 `payments.balance` read four incompatible ways

| Site | Cast | Question |
|---|---|---|
| `accounter_dash.php` `$s2` | `DECIMAL(10,2)` | total outstanding |
| `accounter_dash.php` `$s3` | **`DECIMAL`** = `DECIMAL(10,0)` | pupils fully paid |
| `accounter_dash.php` `$s4` | `DECIMAL(10,2)`, `> 0` | pupils owing |
| `bookstore/api/fees_list.php` | `DECIMAL(12,2)` | paid / unpaid |

A bare `DECIMAL` in MySQL is `DECIMAL(10,0)` and **rounds**. So a pupil owing
**$0.49** is counted by the "fully paid" KPI *and* by the "owing" KPI, side by
side on one screen.

And the two pick "the latest payment" differently — `MAX(id)` for one,
`MAX(time_inserted)` for the other. `time_inserted` is `NOW()`, one-second
granularity, and a multi-type transaction inserts several rows inside one
second, so the time-based join returns several rows for one pupil.

`PupilAccount` derives the figure instead, and breaks the "latest" tie on the
row id — the answer that is unique.

### 4.4 An empty billing calendar cannot be asked about

`ohadaTrimestres()` opens with what reads as a guard:

```php
$cal = $calendrier ?: ohadaMoisFactures();
$n   = count($cal);
if ($n === 0) return [];
```

`?:` tests **falsiness**, and an empty array is falsy — so passing `[]`
substitutes the standard calendar and `$n` is 10. **The `$n === 0` branch is
unreachable.** The browser reaches the same place with an explicit `.length`
test and the calendar hard-coded as the fallback.

So a school that has configured no billed months is billed on September-to-June
anyway, on both sides, silently. This port returns **no terms**.

### 4.5 `ClassKey` is stronger than all three legacy normalisers

The legacy has three — `ohadaCleClasse()`, `cleClasse()`, `diagCleClasse()`.
**Measured**: the ledger's gives `2ème année Électricité` and the same name with
**decomposed** accents two different keys, while the database folds them to one.
So the price is filed under one spelling and the ledger bills 0.

`_diag_frais.php` lists *"accents DÉCOMPOSÉS (é écrit en deux caractères)"* as a
fault it reports — the defect was found, a diagnostic page was written for it,
and the resolver was not fixed.

Neither legacy version folds `ł`, `ı`, `ø`, `đ` or `ß`, which `uca1400_ai_ci`
does. `ClassKey` does NFD-decompose → strip `\p{Mn}` → a 14-entry table for the
letters Unicode does not decompose → collapse whitespace, which handles all of
it **without requiring `intl`**: with the extension both spellings are already
bare letters, without it the precomposed form is caught by the table.

A stronger key folds more names together, and that is safe in exactly one
direction — the database already folded them, so the second row was already
overwriting the first. `uq_class_fee` now makes it fail loudly.

**One thing I expected to find and did not.** I predicted PCRE's `\s` under `/u`
would not match U+00A0, giving a non-breaking-space divergence — `_diag_frais.php`
lists "espace insécable" as a fault, which made it plausible. Measured: `\s`
**does** match U+00A0 and U+202F in this build, so there is no divergence. The
test records the measurement rather than the prediction.

### 4.6 A boarding fee's periodicity is invisible

`cycleFrais()` reads `PAYMENT_CYCLES`, built from `payment_types` — and boarding
labels are deliberately **absent** from `payment_types` (`_bootstrap.php` says
so). So `cycleFrais('Internat')` returns its default `'mensuel'` whatever
`internat_fees.billing_cycle` holds, and a school that sets boarding to `unique`
is billed for it **ten times**. The column was added for a reason and nothing
reads it. `FeeTable::cycleOf()` reads it, boarding labels first.

### 4.7 A per-term fee is summed, not multiplied

`occurrencesFrais()` returns a **count** and every caller multiplies by one
price. For a school charging 70 / 55 / 55, the year is **$180** — but
count × first-term price is **$210**. `FeeResolver::totalFor()` sums over the
terms touched. Deliberate divergence: reproducing the legacy would mean shipping
a known mispricing.

### 4.8 The `IS NULL` guards are unreachable, and only one would have mattered

Both legacy queries open with `status IS NULL OR …`, which reads as careful
handling of pre-column rows. The `ALTER` declares `NOT NULL DEFAULT 'active'`,
so the branch can never fire.

But the two differ on `record_state`:

```
exp_treasury()       (record_state IS NULL OR record_state <> 'trashed')
accounter_dash.php    record_state <> 'trashed'
```

`NULL <> 'trashed'` is `NULL`, not true, so the unguarded form would **exclude**
the row — a fourth way for the two figures to disagree, latent, guarded against
on one side only. Verified against the engine's own three-valued comparison.

### 4.9 A receipt reprints at today's rate

`addPayment.php` computes `display_payment` from `tauxDuJour($pdo, $school_id)`
with **no date**. Measured: a payment of 40,000 CDF received at 2,800 reprints
as **44,285.7143 CDF** after the rate moves to 3,100 — a figure nobody handed
over. This port passes the date, and the round trip is exact: 40,000 CDF → USD
at scale 8 → **40,000.0000 CDF**.

### 4.10 Three request fields this port refuses to read

| Field | What it let the caller do |
|---|---|
| `balance` | set the pupil's outstanding figure |
| `types_count` | `$zeroAutorise = $typesCount > 1` — post `2` and record a payment of nothing |
| `notify` | suppress the parent's notification entirely |

---

## 5. Not ported, deliberately

- **The PIN check.** `addPayment.php` gates every payment on
  `WHERE pass = :pass AND staff_role = 'Comptable'`, comparing a five-character
  PIN against `staff.pass VARCHAR(10)` in **plaintext** — the table has an unused
  `pass_hash` — with no `hash_equals()`, no attempt limit, and in the database's
  accent- and case-insensitive collation, which *widens* what it accepts.
  Authentication is the project's; an `Actor` arrives established.
- **The `exchange_rates` mirror table.** It exists because twelve readers
  consult it; this module has one reader, so a second source of truth would only
  disagree eventually.
- **`fraisResynchroniser()`.** It exists to keep `fee_usd` current across five
  tables. With the native amount authoritative there is nothing to resynchronise.
- **The `catch (PDOException)` degraded INSERT.** `addPayment.php` retries
  without five columns on *any* insert failure, losing `recorded_by` and the
  payment method silently.
- **`error_log`-and-continue notification.** See `Provider::boot()` for the
  shape it should take instead.

---

## 6. Still owed

### 6.1 The two adapters — thirty lines each, in the consumer or the project

They are **not** in this plugin, deliberately: `TreasuryLedger` and
`JournalSource` live in their consumers' `Application/Contracts/`, which is
those modules' internal layer, and `JournalSource::entriesBetween()` returns an
`AccountingOhada\Domain\Journal\JournalEntry` — another plugin's Domain type.

```php
// For school.expenses — unblocks every write (503 until this exists).
final readonly class FeesTreasuryLedger implements TreasuryLedger
{
    public function __construct(
        private SchoolFeesContract $fees,
        private ?SchoolPayrollContract $payroll = null,   // null until payroll ships
    ) {}

    public function read(): LedgerReading
    {
        $collected = Usd::of($this->fees->collected()->collected);

        return $this->payroll === null
            ? LedgerReading::incomplete($collected, null, ['school.payroll'])
            : LedgerReading::complete($collected, Usd::of($this->payroll->paidOut()));
    }
}
```

```php
// For accounting.ohada — the collection leg.
final readonly class FeesJournalSource implements JournalSource
{
    public function __construct(
        private SchoolFeesContract $fees,
        private OhadaLedgerContract $ohada,   // owns classification
    ) {}

    public function sourceName(): string { return 'school.fees'; }

    public function entriesBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return array_map(
            fn (JournalRow $r): JournalEntry => JournalEntry::of(
                date:   new \DateTimeImmutable($r->date),
                journal:'CAISSE',
                label:  $r->label,
                debit:  $this->ohada->treasuryAccountFor($r->method),  // 571 / 521 / 551
                credit: '411',                                          // clients
                amount: Amount::of($r->amount),
                reference: $r->reference,
            ),
            $this->fees->journalBetween($from->format('Y-m-d'), $to->format('Y-m-d')),
        );
    }
}
```

`school.payroll` is still a bare scaffold, so `school.expenses` stays 503 on
writes until it ships — but the **fees** half of the refusal is now closed, and
`LedgerReading::incomplete()` will name `school.payroll` alone rather than both.

### 6.2 The billing leg

`journalBetween()` produces the **collection** leg (`5xx/411`) only. The
**billing** leg (`411/70x`) needs the enrolment roster — who was enrolled, from
when — which lives in `school.people`. Deriving it from the payments that happen
to exist would understate revenue by exactly the amount nobody has paid yet.

### 6.3 `class_term_fees` and `individual_fees` can only hold USD

`fraisTables()` lists five tables to resynchronise; the resync begins with an
`information_schema` check for `fee_currency`, and **no migration ever adds it
to those two**. So they are silently skipped on every run: a class price may be
entered in francs, a per-term or negotiated price may not. The port keeps the
single `fee_usd` column — adding a native amount would be inventing schema — but
the gap is in the module, not the database.

### 6.4 A payment-recorded integration event

`Provider::boot()` registers nothing. A payment is worth announcing, but an
event with no subscriber is a contract nobody has agreed to.

### 6.5 Not ported from the legacy's surface

`payment_delay` (exonerations with an expiry), `savePaymentGroup` (multi-type
transactions — the table is migrated, the write path is not), `repairFeeCurrency`,
receipt PDF export, the recouvrement/suivi screens, and all UI.

### 6.6 The test-harness extraction, now nine copies

`tests/Support/SqliteDatabase.php` is the **ninth** near-identical copy in the
Elimu lineage — frontdesk, inventory, boarding, library, transport, curriculum,
expenses, accounting-ohada, and this one. (`hkm-plugin-payment` carries a tenth,
a 50-line relative, outside this port.) It has been flagged six times and not
acted on. Nine is past the point where the next plugin should add another.

**`SqlDialect` is five copies** — inventory, frontdesk, boarding, library,
transport — and the last three plugins have each avoided adding a sixth:
`accounting.ohada` needed no driver branch at all, and `school.expenses` and
this plugin each carry a one-method `RowLocking` instead. Every instant here
comes from an injected `ClockPort` and the daily rate is looked up by comparing
DATE strings, precisely so `CURDATE()` never appears — so the row lock is the
only thing left to branch on.

---

## 7. Verification

```
lint failures: 0
Domain imports nothing outside Domain/
Infrastructure/Http imports no repository
no SUM() on a money column · no NOW()/CURDATE()/DATE() · no (float) on money
upsert() used, never a hand-written ON DUPLICATE KEY
9 migrations, all in tenant-template; migrations/ holds none
no school_id or tenant_id anywhere

contract resolves · internals -> ScopeViolationException
RequestConnection is ONE object · module.json mirrors Provider
10/10 route handlers resolvable · 11/11 contract methods implemented

OK (97 tests, 27518 assertions)   [unit 56 / integration 41]
```

Falsifiability checks that were actually run:

- the resolver, 5 injected slips → **5/5 caught**
- the `%.{scale}F` hydrator rule reverted → the REAL round-trip test **fails**
- the differential suite **skips**, not passes, without the Elimu tree
- `CollectedTotal::rowCounts()` vs `Payment::countsAsCollected()` compared over
  all 40 combinations of the two columns

## 8. Mistakes I made

1. **An operator-precedence slip** in `FeePrice::mirrorIsStale()`:
   `! $a === $b` parses as `(! $a) === $b`, so it was always `false`. `php -l`
   passed. Found by reading it back, not by a tool.
2. **I claimed `ohadaTrimestreDuMois()` exists.** It does not — there is no
   month-to-term function on the PHP side at all. Corrected in four files.
3. **I claimed `ohadaTrimestres([])` returns `[]`.** It returns the standard
   calendar's terms, because `?:` is falsy-tested. The real finding (§4.4) is
   better than the one I asserted.
4. **I predicted a non-breaking-space divergence** that does not exist (§4.5).
5. **I asserted `DECIMAL(15,8)` survives into SQLite.** LetMigrate's grammar
   compiles it to a literal `REAL`; there is no DECIMAL left to be advisory
   about. The corrected test is stronger.
6. **I guessed `40000.0001` for the reprint.** It is exactly `40000.0000` —
   the round trip is lossless at eight places.
7. **Two miscounts** — a 30-item list asserted as 29, and two column counts in
   migration docblocks (9/8 written as 8/7).
8. **A precomposed string literal** in a test asserting against a decomposed
   result: visually identical, different bytes. Rewritten with explicit escapes.

---

## 16. The school's billing currency (added 2026-11-13)

This section ports `school_currency`, the last of the four legacy tables that no
plugin owned. It is an accounting setting, so it belongs with the money rather
than with the school's identity. `school-directory`'s PORT.md declines it as out
of scope, and it changes how amounts are read, which is why it is set apart.

**Status: ported as code, a migration, and tests. Not run in a browser, not run
through the HTTP pipeline, and not run against MariaDB or MySQL.** The tests run
against a migrated SQLite database through the real service.

### 16.1 What the legacy does

```
CREATE TABLE school_currency (school_id, currency ENUM('USD','CDF','UGX'))   accounter/_bootstrap.php:215
INSERT ... ON DUPLICATE KEY UPDATE currency = VALUES(currency)               accounter/api/save_school_currency.php:28
SELECT currency; 'USD' when no row                                           accounter/api/save_school_currency.php:21
require _auth_guard.php   (the accountant area only)                         accounter/api/save_school_currency.php:5
```

The guard admits an accountant login, or an administrator who entered the
accountant PIN. A comment on the stock screen says the same thing: changing the
billing currency "belongs to" the accounting area (`stocks/_footer.php:59`).

Reads are not gated, and the currency is the default the screens fall back to.

### 16.2 The shape

- **Singleton.** `school_id` is gone, because one school per database makes it
  always the same value. The table holds one row, `slot = 1`, unique.
- **The currency is validated on the way in** against `Currency` (USD, CDF,
  UGX). A CHECK constraint is not portable across the three drivers.
- **`updated_by` and `updated_at` are kept.** The legacy kept neither. Only the
  last change is recorded, and that is a decision: a history table would be a
  second money-adjacent ledger, and nothing in the legacy reads one.

### 16.3 What a change does, and what it does not

Every stored amount in this module is USD: `amount_usd` is the canonical value,
and the currency a payment carries is the currency it was RECEIVED in
(`FeeService::display()` renders from the USD at the day's rate). So:

- a change **never rewrites a stored payment**.
  `SchoolCurrencyFlowTest::changing_the_currency_rewrites_no_stored_payment`
  compares every row of `payments` before and after two changes;
- a change decides the **default** currency of a payment that names none, and the
  **rendering** of an amount shown from now on;
- a receipt printed before the change keeps the currency it was printed in.

The default moved. `FeeService::recordPayment()` took a literal `'USD'` in its
signature, which ignored a school that had chosen another. It now takes `null`
and falls back to `schoolCurrency()`. A school that never chose still gets USD.

The canonical unit itself is not new: the legacy already documents that USD
remains the unit for all payment math (`accounter/_bootstrap.php:247`).

### 16.4 Decisions

**A blank is refused, not defaulted.** `Currency::fromInput('')` answers USD. That
is right for a payment that named no currency, and wrong for the school's own
setting: a blank field would silently re-price every new receipt. The service
refuses a blank with 422 before it reaches the value object.
`SchoolCurrencyFlowTest::clearing_the_currency_is_refused_rather_than_saved_as_empty`
found this. The first version saved USD.

**Changing the currency needs `fees:currency`.** The legacy's gate was an
accountant login or the accountant PIN, which are two ways of getting one
permission. The port asks for the permission and does not model how it is
granted. The clerk's `fees:collect` and `fees:trash` do NOT imply it, because a
clerk who takes money has no business re-pricing the school.
`SchoolCurrencyAuthorizationTest` asserts the 403 for a guest and for a clerk,
asserts nothing was written, and asserts that a currency saved by an authorised
caller is not moved by a refused one.

**Reading is open to any identified caller.** The code names a currency, not an
amount, and the legacy screens that display it were never gated on it.

**A refusal is a 403 and says so.** `FeeRefused::forbidden()` carries the status
the legacy's JSON guard would have returned. `FeeRefused::unavailable()` answers
503 when the repository is not bound, rather than writing nowhere.

### 16.5 Wiring

- `module.json`: `GET /api/fees/currency` (`fees.currency.show`) and
  `PUT /api/fees/currency` (`fees.currency.change`). The routes went from 10 to 12.
- `SchoolFeesContract` gained `schoolCurrency()` and `changeSchoolCurrency()`. The
  surface went from 11 methods to 13.
- `SchoolCurrencyRepository` is bound with `bindInternal` from the request
  connection, like every other repository here.
- The `fees:currency` permission has to exist in the project's authorization
  policy. This repository does not ship that policy, so a project that does not
  add the permission cannot change the currency at all. That is the safe failure.

### 16.6 Known limitations

- **UGX precision is not verified.** The display path renders `amount × rate`
  through `DailyRate::fromUsd()`. How many decimals a UGX receipt carries was not
  measured here, and UGX has no minor unit in ISO 4217. A UGX receipt should be
  checked by a person before a school relies on it.
- **No history of changes.** Only the last `updated_by` and `updated_at` are
  kept (§16.2).
- **The default moves for new payments only.** A school that changes currency
  mid-term will see two currencies on one term's receipts. The legacy did the
  same, and the port does not hide it.

### 16.7 Legacy citations, all asserted

Each `file.php:NN` in this section is asserted by `tests/Integration/LegacyClaimsTest.php`
in both directions.

- `accounter/_bootstrap.php:215`, `accounter/_bootstrap.php:247`
- `accounter/api/save_school_currency.php:5`, `:21`, `:28`
- `stocks/_footer.php:59`

## 17. The payments ledger and the fee grid (read models, 2026-11-15)

Two read models were added so the admin UI has something real to show. Both
are read-only and both go through the published contract.

| Read | Contract | Route (JSON / page) |
|---|---|---|
| The ledger: live or binned payments, newest first, filtered and paged | `ledger()` → `PaymentLedgerPageView` | `GET /api/fees/payments` · `GET /fees/payments` |
| The grid: fee types, every class × type price, the rate those USD figures used | `schedule()` → `FeeScheduleView` | `GET /fees/schedule` (price check: `GET /api/fees/amount`) |

**The ledger row is narrower than the payment.** No `printed_balance` (a figure
on a slip, not a debt), no `trash_reason` (a staff note), no recorder id, no
`family_batch_id`. Asserted as an exact key set in `LedgerReadTest`.

**Filters.** `state` (live | trashed), `status` (all | active | archived |
deleted | cancelled), `from`/`to` (whole days, on `time_inserted`), `school_year`,
`q` (receipt, pupil id, reference; LIKE escaped with `!`). An invalid date is
ignored, not guessed.

**Known gaps — do not claim them:**

- **No class filter, and no pupil name.** A payment row carries neither. Both
  live on the pupil in `school.people`, which this plugin does not depend on.
  Adding either means a published contract from that module, not a join.
- **No write path for the fee grid.** The grid is read-only; the legacy's
  `saveClassFee` / `saveClassType` equivalents are not ported.
- **No totals on the ledger page.** A sum over a filtered page would be a
  second arithmetic; the collected total is `collected()`.
- **No display (native-currency) amount per receipt.** `PaymentView` computes
  it at the receipt's own rate; the list shows the USD fact and the currency
  received in.
- **Read-only UI.** Removing and restoring a payment already exist as JSON
  movements (`POST /api/fees/payments/{id}/trash|restore`); no control for them
  is on the page yet.

**The grid's USD column is the resolver's answer.** `FeeScheduleRowView` calls
`FeePrice::usdAt()` at the rate `FeeService` uses for every price, so the grid
and `feeFor()` agree on a class by construction. `ScheduleReadTest` asserts it
for every configured row, and a mutation that reads the stored USD mirror
instead fails it.
