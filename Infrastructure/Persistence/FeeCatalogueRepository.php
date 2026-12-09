<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\RepositoryException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use Plugins\SchoolFees\Domain\Calendar\Term;
use Plugins\SchoolFees\Domain\Fees\BillingCycle;
use Plugins\SchoolFees\Domain\Fees\FeePrice;
use Plugins\SchoolFees\Domain\Fees\FeeTable;
use Plugins\SchoolFees\Domain\ValueObjects\Usd;

/**
 * Loads the whole fee catalogue — five tables plus the type list — in one pass.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * A FAILED READ THROWS. IT DOES NOT RETURN AN EMPTY CATALOGUE.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * `ohadaChargerFrais()` wraps each of its four queries in
 * `try { ... } catch (Exception $e) {}` and returns whatever it managed to
 * read. So one failing query — a missing table on a cold install, a lock
 * timeout, a permissions change — yields a catalogue with that map EMPTY, and
 * an empty map is indistinguishable from "this school configures no per-term
 * prices". Every pupil then resolves to the next rung down, or to zero.
 *
 * That is the most expensive possible failure mode for this module: it bills
 * nothing and reports success. A school whose `individual_fees` read failed
 * bills its sponsored pupils the full minerval; one whose `class_type_fees`
 * read failed bills everybody nothing. Both look like a working screen.
 *
 * So every query here is inside ONE try/catch that re-throws. A catalogue that
 * could not be read fully is not a catalogue.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * `fraisTables()` LISTS FIVE TABLES AND ONLY THREE CAN EVER MATCH.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * The native amount is selected only from the tables that HAVE it:
 * `class_fees`, `class_type_fees`, `internat_fees`. `class_term_fees` and
 * `individual_fees` were never given `fee_amount`/`fee_currency` by any
 * migration, so `fraisResynchroniser()`'s `information_schema` check skips them
 * on every run — see the `class_term_fees` migration. Selecting columns that do
 * not exist would be the error; reading those two as dollars-only is the
 * accurate reflection of the schema.
 */
final readonly class FeeCatalogueRepository
{
    public function __construct(private DatabasePort $db) {}

    /**
     * The whole catalogue.
     *
     * @throws RepositoryException when ANY part of it could not be read
     */
    public function load(): FeeTable
    {
        $table = FeeTable::empty();

        try {
            foreach ($this->db->query(
                'SELECT label, is_default, is_individual, billing_cycle FROM payment_types',
            ) as $row) {
                $table->withCycle(
                    FeeHydrator::text($row, 'label'),
                    BillingCycle::stored(FeeHydrator::text($row, 'billing_cycle')),
                    (bool) ((int) ($row['is_individual'] ?? 0)),
                );
            }

            foreach ($this->db->query(
                'SELECT class_level, fee_usd, fee_amount, fee_currency FROM class_fees',
            ) as $row) {
                $table->withClassFee(
                    FeeHydrator::text($row, 'class_level'),
                    $this->price($row),
                );
            }

            foreach ($this->db->query(
                'SELECT class_level, payment_type, fee_usd, fee_amount, fee_currency FROM class_type_fees',
            ) as $row) {
                $table->withClassTypeFee(
                    FeeHydrator::text($row, 'class_level'),
                    FeeHydrator::text($row, 'payment_type'),
                    $this->price($row),
                );
            }

            foreach ($this->db->query(
                'SELECT class_level, payment_type, terme, fee_usd FROM class_term_fees',
            ) as $row) {
                // A `terme` the column should not hold is SKIPPED, not coerced.
                // Term::storedNumber() returns null for 0 or a negative, and the
                // lookup then misses and falls through to the single class
                // amount — which is what a school with no per-term pricing gets
                // anyway. Coercing it would price one term at another's rate.
                $term = Term::storedNumber($row['terme'] ?? null);

                if ($term === null) {
                    continue;
                }

                $table->withTermFee(
                    FeeHydrator::text($row, 'class_level'),
                    FeeHydrator::text($row, 'payment_type'),
                    $term,
                    Usd::stored(FeeHydrator::decimal($row, 'fee_usd', Usd::SCALE)),
                );
            }

            foreach ($this->db->query(
                'SELECT label, class_level, fee_usd, fee_amount, fee_currency, billing_cycle FROM internat_fees',
            ) as $row) {
                $label = FeeHydrator::text($row, 'label');

                $table->withBoardingFee(
                    $label,
                    FeeHydrator::text($row, 'class_level'),
                    $this->price($row),
                );
                // The periodicity `cycleFrais()` cannot see, because boarding
                // labels are absent from `payment_types`. See FeeTable.
                $table->withBoardingCycle(
                    $label,
                    BillingCycle::stored(FeeHydrator::text($row, 'billing_cycle')),
                );
            }

            foreach ($this->db->query(
                'SELECT student_id, payment_type, fee_usd FROM individual_fees',
            ) as $row) {
                // ZERO IS AN EXEMPTION. Loaded unconditionally — no `> 0`
                // filter, no `array_filter` — because the resolver tests
                // PRESENCE. See the individual_fees migration.
                $table->withIndividualFee(
                    FeeHydrator::text($row, 'student_id'),
                    FeeHydrator::text($row, 'payment_type'),
                    Usd::stored(FeeHydrator::decimal($row, 'fee_usd', Usd::SCALE)),
                );
            }
        } catch (\PDOException $e) {
            throw new RepositoryException(
                'Le catalogue des frais n’a pas pu être lu intégralement.',
                layer: 'repository.fees.catalogue',
                previous: $e,
            );
        }

        return $table;
    }

    /**
     * The class × type price rows as stored — the rungs 4–5 of the resolver.
     *
     * For the fee-configuration screen. The prices are the SAME `FeePrice`
     * objects the resolver reads, so a row's USD figure is `usdAt($rate)` on
     * the caller's side, which is the resolver's own answer for that rung, not
     * a second arithmetic. Ordered by a fixed literal.
     *
     * @return list<array{classLevel:string,paymentType:string,price:FeePrice}>
     * @throws RepositoryException
     */
    public function classTypeRows(): array
    {
        try {
            $rows = $this->db->query(
                'SELECT class_level, payment_type, fee_usd, fee_amount, fee_currency
                   FROM class_type_fees
                  ORDER BY class_level ASC, payment_type ASC',
            );
        } catch (\Throwable $e) {
            throw new RepositoryException(
                'La grille des frais n’a pas pu être lue.',
                layer: 'repository.fees.catalogue',
                previous: $e,
            );
        }

        return array_map(
            fn (array $row): array => [
                'classLevel'  => FeeHydrator::text($row, 'class_level'),
                'paymentType' => FeeHydrator::text($row, 'payment_type'),
                'price'       => $this->price($row),
            ],
            $rows,
        );
    }

    /**
     * The fee types — `payment_types`. Labels are what every ledger row and
     * every price row keys on, so the screen lists them beside the grid.
     *
     * @return list<array{label:string,billingCycle:string,individual:bool,isDefault:bool}>
     * @throws RepositoryException
     */
    public function feeTypeRows(): array
    {
        try {
            $rows = $this->db->query(
                'SELECT label, is_default, is_individual, billing_cycle
                   FROM payment_types
                  ORDER BY label ASC',
            );
        } catch (\Throwable $e) {
            throw new RepositoryException(
                'Les types de frais n’ont pas pu être lus.',
                layer: 'repository.fees.catalogue',
                previous: $e,
            );
        }

        return array_map(
            static fn (array $row): array => [
                'label'        => FeeHydrator::text($row, 'label'),
                'billingCycle' => BillingCycle::stored(FeeHydrator::text($row, 'billing_cycle'))->value,
                'individual'   => (bool) ((int) ($row['is_individual'] ?? 0)),
                'isDefault'    => (bool) ((int) ($row['is_default'] ?? 0)),
            ],
            $rows,
        );
    }

    /** @param array<string, mixed> $row */
    private function price(array $row): FeePrice
    {
        return FeePrice::fromRow(
            FeeHydrator::decimal($row, 'fee_amount', 4),
            FeeHydrator::text($row, 'fee_currency'),
            FeeHydrator::decimal($row, 'fee_usd', Usd::SCALE),
        );
    }
}
