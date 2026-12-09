<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Domain\ValueObjects;

/**
 * Whether the accountant or the administrator took the money.
 * `payments.recorded_by_role ENUM('comptable','admin') NULL`.
 *
 * WHY IT IS NOT DERIVABLE FROM THE PIN, which is the whole reason the column
 * exists. The legacy explains it exactly:
 *
 *   *"Le PIN ne le dit pas : l'administrateur qui traverse le module saisit
 *   celui du comptable, et la base verrait deux fois la même personne. La
 *   SESSION, elle, le sait — `comptable_login` n'est posé qu'à la connexion
 *   d'un vrai comptable, tandis que l'administrateur n'a que le marqueur de
 *   PIN."*
 *
 * And why it is written at the moment of the payment rather than reconstructed:
 * *"c'est la seule occasion où l'information existe."*
 *
 * NULL IS A REAL VALUE AND MUST STAY ONE. Every row written before the column
 * existed has it, and the legacy refuses to guess: *"Les lignes antérieures
 * restent NULL : on ne devine pas rétroactivement qui a encaissé en mars.
 * L'interface affiche alors « non enregistré », ce qui est la vérité, plutôt
 * que de prêter ces paiements au comptable en poste."* Defaulting it to
 * `comptable` would attribute thousands of historical payments to whoever holds
 * the till today, which is a false audit trail rather than a missing one.
 *
 * THIS MODULE DOES NOT DECIDE WHICH ONE APPLIES. The distinction is about how
 * the actor authenticated, which is the project's business — see {@see Actor}
 * for why no PIN comparison was ported. The service takes the role it is given.
 */
enum RecorderRole: string
{
    case Accountant    = 'comptable';
    case Administrator = 'admin';

    /** Null stays null. See the class docblock. */
    public static function stored(?string $raw): ?self
    {
        $text = strtolower(trim((string) $raw));

        return $text === '' ? null : self::tryFrom($text);
    }

    public function label(): string
    {
        return match ($this) {
            self::Accountant    => 'Comptabilité',
            self::Administrator => 'Administration',
        };
    }
}
