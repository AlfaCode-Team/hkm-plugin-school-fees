<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Tests\Integration;

use AlfacodeTeam\PhpServicePlatform\Kernel\Container\CoreContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Container\ModuleContainer;
use AlfacodeTeam\PhpServicePlatform\Kernel\Exceptions\ScopeViolationException;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\ClockPort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;
use AlfacodeTeam\PhpServicePlatform\Kernel\Security\Identity;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Plugins\SchoolFees\API\Contracts\SchoolFeesContract;
use Plugins\SchoolFees\Application\Contracts\ReceiptNumbers;
use Plugins\SchoolFees\Infrastructure\Http\Controllers\FeeController;
use Plugins\SchoolFees\Infrastructure\Persistence\DailyRateRepository;
use Plugins\SchoolFees\Infrastructure\Persistence\FeeCatalogueRepository;
use Plugins\SchoolFees\Infrastructure\Persistence\PaymentRepository;
use Plugins\SchoolFees\Infrastructure\Persistence\RequestConnection;
use Plugins\SchoolFees\Provider;
use Plugins\SchoolFees\Tests\Support\FrozenClock;
use Plugins\SchoolFees\Tests\Support\FrozenIdentity;
use Plugins\SchoolFees\Tests\Support\SqliteDatabase;

/**
 * The wiring: that the Provider's bindings resolve, that the internals stay
 * internal, and that `module.json` says the same things the Provider does.
 *
 * This is the class of defect `php -l` and a type-checker cannot see — a
 * binding that resolves in a test because the test built it by hand, and fails
 * at runtime because the container could not. Everything here goes through the
 * real `ModuleContainer`.
 */
final class ContractWiringTest extends TestCase
{
    private SqliteDatabase $db;

    protected function setUp(): void
    {
        $this->db = SqliteDatabase::migrated(dirname(__DIR__, 2) . '/database/tenant-template');
    }

    protected function tearDown(): void
    {
        $this->db->discard();
    }

    private function container(): ModuleContainer
    {
        $core = new CoreContainer();
        $core->instance(DatabasePort::class, $this->db);
        $core->instance(ClockPort::class, new FrozenClock('2026-11-08 10:00:00'));
        $core->instance(Identity::class, FrozenIdentity::accountant());

        $container = new ModuleContainer($core);
        $container->setScope('school.fees');
        (new Provider())->register($container);

        return $container;
    }

    #[Test]
    public function test_the_published_contract_resolves_from_the_container(): void
    {
        $service = $this->container()->make(SchoolFeesContract::class);

        self::assertInstanceOf(SchoolFeesContract::class, $service);
    }

    #[Test]
    public function test_the_internals_are_internal(): void
    {
        $container = $this->container();

        foreach ([
            FeeCatalogueRepository::class,
            PaymentRepository::class,
            DailyRateRepository::class,
            ReceiptNumbers::class,
        ] as $internal) {
            // Resolvable from the owning scope…
            self::assertNotNull($container->makeInScope($internal, 'school.fees'));

            // …and not from anywhere else.
            try {
                $container->makeInScope($internal, 'accounting.ohada');
                self::fail("{$internal} is reachable from another module");
            } catch (ScopeViolationException) {
                // expected
            }
        }
    }

    #[Test]
    public function test_the_shared_connection_is_ONE_object(): void
    {
        // The whole reason RequestConnection exists. The Database plugin binds
        // DatabasePort transient, so without the shared wrapper the repository
        // and the TransactionManager would hold two PDO handles and the
        // transaction would not cover the writes.
        $container = $this->container();

        self::assertSame(
            $container->make(RequestConnection::class),
            $container->make(RequestConnection::class),
            'RequestConnection must be shared, or transactions do not hold',
        );
        self::assertSame(
            $container->make(RequestConnection::class)->db,
            $container->make(RequestConnection::class)->db,
        );
    }

    #[Test]
    public function test_the_calendar_binding_defaults_to_september_through_june_and_can_be_overridden(): void
    {
        $calendar = $this->container()->make(Provider::CALENDAR);
        self::assertSame([8, 9, 10, 11, 0, 1, 2, 3, 4, 5], $calendar->months);

        // A project on another calendar binds the key BEFORE register() runs;
        // the Provider's `has()` check then leaves it alone.
        $core = new CoreContainer();
        $core->instance(DatabasePort::class, $this->db);
        $core->instance(ClockPort::class, new FrozenClock());
        $core->instance(Identity::class, FrozenIdentity::accountant());

        $container = new ModuleContainer($core);
        $container->setScope('school.fees');
        $container->bind(
            Provider::CALENDAR,
            static fn (): \Plugins\SchoolFees\Domain\Calendar\SchoolCalendar =>
                \Plugins\SchoolFees\Domain\Calendar\SchoolCalendar::of([0, 1, 2, 3, 4, 5, 6, 7, 8]),
            shared: true,
        );
        (new Provider())->register($container);

        self::assertSame([0, 1, 2, 3, 4, 5, 6, 7, 8], $container->make(Provider::CALENDAR)->months);
    }

    #[Test]
    public function test_module_json_mirrors_the_provider(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/module.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        $provider = new Provider();

        self::assertSame($manifest['solves'], $provider->solves());
        self::assertSame($manifest['requires'], $provider->requires());
        self::assertSame($manifest['exposes'], $provider->exposes());

        // An entry in requires[] pulls that module into EVERY request's graph.
        // The scaffold had four; three were dropped as unused. If one comes
        // back it should be because something here uses it.
        self::assertSame(['database.management'], $provider->requires());
    }

    #[Test]
    public function test_every_declared_route_handler_exists_and_is_callable(): void
    {
        $manifest = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/module.json'),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        // Twelve before the payments ledger and the two Pageflow pages were added:
        // the JSON API moved under a group (see module.json), so the routes are
        // collected from the groups, not read from a top-level key.
        $routes = self::routesOf($manifest);
        self::assertCount(15, $routes);

        foreach ($routes as $route) {
            [$class, $method] = explode('@', $route['handler'], 2);

            self::assertTrue(class_exists($class), "{$class} does not exist");
            self::assertTrue(
                method_exists($class, $method),
                "{$class}::{$method}() does not exist",
            );

            $reflection = new \ReflectionMethod($class, $method);
            self::assertTrue($reflection->isPublic(), "{$class}::{$method}() is not public");

            // Every route path must start with a slash and name a parameter
            // type the kernel knows. A path that could never match used to be
            // a permanent silent 404; it now fails the boot, and this catches
            // it before the boot does.
            self::assertStringStartsWith('/', $route['path'] === '' ? '/' : $route['path']);
            foreach (self::parameters($route['path']) as [$name, $type]) {
                self::assertContains(
                    $type,
                    ['num', 'alpha', 'alphanum', 'slug', 'uuid', 'segment', 'any', 'path'],
                    "route {$route['path']} uses an unknown parameter type {{$name}:{$type}}",
                );
            }
        }
    }

    #[Test]
    public function test_the_controller_resolves_with_the_contract_injected(): void
    {
        $container = $this->container();
        $controller = $container->makeInScope(FeeController::class, 'school.fees');

        self::assertInstanceOf(FeeController::class, $controller);
    }

    #[Test]
    public function test_every_contract_method_is_implemented_by_the_service(): void
    {
        $service = $this->container()->make(SchoolFeesContract::class);

        $declared = (new \ReflectionClass(SchoolFeesContract::class))->getMethods();
        self::assertNotSame([], $declared);

        foreach ($declared as $method) {
            self::assertTrue(
                method_exists($service, $method->getName()),
                "the service does not implement {$method->getName()}()",
            );

            // And with a compatible signature — a required parameter the
            // interface does not declare would be a fatal the moment a route
            // called it, and nothing static catches it.
            $implementation = new \ReflectionMethod($service, $method->getName());
            self::assertLessThanOrEqual(
                $method->getNumberOfParameters(),
                $implementation->getNumberOfRequiredParameters(),
                "{$method->getName()}() requires more arguments than the contract declares",
            );
        }

        // Eleven before the school currency (two added); ledger() and schedule() since.
        self::assertCount(15, $declared, 'the contract surface changed; update docs/PORT.md');
    }

    /**
     * Every route the manifest declares: top-level routes[] plus each group's
     * routes[], recursively. Groups expand at boot, so this is what the kernel
     * will actually compile.
     *
     * @param array<string,mixed> $manifest
     * @return list<array<string,mixed>>
     */
    private static function routesOf(array $manifest): array
    {
        $collected = $manifest['routes'] ?? [];

        $walk = static function (array $groups) use (&$walk, &$collected): void {
            foreach ($groups as $group) {
                foreach ($group['routes'] ?? [] as $route) {
                    $collected[] = $route;
                }
                $walk($group['groups'] ?? []);
            }
        };
        $walk($manifest['groups'] ?? []);

        return $collected;
    }

    /** @return list<array{0: string, 1: string}> */
    private static function parameters(string $path): array
    {
        preg_match_all('/\{(\w+):(\w+)\}/', $path, $matches, PREG_SET_ORDER);

        return array_map(
            static fn (array $m): array => [$m[1], $m[2]],
            $matches,
        );
    }

    /**
     * THE TRANSIENT PORT. The Database plugin binds `DatabasePort` transiently, so
     * every make() yields a new adapter. `ModuleContainer::bind()` takes
     * `bool $shared = false`: a RequestConnection bound without `shared: true`
     * re-runs its factory on each resolution, so the repositories and the
     * transaction manager would hold different handles and a rollback would undo
     * nothing. The port below is cloned on every make(), which is that behaviour.
     */
    #[Test]
    public function the_connection_is_SHARED_even_when_the_port_binding_is_transient(): void
    {
        $base = $this->db;

        $core = new \AlfacodeTeam\PhpServicePlatform\Kernel\Container\CoreContainer();
        $core->bind(
            \AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort::class,
            static fn (): \AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort => clone $base,
        );

        $container = new \AlfacodeTeam\PhpServicePlatform\Kernel\Container\ModuleContainer($core);
        $container->setScope('school.fees');
        (new \Plugins\SchoolFees\Provider())->register($container);

        self::assertNotSame(
            $core->make(\AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort::class),
            $core->make(\AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort::class),
            'the port binding under test is not transient, so this test proves nothing',
        );

        $first  = $container->make(\Plugins\SchoolFees\Infrastructure\Persistence\RequestConnection::class);
        $second = $container->make(\Plugins\SchoolFees\Infrastructure\Persistence\RequestConnection::class);

        self::assertSame($first, $second, 'RequestConnection is not shared');
        self::assertSame($first->db, $second->db, 'two repositories would hold different handles');
    }
}
