<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Infrastructure\Persistence;

use Plugins\SchoolFees\Domain\Entities\Payment;
use Plugins\SchoolFees\Domain\Ledger\PaymentMonths;
use Plugins\SchoolFees\Domain\ValueObjects\Actor;
use Plugins\SchoolFees\Domain\ValueObjects\Currency;
use Plugins\SchoolFees\Domain\ValueObjects\PaymentId;
use Plugins\SchoolFees\Domain\ValueObjects\PaymentMethod;
use Plugins\SchoolFees\Domain\ValueObjects\RecordState;
use Plugins\SchoolFees\Domain\ValueObjects\RecorderRole;
use Plugins\SchoolFees\Domain\ValueObjects\Usd;

/**
 * Rows → domain objects. The only place that knows column names.
 *
 * ══════════════════════════════════════════════════════════════════════════
 *  NEVER `(string)` A VALUE OUT OF A MONEY COLUMN. THE `%.{scale}F` RULE.
 * ══════════════════════════════════════════════════════════════════════════
 *
 * On MySQL a `DECIMAL` arrives from PDO as a STRING, so `(string)` is a no-op
 * and everything works. On SQLite a `DECIMAL` has no native type: the column
 * realises as `REAL`, PDO hands back a PHP float, and two things break — both
 * measured, in `school.expenses`, with the test that caught them:
 *
 *   `0.00000001`         → `(string)` gives `'1.0E-8'`. The scaled parser
 *                          refuses exponent notation, so the amount reads as
 *                          ZERO. A payment of one hundred-millionth of a
 *                          dollar — a single franc at a plausible rate —
 *                          silently vanishes.
 *   `9999999.99999999`   → `(string)` gives `'10000000'`, because PHP's
 *                          `precision` ini is 14 significant digits and the
 *                          value needs 15. The amount gains a cent and loses
 *                          its decimals.
 *
 * `sprintf('%.8F', ...)` is immune to both: it is not affected by `precision`
 * and never produces an exponent. The capital `F` matters — lowercase `%f` is
 * locale-aware and would emit a comma for a decimal separator in a French
 * locale, which the parser also refuses.
 *
 * {@see decimal()} is therefore the ONLY way a money column is read here, and
 * the integration suite asserts the round trip through real `REAL` storage.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * AND NEVER TRUST `createFromFormat` TO RETURN `false`.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * It returns an OBJECT for `'0000-00-00 00:00:00'` (year −1),
 * `'2026-02-30'` (→ 2026-03-02) and `'2026-13-01'` (→ 2027-01-01). All three
 * are reachable: MySQL's zero date is what a `DATETIME NOT NULL` column holds
 * in a pre-strict-mode install, and `payments.time_inserted` is a TIMESTAMP
 * whose zero value reads the same way. `getLastErrors()` is the only
 * discriminator, so {@see instant()} reads it.
 */
final class FeeHydrator
{
    /** @param array<string, mixed> $row */
    public static function payment(array $row): Payment
    {
        return Payment::reconstitute(
            id: (int) ($row['id'] ?? 0),
            paymentId: PaymentId::stored(self::text($row, 'payment_id')),
            studentId: self::text($row, 'student_id'),
            feeType: self::text($row, 'motife'),
            schoolYear: self::nullableText($row, 'school_year'),
            months: PaymentMonths::stored(self::nullableText($row, 'months')),
            amount: Usd::stored(self::decimal($row, 'payment', Usd::SCALE)),
            printedBalance: Usd::stored(self::decimal($row, 'balance', Usd::SCALE)),
            currency: Currency::stored(self::text($row, 'currency')),
            method: PaymentMethod::fromInput(self::text($row, 'payment_method')),
            reference: self::text($row, 'payment_ref'),
            familyBatchId: self::nullableText($row, 'family_batch_id'),
            recordedBy: Actor::of(
                self::text($row, 'recorded_by'),
                self::text($row, 'recorded_by_name'),
            ),
            recorderRole: RecorderRole::stored(self::nullableText($row, 'recorded_by_role')),
            receivedAt: self::instant(self::nullableText($row, 'time_inserted')),
            // TINYINT(1) arrives as 0/1 on MySQL and as an int on SQLite; a
            // legacy row may hold '0' as a string. All three read correctly.
            edited: (bool) ((int) ($row['edited'] ?? 0)),
            status: self::text($row, 'status') !== '' ? self::text($row, 'status') : 'active',
            recordState: RecordState::stored(self::text($row, 'record_state')),
            trashedAt: ($t = self::nullableText($row, 'trashed_at')) !== null
                ? self::nullableInstant($t)
                : null,
            trashedBy: self::nullableText($row, 'trashed_by'),
            trashReason: self::nullableText($row, 'trash_reason'),
        );
    }

    /**
     * A money column, as an exact decimal STRING.
     *
     * See the class docblock. The float branch is the whole point: on SQLite a
     * `DECIMAL` is a `REAL` and `(string)` loses the value.
     *
     * @param array<string, mixed> $row
     */
    public static function decimal(array $row, string $key, int $scale): string
    {
        $value = $row[$key] ?? null;

        if (is_float($value) || is_int($value)) {
            return sprintf('%.' . $scale . 'F', $value);
        }

        return self::text($row, $key);
    }

    /** @param array<string, mixed> $row */
    public static function text(array $row, string $key): string
    {
        $value = $row[$key] ?? null;

        return $value === null ? '' : (string) $value;
    }

    /** @param array<string, mixed> $row */
    public static function nullableText(array $row, string $key): ?string
    {
        $value = $row[$key] ?? null;

        if ($value === null) {
            return null;
        }

        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    /**
     * A stored timestamp, strictly.
     *
     * Falls back to the Unix epoch for an unreadable value rather than
     * throwing: a payment with a corrupt timestamp is still money the school
     * received, and refusing to load it would remove it from every total. The
     * epoch sorts first, which is also the right place for "we do not know
     * when" in a list ordered by recency.
     */
    private static function instant(?string $raw): \DateTimeImmutable
    {
        return self::nullableInstant($raw) ?? new \DateTimeImmutable('@0');
    }

    private static function nullableInstant(?string $raw): ?\DateTimeImmutable
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $raw = trim($raw);

        foreach (['Y-m-d H:i:s', 'Y-m-d\TH:i:sP', 'Y-m-d'] as $format) {
            $parsed = \DateTimeImmutable::createFromFormat($format, $raw);

            // THE ONLY RELIABLE CHECK. `$parsed` is an object for
            // '0000-00-00 00:00:00', '2026-02-30' and '2026-13-01'; the errors
            // array is what distinguishes them from a real date.
            if ($parsed === false) {
                continue;
            }

            $errors = \DateTimeImmutable::getLastErrors();

            if ($errors === false
                || (($errors['warning_count'] ?? 0) === 0 && ($errors['error_count'] ?? 0) === 0)) {
                return $parsed;
            }
        }

        return null;
    }
}
