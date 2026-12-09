<?php

declare(strict_types=1);

namespace Plugins\SchoolFees;

use AlfacodeTeam\PhpServicePlatform\Kernel\Container\ModuleContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Contracts\ModuleContract;
use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use AlfacodeTeam\PhpServicePlatform\Kernel\Events\EventBus;
use AlfacodeTeam\PhpServicePlatform\Kernel\Pipelines\Cli\CliPipeline;
use AlfacodeTeam\PhpServicePlatform\Kernel\Pipelines\Http\HttpPipeline;
use AlfacodeTeam\PhpServicePlatform\Kernel\Pipelines\Worker\WorkerPipeline;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\SystemClock;
use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;
use Plugins\SchoolFees\API\Contracts\SchoolFeesContract;
use Plugins\SchoolFees\Application\Contracts\ReceiptNumbers;
use Plugins\SchoolFees\Application\Services\FeeService;
use Plugins\SchoolFees\Domain\Calendar\SchoolCalendar;
use Plugins\SchoolFees\Infrastructure\Identity\RandomReceiptNumbers;
use Plugins\SchoolFees\Infrastructure\Persistence\DailyRateRepository;
use Plugins\SchoolFees\Infrastructure\Persistence\FeeCatalogueRepository;
use Plugins\SchoolFees\Infrastructure\Persistence\SchoolCurrencyRepository;
use Plugins\SchoolFees\Infrastructure\Persistence\PaymentRepository;
use Plugins\SchoolFees\Infrastructure\Persistence\RequestConnection;

/**
 * Wires `school.fees` — fee configuration and the payments ledger.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * `requires()` MIRRORS `module.json` EXACTLY, AND IS DELIBERATELY SHORT.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * The scaffold declared four domains — `database.management`, `audit.trail`,
 * `school.people`, `school.classes`. Only the first is kept, and the reason
 * matters: an entry in `requires[]` pulls that module into EVERY request's
 * dependency graph, so its `register()` runs and its bindings are built whether
 * or not this request touches it.
 *
 *   `audit.trail`     nothing here writes an audit row. The ledger IS the audit
 *                     trail — `recorded_by`, `trashed_by`, `trash_reason` — and
 *                     a second one would be a second place to disagree.
 *   `school.people`   this module keys on `student_id` as an OPAQUE STRING and
 *                     never resolves it to a pupil. `individual_fees` carries
 *                     `student_name` as a snapshot precisely so the register is
 *                     not needed to read a price.
 *   `school.classes`  likewise: `class_level` is matched as text, loosely, by
 *                     {@see Domain\Fees\ClassKey}. Requiring the register to
 *                     price a class would make a fee lookup fail when the class
 *                     list is unavailable.
 *
 * Who the pupil is and whether the class exists are the CALLER's questions —
 * which is also why {@see SchoolFeesContract::accountFor()} takes the fee
 * labels rather than deriving them.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * ONE DatabasePort PER REQUEST, SHARED, OR THE TRANSACTIONS DO NOT HOLD.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * The Database plugin binds `DatabasePort` as a TRANSIENT: every `make()` is a
 * new adapter with a new PDO handle. Resolving it once for the repository and
 * once for `TransactionManager` therefore gives two connections, and the
 * `BEGIN` on one does not cover the writes on the other — so
 * {@see PaymentRepository::lockPupilLedger()} would refuse the lock on a
 * correctly bracketed write, and the derived balance would be computed outside
 * any transaction at all. {@see RequestConnection} is the one shared handle.
 *
 * ──────────────────────────────────────────────────────────────────────────
 * THE SCHOOL CALENDAR IS BOUND, NOT HARD-CODED, AND HAS A SAFE DEFAULT.
 * ──────────────────────────────────────────────────────────────────────────
 *
 * `[8,9,10,11,0,1,2,3,4,5]` — September to June — is what both legacy
 * declarations hold, so it is the default. It is a BINDING rather than a
 * constant because a school on another calendar must be able to say so, and
 * because both legacy implementations silently substitute this list for an
 * empty configured one (see {@see SchoolCalendar}). An override is a project
 * decision, expressed where project decisions live.
 */
final class Provider implements ModuleContract
{
    /** Override to put the school on a different billing calendar. */
    public const CALENDAR = 'school.fees.calendar';

    public function solves(): string
    {
        return 'school.fees';
    }

    /** @return list<string> module DOMAINS — mirrors module.json "requires" */
    public function requires(): array
    {
        return ['database.management'];
    }

    /** @return list<class-string> */
    public function exposes(): array
    {
        return [SchoolFeesContract::class];
    }

    public function register(ModuleContainer $container): void
    {
        // Shared, so the repositories and the TransactionManager hold the SAME
        // connection. See the class docblock.
        $container->bind(
            RequestConnection::class,
            static fn ($c): RequestConnection => new RequestConnection($c->make(DatabasePort::class)),
            shared: true,
        );

        $container->bindInternal(
            FeeCatalogueRepository::class,
            static fn ($c): FeeCatalogueRepository => new FeeCatalogueRepository(
                $c->make(RequestConnection::class)->db,
            ),
        );

        $container->bindInternal(
            PaymentRepository::class,
            static fn ($c): PaymentRepository => new PaymentRepository(
                $c->make(RequestConnection::class)->db,
            ),
        );

        $container->bindInternal(
            DailyRateRepository::class,
            static fn ($c): DailyRateRepository => new DailyRateRepository(
                $c->make(RequestConnection::class)->db,
            ),
        );

        $container->bindInternal(
            SchoolCurrencyRepository::class,
            static fn ($c): SchoolCurrencyRepository => new SchoolCurrencyRepository(
                $c->make(RequestConnection::class)->db,
            ),
        );

        $container->bindInternal(
            ReceiptNumbers::class,
            static fn (): ReceiptNumbers => new RandomReceiptNumbers(),
        );

        // The default calendar. A project rebinds this key to put the school on
        // its own; bound here rather than left unbound so a missing override is
        // the documented September-to-June year and not a resolution failure.
        if (! $container->has(self::CALENDAR)) {
            $container->bind(
                self::CALENDAR,
                static fn (): SchoolCalendar => SchoolCalendar::standard(),
                shared: true,
            );
        }

        $container->bind(
            SchoolFeesContract::class,
            static fn ($c): FeeService => new FeeService(
                catalogueRepository: $c->make(FeeCatalogueRepository::class),
                payments:            $c->make(PaymentRepository::class),
                ratesRepository:     $c->make(DailyRateRepository::class),
                transaction:         new TransactionManager($c->make(RequestConnection::class)->db),
                receipts:            $c->make(ReceiptNumbers::class),
                clock:               $c->has(ClockPort::class)
                    ? $c->make(ClockPort::class)
                    : new SystemClock(),
                identity:            $c->make(Identity::class),
                calendar:            $c->make(self::CALENDAR),
                currencies:          $c->make(SchoolCurrencyRepository::class),
            ),
        );
    }

    public function boot(HttpPipeline $http, CliPipeline $cli, WorkerPipeline $worker, EventBus $events): void
    {
        // Nothing. This module emits no events and hooks no stage.
        //
        // A payment is worth announcing — `addPayment.php` notifies the pupil's
        // parents — but notification is not this module's domain, and the
        // legacy's own implementation shows why putting it here is wrong: it
        // `require_once`s a `NotificationDispatcher`, calls it inside a
        // `try { } catch (Throwable)` that swallows the failure to an
        // `error_log`, and lets the CALLER suppress it with a `notify: false`
        // in the request body.
        //
        // The right shape is an integration event this module emits and
        // whoever owns messaging subscribes to — and it is not here yet,
        // because an event with no subscriber is a contract nobody has agreed
        // to and one more thing to version. docs/PORT.md records it.
    }
}
