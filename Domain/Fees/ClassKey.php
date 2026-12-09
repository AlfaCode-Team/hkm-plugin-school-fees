<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\Fees;

/**
 * The "loose" key of a class name — what the DATABASE considers one name.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * WHY THIS EXISTS: THE TARIFF THAT DISAPPEARS.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * Every fee table keys its price on `class_level`, a VARCHAR, in a
 * `utf8mb4_..._ai_ci` collation. The database therefore holds
 * "2ème année Électricité" and "2eme annee Electricite" to be ONE name, and
 * files the price under whichever spelling arrived the day it was entered.
 * PHP and JavaScript index their arrays byte for byte. So the price is written
 * under one spelling and looked up under the other, the lookup misses, and the
 * resolver returns 0 — the class's fee has silently vanished and the pupils in
 * it owe nothing.
 *
 * The legacy knows. It has THREE implementations of this normalisation —
 * `ohadaCleClasse()` in `_ohada.php`, `cleClasse()` in `_footer.php`, and
 * `diagCleClasse()` in `_diag_frais.php` — plus a whole read-only diagnostic
 * page (`acc_diag_frais.php`) and a repair tool (`acc_reparer_classes.php`)
 * written to find and fix the damage after the fact.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * THIS IMPLEMENTATION IS DELIBERATELY STRONGER THAN ALL THREE. MEASURED.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * `ohadaCleClasse()` — the one the LEDGER uses — lowercases, then substitutes a
 * table of 34 accented characters. Run against a name whose accents are stored
 * DECOMPOSED (an 'e' followed by U+0301, which is what macOS filesystems and
 * some paste paths produce), the table matches nothing:
 *
 *     ohadaCleClasse("2ème année Électricité")            → "2eme annee electricite"
 *     ohadaCleClasse("2e<U+0301>me anne<U+0301>e …")      → "2éme année électricité"
 *
 * Two different keys for one name that MySQL folds together. Measured, not
 * inferred — {@see tests/Unit/ClassKeyParityTest} runs both. And
 * `_diag_frais.php` lists exactly this as a fatal condition it reports —
 * *"accents DÉCOMPOSÉS (é écrit en deux caractères)"* — so the defect was
 * diagnosed and not fixed.
 *
 * `cleClasse()` — the one the SCREEN uses — does NFD-decompose and strip
 * combining marks, so it handles that case. Neither handles a Latin letter that
 * Unicode does not decompose at all: `Łódź` keeps its 'ł' under both, while
 * `uca1400_ai_ci` folds it to 'l'. So the screen and the ledger disagree about
 * accented names, and BOTH disagree with the database about Polish and Turkish
 * ones.
 *
 * What this class does, in this order:
 *
 *   1. trim, then lowercase (mb_strtolower, so 'É' → 'é' before anything else);
 *   2. NFD-decompose WHEN `intl` is present, so a precomposed 'é' becomes
 *      'e' + U+0301 and takes the same path as a decomposed one;
 *   3. strip every non-spacing mark with `\p{Mn}+` — pure PCRE, no extension;
 *   4. substitute the characters Unicode decomposition does NOT touch (ł, ı,
 *      đ, ø, œ, æ, ß…), because the collation folds those too;
 *   5. collapse whitespace runs to one space.
 *
 * Steps 2 and 3 TOGETHER are what make it independent of `intl`: without the
 * extension a precomposed 'é' survives step 3 and is caught by the table at
 * step 4; with it, both spellings are already bare letters. That is the legacy's
 * own stated requirement — *"l'une dépend de la locale du serveur, l'autre
 * d'une extension qui peut manquer en production. Ici le résultat ne dépend de
 * rien"* — met for a strictly larger set of inputs.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * A STRONGER KEY COLLAPSES MORE NAMES, AND THAT IS THE POINT.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * Two class names that this key folds together can no longer hold two separate
 * prices. That is a deliberate narrowing, and it is safe in exactly one
 * direction: the DATABASE already folded them, so the second row was already
 * overwriting the first — the legacy's `classeEnConflit()` check exists to spot
 * it and `_diag_frais.php` to report it. With `uq_class_fee` on the column the
 * second write now FAILS, loudly, instead of quietly replacing a price. A
 * school that genuinely needs "Section A" and "section a" to cost different
 * amounts cannot express that in this schema and never could.
 */
final readonly class ClassKey
{
    /** The sentinel that means "every class". A real value in `class_level`. */
    public const GLOBAL = '__global__';

    /**
     * Latin letters the collation folds that Unicode decomposition does not.
     *
     * NFD turns 'é' into 'e' + a combining mark, which step 3 strips. It does
     * NOT touch these — they are distinct letters, not accented ones — yet
     * `utf8mb4_uca1400_ai_ci` folds every one of them to its base. Keys are
     * already lowercase because step 1 ran first.
     *
     * The 34-entry table in `ohadaCleClasse()` is a SUBSET of what steps 2–3
     * already cover, so it is not reproduced; only the gap is listed here.
     */
    private const FOLDING = [
        'ł' => 'l', 'ı' => 'i', 'đ' => 'd', 'ð' => 'd', 'ø' => 'o',
        'þ' => 'th', 'ħ' => 'h', 'ŋ' => 'n', 'ŧ' => 't', 'ƀ' => 'b',
        'œ' => 'oe', 'æ' => 'ae', 'ß' => 'ss', 'ĳ' => 'ij',
    ];

    private function __construct(public string $value) {}

    public static function of(string $className): self
    {
        $s = mb_strtolower(trim($className), 'UTF-8');

        // Decompose when intl is here; the \p{Mn} strip below is what actually
        // removes the marks, so this is an enhancement and never a requirement.
        if (class_exists(\Normalizer::class)) {
            $decomposed = \Normalizer::normalize($s, \Normalizer::FORM_D);
            if (is_string($decomposed)) {
                $s = $decomposed;
            }
        }

        $s = (string) preg_replace('/\p{Mn}+/u', '', $s);
        $s = strtr($s, self::FOLDING);
        $s = (string) preg_replace('/\s+/u', ' ', $s);

        return new self($s);
    }

    /** Is this the "every class" sentinel rather than a real class? */
    public function isGlobal(): bool
    {
        return $this->value === self::GLOBAL;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}
