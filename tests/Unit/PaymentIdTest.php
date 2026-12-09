<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolFees\Domain\ValueObjects\PaymentId;

/**
 * The receipt number — ten random digits, which the legacy inserts with no
 * uniqueness check and no unique key.
 *
 * The collision probability is quoted in {@see PaymentId}'s docblock. It is
 * MEASURED here, because a probability stated in a comment nobody can run is a
 * probability nobody should believe.
 */
final class PaymentIdTest extends TestCase
{
    private const SPACE = 10_000_000_000;   // 10^10, ten digits

    #[Test]
    public function test_the_quoted_collision_probabilities_are_what_the_formula_gives(): void
    {
        // 1 − exp(−n²/2N), the standard birthday approximation.
        $p = static fn (int $n): float => 1.0 - exp(-($n ** 2) / (2 * self::SPACE));

        self::assertSame('0.50%',  sprintf('%.2f%%', $p(10_000) * 100));
        self::assertSame('11.75%', sprintf('%.2f%%', $p(50_000) * 100));
        self::assertSame('39.35%', sprintf('%.2f%%', $p(100_000) * 100));
    }

    #[Test]
    public function test_the_formula_matches_a_simulation_on_a_smaller_space(): void
    {
        // The real space is too large to simulate, so the SAME formula is
        // checked against a brute-force count on a space small enough to draw
        // from exhaustively. If the approximation is right at 10^5 it is right
        // at 10^10 — the error term shrinks with N.
        $space  = 100_000;
        $draws  = 400;
        $trials = 400;

        mt_srand(20261108);

        $collided = 0;
        for ($t = 0; $t < $trials; $t++) {
            $seen = [];
            for ($i = 0; $i < $draws; $i++) {
                $v = mt_rand(0, $space - 1);
                if (isset($seen[$v])) {
                    $collided++;
                    break;
                }
                $seen[$v] = true;
            }
        }

        $measured  = $collided / $trials;
        $predicted = 1.0 - exp(-($draws ** 2) / (2 * $space));

        self::assertGreaterThan(0.0, $measured, 'no collision at all would mean the draw is not random');
        self::assertLessThan(
            0.06,
            abs($measured - $predicted),
            sprintf('measured %.4f vs predicted %.4f', $measured, $predicted),
        );
    }

    #[Test]
    public function test_a_generated_id_is_always_exactly_ten_digits(): void
    {
        for ($i = 0; $i < 2_000; $i++) {
            $id = PaymentId::generate();
            self::assertSame(10, strlen($id->value));
            self::assertSame(1, preg_match('/\A\d{10}\z/', $id->value));
            // Round-trips through validation, which a zero-padded low number
            // would not if the pattern allowed fewer digits.
            self::assertTrue(PaymentId::of($id->value)->equals($id));
        }
    }

    #[Test]
    public function test_the_pattern_is_anchored_with_A_and_z_not_caret_and_dollar(): void
    {
        // PCRE's `$` matches immediately before a trailing newline, so
        // `^\d{10}$` accepts "1234567890\n". That string then travels through a
        // VARCHAR, a URL and a PDF as a different value from the one it
        // compares equal to.
        self::assertSame(1, preg_match('/^\d{10}$/', "1234567890\n"));
        self::assertSame(0, preg_match(PaymentId::PATTERN, "1234567890\n"));

        // of() trims, so a trailing newline is accepted after trimming —
        // which is the correct reading of whitespace around a form field.
        self::assertSame('1234567890', PaymentId::of("1234567890\n")->value);

        // But an EMBEDDED newline is refused, which `^...$` would allow in
        // multiline mode and which trimming cannot reach.
        $this->expectException(\InvalidArgumentException::class);
        PaymentId::of("12345\n67890");
    }

    #[Test]
    public function test_a_malformed_id_is_refused_on_input_and_tolerated_from_storage(): void
    {
        foreach (['', '123', '12345678901', 'abcdefghij', '123456789a', '-123456789'] as $bad) {
            try {
                PaymentId::of($bad);
                self::fail('accepted ' . var_export($bad, true));
            } catch (\InvalidArgumentException) {
                // expected
            }
        }

        // From a stored row it is NOT refused: the column has no constraint, so
        // rows predating any validation may hold anything, and dropping them
        // from every total to enforce a format would lose money the school
        // actually received.
        self::assertSame('legacy-7', PaymentId::stored('legacy-7')->value);
        self::assertSame('', PaymentId::stored(null)->value);
    }
}
