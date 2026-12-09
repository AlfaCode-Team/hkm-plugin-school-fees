<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\Fees;

/**
 * Which rung of {@see FeeResolver} produced a price.
 *
 * The legacy cannot answer this — both resolvers return a bare float — and the
 * cost shows up twice. A parent disputing a figure gets "the system says so",
 * and `acc_diag_frais.php` exists as a separate read-only page that
 * re-implements the lookup in order to narrate it. Naming the rung makes the
 * figure explicable from the figure's own code path.
 */
enum FeeOrigin: string
{
    case Individual   = 'individual';
    case ClassTerm    = 'class_term';
    case GlobalTerm   = 'global_term';
    case ClassType    = 'class_type';
    case GlobalType   = 'global_type';
    case Boarding     = 'boarding';
    case Unconfigured = 'unconfigured';

    public function label(): string
    {
        return match ($this) {
            self::Individual   => 'Tarif individuel de l’élève',
            self::ClassTerm    => 'Tarif du trimestre pour cette classe',
            self::GlobalTerm   => 'Tarif du trimestre, toutes classes',
            self::ClassType    => 'Tarif de cette classe',
            self::GlobalType   => 'Tarif toutes classes',
            self::Boarding     => 'Tarif d’internat',
            self::Unconfigured => 'Aucun tarif configuré',
        };
    }

    /** Was the price agreed for this pupil alone? Then it is an exemption or a bourse. */
    public function isNegotiated(): bool
    {
        return $this === self::Individual;
    }
}
