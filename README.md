# hkm-plugin-school-fees

Fee configuration and the payments ledger for the HKM Kernel (`solves:
school.fees`).

It owns **one** fee resolver, and the balance a pupil owes is **derived** —
never read from a column a client wrote.

```
requires: database.management
exposes:  Plugins\SchoolFees\API\Contracts\SchoolFeesContract
routes:   10 under /api/fees, behind the `auth` filter
tables:   9, one school per database (no school_id)
```

## What it owns

| Table | What it holds |
|---|---|
| `payments` | the ledger — every franc received |
| `payment_types` | the catalogue of fee labels, and each one's periodicity |
| `class_fees` | one price per class, no type |
| `class_type_fees` | a price per class **and** type — the resolver's main table |
| `class_term_fees` | a price per class, type **and** term |
| `individual_fees` | a price agreed for one pupil. **0 means exempt** |
| `internat_fees` | boarding, its own catalogue keyed by label |
| `payment_groups` | ties the rows of one multi-type transaction together |
| `exchange_rates_daily` | the rate in force each day |

`payments`, `payment_types` and `class_fees` have **no `CREATE TABLE` anywhere
in the legacy tree**. Their migrations reconstruct the schema from `ALTER`
statements and `INSERT` column lists, and name the source of every column.

## The fee resolver

One fee, one class, optionally one pupil and one term. The order is
load-bearing:

```
1. the pupil's own price          individual_fees    PRESENCE — 0 is an exemption
2. this class's per-term price    class_term_fees    when a term is asked
3. __global__'s per-term price    class_term_fees
4. this class's price             class_type_fees    > 0
5. __global__'s price             class_type_fees    > 0
6. boarding                       internat_fees      > 0
7. nothing                        → zero
```

Rungs 1–3 test **presence**; rungs 4–6 test **`> 0`**. That is three different
meanings of zero, and flattening them bills a sponsored child the full
minerval.

The legacy has **two** resolvers — `ohadaFrais()` in PHP and
`obtenirFraisClasse()` in JavaScript — each with a docblock warning the reader
that the other must not drift. `FeeResolver` replaces both.

`explain()` returns which rung answered, so a figure can be explained to a
parent who disputes it. The legacy has a whole read-only page
(`acc_diag_frais.php`) that re-implements the lookup in order to narrate it.

## Class names match the way the database compares them

Every fee is keyed on `class_level`, a `VARCHAR` in an accent- and
case-insensitive collation. The database holds `2ème année Électricité` and
`2eme annee Electricite` to be **one name**; PHP and JavaScript index byte for
byte. So a price is filed under one spelling, looked up under the other, and the
class's fee silently vanishes.

`ClassKey` folds the name the way the collation does — and is deliberately
**stronger** than any of the legacy's three implementations, which between them
cannot fold a decomposed accent or a Latin letter Unicode does not decompose.
`uq_class_fee` then makes a surviving collision a loud failure instead of a
silent overwrite.

## The balance

`addPayment.php` reads both money figures off the request body, checks only that
they are not negative, and inserts:

```php
$paymentUSD = (float)($body['payment'] ?? 0);
$balanceUSD = (float)($body['balance'] ?? 0);
```

The server never consults a fee table, so `{"payment": 1, "balance": 0}` records
a pupil as fully paid for one dollar.

Here the **amount** comes from the caller — the accountant counted the notes —
and the **balance** is derived from the fee schedule and the ledger, inside a
transaction, with the pupil's rows locked. The stored column is kept so a
receipt reprints the figure that was printed on it, and `PaymentView` calls it
`printed_balance` rather than `balance`.

## Usage

```php
// module.json
{ "requires": ["school.fees"] }
```

```php
final class SomeController
{
    public function __construct(private readonly SchoolFeesContract $fees) {}

    public function show(string $studentId): Response
    {
        return Response::json(
            $this->fees->accountFor($studentId, '6eme A', ['Minerval', 'Uniforme'])->toArray(),
        );
    }
}
```

Every amount crosses the boundary as an **exact decimal string**
(`'94000.00000000'`), never a float and never a Domain type.

### What the caller decides

`accountFor()` and `receivePayment()` take the list of fee labels the pupil is
charged. This module does **not** derive it: whether a pupil boards is
`school.boarding`'s answer, and a day pupil resolved against a boarding label
would otherwise be billed for a bed. The legacy gates that with `estInterne()`
and says so — *"The price is per class; WHO may be charged it is gated
separately."*

## Routes

| Method | Path | Handler |
|---|---|---|
| GET | `/api/fees/amount` | one resolved fee, with its origin |
| GET | `/api/fees/accounts/{studentId}` | what a pupil owes, derived |
| GET | `/api/fees/pupils/{studentId}/payments` | a pupil's history |
| GET | `/api/fees/payments/{paymentId}` | one receipt |
| POST | `/api/fees/payments` | record money received |
| POST | `/api/fees/payments/{paymentId}/trash` | bin it, with a reason |
| POST | `/api/fees/payments/{paymentId}/restore` | take it back out |
| GET | `/api/fees/collected` | total received |
| GET | `/api/fees/rate` | the rate on a date, and its provenance |
| GET | `/api/fees/diagnostics` | fee rows no lookup can reach |

Permissions: `fees:collect` to record, `fees:trash` to bin or restore. Reads are
ungated here — who may see a pupil's account is the project's decision.

## Unblocking the two modules that were waiting

`school.expenses` returned 503 on every write until something implemented its
`TreasuryLedger`; `accounting.ohada` needed a `JournalSource`. Both adapters are
**thirty lines in the consumer or the project**, not here — those interfaces live
in the consumers' internal layer, and one of them returns another plugin's
Domain type. `docs/PORT.md` writes both out.

## Configuration

No env vars. The billing calendar is a container binding
(`Provider::CALENDAR`), defaulting to September–June — `[8,9,10,11,0,1,2,3,4,5]`,
which is what both legacy declarations hold.

## Tests

```
php vendor/bin/phpunit --testsuite unit         # 56 tests
php vendor/bin/phpunit --testsuite integration  # 41 tests
```

The unit suite loads the **real, unmodified** `_ohada.php` and `_rates_lib.php`
from the Elimu tree and diffs against them. Without that tree the differential
tests **skip** — they never pass without their oracle.

The resolver the accountant sees is JavaScript and cannot be executed here, so
those cases live in `FeeResolutionTranscriptTest`, which quotes the source line
each one was read from and claims only what a hand-read table can claim.
