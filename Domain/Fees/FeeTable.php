<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\Fees;

use Plugins\SchoolFees\Domain\Calendar\Term;
use Plugins\SchoolFees\Domain\ValueObjects\Usd;

/**
 * The school's whole fee catalogue, loaded once and indexed for lookup.
 *
 * Five tables, read into five maps, all keyed on {@see ClassKey} so a price
 * filed under one spelling of a class name is found under any other —
 * see that class for the defect this prevents.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * THE INDEX EXISTS FOR A MEASURED REASON, NOT AS A HABIT.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * The legacy builds the same index and says why: *"obtenirFraisClasse() est
 * appelé en boucle serrée (le Suivi parcourt chaque élève × chaque type) : un
 * balayage linéaire par appel se paierait sur une école de 147 classes."* The
 * PHP side does NOT — `ohadaParClasse()` is a `foreach` over the whole map on
 * every miss, called once per pupil per type per month by `ohadaEcritures()`.
 * Pre-keying costs one pass at load and removes that entirely.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * FIRST WRITER WINS, AND THE LEGACY'S "FIRST" IS NOT DETERMINISTIC.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * Two class names that fold to one key cannot both hold a price. Something has
 * to choose, and both legacy implementations choose "the first one seen":
 *
 *   `_indexDe()` (JS)        `for (const k in map) if (!idx.has(key)) idx.set(...)`
 *                            — object insertion order, i.e. the order the
 *                              server serialised the JSON
 *   `ohadaParClasse()` (PHP) `foreach ($map as $k => $v) if (match) return $v`
 *                            — SQL row order, i.e. whatever the engine felt
 *                              like, since neither query has an ORDER BY
 *
 * So the screen and the ledger can pick DIFFERENT rows for the same class, and
 * neither pick is stable across two runs. This port keeps first-writer-wins —
 * there is no better answer available — but {@see collisions()} records every
 * key that had more than one claimant, so the condition is reportable instead
 * of silent. With `uq_class_fee`, `uq_class_type_fees` and
 * `uq_class_term_fees` on the columns, a collision can only arrive in data
 * that predates this port's migrations.
 *
 * That claim was false on SQLite until 2026-11-30: `class_term_fees` declared
 * its unique as `uq_ctf`, the name `class_type_fees` had already taken, and
 * SQLite scopes index names per DATABASE — so the CREATE was skipped, the
 * migration reported success, and the table accepted duplicate
 * (class_level, payment_type, terme) rows. {@see collisions()} was the only
 * thing standing between that and a wrong fee. A database created before the
 * repair migration ran is still in that state.
 */
final class FeeTable
{
    /** @var array<string, array<string, FeePrice>> classKey → type → price */
    private array $byClassAndType = [];

    /** @var array<string, array<string, array<int, Usd>>> classKey → type → 1-based term → price */
    private array $byTerm = [];

    /** @var array<string, FeePrice> classKey → price (the generic class fee) */
    private array $byClass = [];

    /** @var array<string, array<string, FeePrice>> boarding label → classKey → price */
    private array $boarding = [];

    /** @var array<string, array<string, Usd>> studentId → type → price (0 = exempt) */
    private array $individual = [];

    /** @var array<string, BillingCycle> type label → cycle */
    private array $cycles = [];

    /** @var array<string, BillingCycle> boarding label → cycle */
    private array $boardingCycles = [];

    /** @var array<string, true> type labels flagged `is_individual` */
    private array $individualTypes = [];

    /** @var list<array{map: string, key: string, kept: string, dropped: string}> */
    private array $collisions = [];

    public static function empty(): self
    {
        return new self();
    }

    // ── loading ──────────────────────────────────────────────────────────────

    public function withClassTypeFee(string $className, string $type, FeePrice $price): self
    {
        $key = ClassKey::of($className)->value;
        $this->claim('class_type_fees', $key . "\0" . $type, $className, function () use ($key, $type, $price): bool {
            if (isset($this->byClassAndType[$key][$type])) {
                return false;
            }
            $this->byClassAndType[$key][$type] = $price;

            return true;
        });

        return $this;
    }

    public function withTermFee(string $className, string $type, Term $term, Usd $price): self
    {
        $key = ClassKey::of($className)->value;
        $this->claim('class_term_fees', $key . "\0" . $type . "\0" . $term->number(), $className, function () use ($key, $type, $term, $price): bool {
            if (isset($this->byTerm[$key][$type][$term->number()])) {
                return false;
            }
            $this->byTerm[$key][$type][$term->number()] = $price;

            return true;
        });

        return $this;
    }

    public function withClassFee(string $className, FeePrice $price): self
    {
        $key = ClassKey::of($className)->value;
        $this->claim('class_fees', $key, $className, function () use ($key, $price): bool {
            if (isset($this->byClass[$key])) {
                return false;
            }
            $this->byClass[$key] = $price;

            return true;
        });

        return $this;
    }

    public function withBoardingFee(string $label, string $className, FeePrice $price): self
    {
        $key = ClassKey::of($className)->value;
        $this->claim('internat_fees', $label . "\0" . $key, $className, function () use ($label, $key, $price): bool {
            if (isset($this->boarding[$label][$key])) {
                return false;
            }
            $this->boarding[$label][$key] = $price;

            return true;
        });

        return $this;
    }

    /**
     * A price agreed for ONE pupil. ZERO IS AN EXEMPTION.
     *
     * Stored as a `Usd`, and its PRESENCE in the map is the whole signal. The
     * resolver tests `array_key_exists`, never the value — see
     * {@see FeeResolver::resolve()} and the `individual_fees` migration.
     *
     * NOT keyed on {@see ClassKey}: the key is the pupil's identifier, which is
     * an opaque string from the register, so loose matching would be wrong here
     * — two pupils whose ids differ only in case are two pupils.
     */
    public function withIndividualFee(string $studentId, string $type, Usd $price): self
    {
        $this->individual[$studentId][$type] = $price;

        return $this;
    }

    public function withCycle(string $type, BillingCycle $cycle, bool $isIndividualType = false): self
    {
        $this->cycles[$type] = $cycle;

        if ($isIndividualType) {
            $this->individualTypes[$type] = true;
        }

        return $this;
    }

    /**
     * The periodicity of a BOARDING label, which lives on its own table.
     *
     * This is the one place the port corrects rather than reproduces. The
     * legacy's `cycleFrais()` reads `PAYMENT_CYCLES`, built from
     * `payment_types` — and boarding labels are deliberately absent from
     * `payment_types` (see the `internat_fees` migration). So `cycleFrais()`
     * returns its default, `mensuel`, for EVERY boarding fee, whatever
     * `internat_fees.billing_cycle` holds. A school that sets boarding to
     * `unique` is billed for it ten times.
     *
     * The column was added for a reason, stated in `_bootstrap.php`: *"ils
     * n'avaient donc aucune périodicité — ils étaient mensuels par défaut faute
     * de pouvoir dire autre chose."* It is read here because the alternative is
     * shipping a column nothing consults.
     */
    public function withBoardingCycle(string $label, BillingCycle $cycle): self
    {
        $this->boardingCycles[$label] = $cycle;

        return $this;
    }

    // ── reading ──────────────────────────────────────────────────────────────

    public function classTypeFee(ClassKey $class, string $type): ?FeePrice
    {
        return $this->byClassAndType[$class->value][$type] ?? null;
    }

    public function termFee(ClassKey $class, string $type, Term $term): ?Usd
    {
        return $this->byTerm[$class->value][$type][$term->number()] ?? null;
    }

    public function classFee(ClassKey $class): ?FeePrice
    {
        return $this->byClass[$class->value] ?? null;
    }

    public function boardingFee(string $label, ClassKey $class): ?FeePrice
    {
        return $this->boarding[$label][$class->value] ?? null;
    }

    /** True when this label is one of the boarding fees. `ohadaEstInternat()`. */
    public function isBoardingLabel(string $label): bool
    {
        return isset($this->boarding[$label]) || isset($this->boardingCycles[$label]);
    }

    /**
     * The pupil's own price, or null when none was agreed.
     *
     * `array_key_exists`, NOT `??` and NOT a truthiness test: a stored zero is
     * an exemption and must come back as `Usd::zero()`, distinguishable from
     * "no row".
     */
    public function individualFee(string $studentId, string $type): ?Usd
    {
        return array_key_exists($type, $this->individual[$studentId] ?? [])
            ? $this->individual[$studentId][$type]
            : null;
    }

    public function hasIndividualFee(string $studentId, string $type): bool
    {
        return array_key_exists($type, $this->individual[$studentId] ?? []);
    }

    /**
     * The periodicity of a fee label.
     *
     * Boarding labels first, because they are the ones `cycleFrais()` gets
     * wrong; then `payment_types`; then the legacy's default of monthly, which
     * also covers a label absent from both.
     */
    public function cycleOf(string $type): BillingCycle
    {
        return $this->boardingCycles[$type]
            ?? $this->cycles[$type]
            ?? BillingCycle::Monthly;
    }

    /** Is this label flagged `is_individual` in `payment_types`? */
    public function isIndividualType(string $type): bool
    {
        return isset($this->individualTypes[$type]);
    }

    /** @return list<string> every label flagged `is_individual` */
    public function individualTypes(): array
    {
        return array_keys($this->individualTypes);
    }

    /**
     * Class names that folded onto a key another name had already claimed.
     *
     * Empty is the normal case. A non-empty list means at least one price in
     * this catalogue is unreachable, and names which — the question
     * `_diag_frais.php` was written to answer, available here as data instead
     * of as a report a human has to go and run.
     *
     * @return list<array{map: string, key: string, kept: string, dropped: string}>
     */
    public function collisions(): array
    {
        return $this->collisions;
    }

    /** @param callable(): bool $store returns false when the slot was taken */
    private function claim(string $map, string $slot, string $className, callable $store): void
    {
        $previous = $this->claimants[$map][$slot] ?? null;

        if ($store() === false) {
            $this->collisions[] = [
                'map'     => $map,
                'key'     => $slot,
                'kept'    => (string) $previous,
                'dropped' => $className,
            ];

            return;
        }

        $this->claimants[$map][$slot] = $className;
    }

    /** @var array<string, array<string, string>> map → slot → the name that won it */
    private array $claimants = [];
}
