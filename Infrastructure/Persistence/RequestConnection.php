<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Infrastructure\Persistence;

use AlfacodeTeam\PhpServicePlatform\Kernel\Ports\DatabasePort;

/**
 * The ONE DatabasePort this request uses, held so that everything shares it.
 *
 * WHY THIS EXISTS, AND IT IS NOT DECORATION. `TransactionManager` takes a
 * `DatabasePort` in its constructor and calls `beginTransaction()` on it;
 * {@see PaymentRepository::lockPupilLedger()} asks `inTransaction()` on ITS
 * DatabasePort before it will emit `FOR UPDATE`. If those are two different
 * instances, the second answers `false` for a transaction the first opened —
 * so the lock is refused on a correctly bracketed write, and worse, a future
 * `BEGIN` on one connection does not cover statements run on the other.
 *
 * THAT IS NOT HYPOTHETICAL. The Database plugin binds `DatabasePort` as a
 * TRANSIENT: every `make()` returns a new adapter with a new PDO handle. A
 * provider that resolves the port twice — once for the repository, once for
 * the transaction manager — therefore gets two connections, and its
 * transactions silently do not cover its writes. The kernel's own
 * `withPorts([...])` path uses `instance()` and IS shared, which is exactly
 * what makes this dangerous: it works in the default wiring and breaks under
 * the Database plugin, which is the wiring that matters for tenancy.
 *
 * So the port is resolved ONCE, into a `shared: true` binding, and both
 * consumers are handed the same object. Bound publicly rather than with
 * `bindInternal()` on purpose: it holds nothing another module could not
 * resolve from the core container anyway, and an internal binding cannot be
 * marked shared.
 *
 * REQUEST-SCOPED, NEVER APP-LIFETIME. The binding lives in the
 * `ModuleContainer`, which is discarded on `reset()`. Holding a connection in
 * the `CoreContainer` or a static would leak it across requests under
 * OpenSwoole, which for a database-per-tenant deployment means serving one
 * school's request from another school's database.
 */
final readonly class RequestConnection
{
    public function __construct(public DatabasePort $db) {}
}
