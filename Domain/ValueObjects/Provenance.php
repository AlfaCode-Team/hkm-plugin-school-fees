<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\ValueObjects;

/**
 * Where a {@see DailyRate} came from — the legacy's `exact` flag, given names.
 *
 * `tauxDuJour()` returns a boolean it calls `exact`, and explains what it is
 * for: *"`exact` dit laquelle de ces quatre réponses a été donnée, ce qui
 * permet à l'interface de distinguer « le taux du jour est fixé » de « on
 * travaille encore sur celui d'avant »."*
 *
 * A boolean cannot carry that, because it collapses the two answers that are
 * NOT today's row into one. "Yesterday's rate, because nobody has opened the
 * till yet this morning" is normal; "2800, because this school has never set a
 * rate at all" means every franc figure on every screen is a guess. The
 * interface needs to say different things about them, so they are different
 * values.
 */
enum Provenance: string
{
    /** A row exists for the day that was asked about. */
    case Set = 'set';

    /** No row for that day; the most recent earlier one is in force. */
    case CarriedForward = 'carried_forward';

    /** No row at all. `tauxDefauts()`: CDF 2800, UGX 3700. */
    case Default = 'default';

    public function label(): string
    {
        return match ($this) {
            self::Set            => 'Taux du jour',
            self::CarriedForward => 'Taux reporté',
            self::Default        => 'Taux par défaut',
        };
    }
}
