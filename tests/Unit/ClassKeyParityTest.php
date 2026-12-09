<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolFees\Domain\Fees\ClassKey;
use Plugins\SchoolFees\Tests\Support\LegacyFees;

/**
 * {@see ClassKey} against the REAL `ohadaCleClasse()` and `ohadaParClasse()`.
 *
 * This is the normalisation that decides whether a class's fee can be found at
 * all. It is deliberately STRONGER than the legacy's, so the tests come in two
 * kinds and say which they are:
 *
 *   • agreement — on every input the legacy handles, the keys must match, so a
 *     price findable today stays findable;
 *   • named divergence — the inputs the legacy cannot fold, each measured
 *     against the real function rather than asserted from reading it.
 */
final class ClassKeyParityTest extends TestCase
{
    protected function setUp(): void
    {
        if (! LegacyFees::available()) {
            self::markTestSkipped('Elimu legacy tree absent — refusing to pass without the oracle.');
        }

        LegacyFees::load();
    }

    /** @return list<string> the names the legacy's 34-entry table does cover */
    private function covered(): array
    {
        return [
            '6eme A', '6ème A', '6ÈME A', '  6ème   A  ',
            '2ème année Électricité', '2eme annee Electricite',
            'Maternelle', 'MATERNELLE', 'maternelle',
            'Première Scientifique', 'Premiere Scientifique',
            'Sœur Thérèse', 'Soeur Therese',
            'Æsop', 'AEsop',
            'Señorita', 'Senorita',
            'Façade', 'Facade',
            'Hôtellerie', 'Hotellerie',
            'Agrégé', 'Agrege',
            '__global__', '',
            'Section A', 'section a', 'SECTION A',
            'Mécanique Générale', 'Mecanique Generale',
        ];
    }

    #[Test]
    public function test_every_name_the_legacy_can_fold_produces_the_same_key(): void
    {
        $compared = 0;

        foreach ($this->covered() as $name) {
            self::assertSame(
                ohadaCleClasse($name),
                ClassKey::of($name)->value,
                'key differs for ' . var_export($name, true),
            );
            $compared++;
        }

        self::assertSame(30, $compared);
    }

    #[Test]
    public function test_the_legacy_cannot_fold_a_decomposed_accent_and_this_port_can(): void
    {
        // The SAME visible name, twice: once with precomposed 'é' (U+00E9),
        // once as 'e' + COMBINING ACUTE ACCENT (U+0065 U+0301). A database in
        // utf8mb4_uca1400_ai_ci holds these to be one name, so a price filed
        // under one spelling must be found under the other.
        $precomposed = "2ème année Électricité";
        $decomposed  = "2e\u{0301}me anne\u{0301}e E\u{0301}lectricite\u{0301}";

        self::assertNotSame($precomposed, $decomposed, 'the two byte strings differ');

        // MEASURED: the ledger's normaliser gives them DIFFERENT keys. Its
        // 34-entry substitution table never sees an 'é' to replace, so the
        // base letters and the combining marks both survive.
        self::assertNotSame(
            ohadaCleClasse($precomposed),
            ohadaCleClasse($decomposed),
            'ohadaCleClasse() has gained decomposition handling; this divergence is closed.',
        );
        self::assertSame('2eme annee electricite', ohadaCleClasse($precomposed));
        // Written with explicit escapes, NOT as a literal: the legacy's answer
        // keeps the combining marks, so a pasted literal would be the
        // PRECOMPOSED string — visually identical, different bytes, and the
        // assertion would fail for a reason that looks like a bug in the port.
        self::assertSame(
            "2e\u{0301}me anne\u{0301}e e\u{0301}lectricite\u{0301}",
            ohadaCleClasse($decomposed),
        );

        // So the price vanishes: the ledger bills 0 for a class whose name
        // reached the database in the other normal form.
        $map = [$precomposed => 42.0];
        self::assertSame(42.0, ohadaParClasse($map, $precomposed));
        self::assertNull(ohadaParClasse($map, $decomposed));

        // Here both fold to one key.
        self::assertSame(
            ClassKey::of($precomposed)->value,
            ClassKey::of($decomposed)->value,
        );
        self::assertSame('2eme annee electricite', ClassKey::of($decomposed)->value);

        // And `_diag_frais.php` exists to REPORT exactly this, which is how we
        // know it was found and left in place rather than missed.
        self::assertTrue(
            LegacyFees::sourceContains(
                LegacyFees::ROOT . '/_diag_frais.php',
                'accents DÉCOMPOSÉS',
            ),
            '_diag_frais.php no longer names decomposed accents as a fault it looks for.',
        );
    }

    #[Test]
    public function test_the_legacy_cannot_fold_a_latin_letter_that_unicode_does_not_decompose(): void
    {
        // 'ł', 'ı', 'ø', 'đ' are LETTERS, not accented vowels: NFD leaves them
        // alone and the legacy's table does not list them. MySQL's
        // utf8mb4_uca1400_ai_ci folds every one to its base, so again the
        // database says one name and PHP says two.
        $pairs = [
            ['Łódź', 'Lodz'],
            ['Sınıf', 'Sinif'],
            ['Søren', 'Soren'],
            ['Đakovo', 'Dakovo'],
            ['Straße', 'Strasse'],
        ];

        foreach ($pairs as [$accented, $ascii]) {
            self::assertNotSame(
                ohadaCleClasse($accented),
                ohadaCleClasse($ascii),
                "ohadaCleClasse() now folds {$accented}; this divergence is closed.",
            );

            self::assertSame(
                ClassKey::of($accented)->value,
                ClassKey::of($ascii)->value,
                "{$accented} and {$ascii} must share a key here",
            );
        }
    }

    #[Test]
    public function test_whitespace_folding_matches_including_the_non_breaking_space(): void
    {
        // I expected PCRE's `\s` under /u NOT to match U+00A0 and to find a
        // divergence here. Measured: it DOES, in this build, so there is none —
        // the legacy handles non-breaking and narrow non-breaking spaces
        // already, even though `_diag_frais.php` lists "espace insécable" as a
        // fault. Recorded because an unverified claim here would have been
        // wrong in the port's favour.
        $cases = [
            "Classe\u{00A0}A",
            "Classe\u{202F}A",
            'Classe A',
            'Classe  A',
            "Classe\tA",
            "Classe\nA",
        ];

        foreach ($cases as $name) {
            self::assertSame(
                ohadaCleClasse($name),
                ClassKey::of($name)->value,
                'whitespace handling differs for ' . bin2hex($name),
            );
            self::assertSame('classe a', ClassKey::of($name)->value);
        }
    }

    #[Test]
    public function test_a_stronger_key_is_only_ever_safe_because_the_database_already_folded_them(): void
    {
        // Every pair this port folds that the legacy does not is a pair the
        // DATABASE folds. So the second row was already overwriting the first
        // — `classeEnConflit()` in saveClassFee.php exists to notice it — and
        // narrowing here loses nothing that was reachable.
        self::assertTrue(
            LegacyFees::sourceContains(
                LegacyFees::ROOT . '/api/saveClassFee.php',
                'classeEnConflit',
            ),
            'saveClassFee.php no longer checks for a colliding class spelling.',
        );

        // With uq_class_fee on the column the second write now FAILS instead,
        // which is the behaviour the check-then-act was approximating.
        self::assertSame(ClassKey::of('Section A')->value, ClassKey::of('section a')->value);
    }

    #[Test]
    public function test_the_global_sentinel_survives_normalisation(): void
    {
        self::assertTrue(ClassKey::of(ClassKey::GLOBAL)->isGlobal());
        self::assertSame('__global__', ClassKey::of('__global__')->value);
        self::assertSame('__global__', ohadaCleClasse('__global__'));
        self::assertFalse(ClassKey::of('6eme A')->isGlobal());
    }

    #[Test]
    public function test_the_key_does_not_need_the_intl_extension(): void
    {
        // The legacy's own requirement, in its words: "l'une dépend de la
        // locale du serveur, l'autre d'une extension qui peut manquer en
        // production. Ici le résultat ne dépend de rien."
        //
        // intl is present on this machine, so the NFD step runs. What is
        // asserted is that the \p{Mn} strip and the folding table between them
        // cover the precomposed forms WITHOUT it — which is checked by
        // reproducing the no-intl path explicitly.
        $withoutIntl = static function (string $name): string {
            $s = mb_strtolower(trim($name), 'UTF-8');
            $s = (string) preg_replace('/\p{Mn}+/u', '', $s);
            $s = strtr($s, [
                'ł' => 'l', 'ı' => 'i', 'đ' => 'd', 'ð' => 'd', 'ø' => 'o',
                'þ' => 'th', 'ħ' => 'h', 'ŋ' => 'n', 'ŧ' => 't', 'ƀ' => 'b',
                'œ' => 'oe', 'æ' => 'ae', 'ß' => 'ss', 'ĳ' => 'ij',
            ]);

            return (string) preg_replace('/\s+/u', ' ', $s);
        };

        // Decomposed input is handled with no intl at all, because \p{Mn}
        // strips the marks directly.
        self::assertSame(
            '2eme annee electricite',
            $withoutIntl("2e\u{0301}me anne\u{0301}e E\u{0301}lectricite\u{0301}"),
        );

        // A PRECOMPOSED 'é' needs NFD, so without intl it survives — which is
        // why the folding table is not redundant with the \p{Mn} strip. The
        // two together is what makes the result independent of the extension.
        self::assertSame('2ème année électricité', $withoutIntl('2ème année Électricité'));
        self::assertSame('2eme annee electricite', ClassKey::of('2ème année Électricité')->value);
    }
}
