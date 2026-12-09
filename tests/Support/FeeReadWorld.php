<?php

declare(strict_types=1);

namespace Plugins\SchoolFees\Tests\Support;

use AlfacodeTeam\PhpServicePlatform\Kernel\Database\TransactionManager;
use Plugins\SchoolFees\Application\Services\FeeService;
use Plugins\SchoolFees\Domain\Calendar\SchoolCalendar;
use Plugins\SchoolFees\Infrastructure\Persistence\DailyRateRepository;
use Plugins\SchoolFees\Infrastructure\Persistence\FeeCatalogueRepository;
use Plugins\SchoolFees\Infrastructure\Persistence\PaymentRepository;

/**
 * One school's fee configuration and ledger, built THROUGH the real service.
 *
 * Used by the read-model tests and by the fixture dump that feeds the admin
 * UI tests. Configuration is written with SQL — there is no write path for the
 * fee grid in this plugin yet, and that gap is stated in docs/PORT.md — but
 * every PAYMENT is recorded by {@see FeeService::receivePayment()}, so the
 * ledger the page is shown is the one the service actually writes.
 */
final class FeeReadWorld
{
    public const TODAY = '2026-11-15 10:00:00';

    public static function db(): SqliteDatabase
    {
        return SqliteDatabase::migrated(dirname(__DIR__, 2) . '/database/tenant-template');
    }

    /**
     * Fee types, a class × type grid with three shapes of price, and the day's rate.
     *
     *   6eme A / Minerval   USD mirror only, no native amount
     *   __global__ / Uniforme   the school-wide price, USD only
     *   5eme B / Minerval   a franc price typed by the accountant, with a STALE
     *                       USD mirror — the native amount must win
     */
    public static function seedConfiguration(SqliteDatabase $db): void
    {
        $db->execute(
            "INSERT INTO payment_types (label, is_default, is_individual, billing_cycle)
             VALUES ('Minerval', 1, 0, 'mensuel'), ('Uniforme', 0, 0, 'unique')",
        );

        $db->execute(
            "INSERT INTO class_type_fees (class_level, payment_type, fee_usd, fee_amount, fee_currency)
             VALUES ('6eme A', 'Minerval', '10.00000000', '0.0000', 'USD'),
                    ('__global__', 'Uniforme', '20.00000000', '0.0000', 'USD'),
                    ('5eme B', 'Minerval', '12.90322581', '40000.0000', 'CDF')",
        );

        $db->execute(
            "INSERT INTO exchange_rates_daily (rate_date, rate_cdf, rate_ugx, source)
             VALUES ('2026-11-15', '2800.0000', '3700.0000', 'saisi')",
        );
    }

    /** @param list<string> $receipts */
    public static function service(SqliteDatabase $db, FrozenClock $clock, array $receipts): FeeService
    {
        return new FeeService(
            catalogueRepository: new FeeCatalogueRepository($db),
            payments:            new PaymentRepository($db),
            ratesRepository:     new DailyRateRepository($db),
            transaction:         new TransactionManager($db),
            receipts:            new FixedReceiptNumbers($receipts),
            clock:               $clock,
            identity:            FrozenIdentity::accountant(),
            calendar:            SchoolCalendar::standard(),
        );
    }

    /**
     * Four payments across three months, two school years, two methods, one
     * binned. Every one goes through the real write path.
     *
     * Months are OBSERVED, not invented: 8 = September, 9 = October, 10 = November
     * (0 is January), the same indices the service's own tests use.
     */
    public static function seedLedger(FeeService $service, FrozenClock $clock): void
    {
        $clock->set('2026-09-14 09:00:00');
        $service->receivePayment(
            studentId: 'STU-1', className: '6eme A', feeType: 'Minerval',
            amountUsd: '10.00000000', months: [8], feeTypes: ['Minerval', 'Uniforme'],
            method: 'cash', schoolYear: '2025-2026',
        );

        $clock->set('2026-10-02 11:30:00');
        $service->receivePayment(
            studentId: 'STU-2', className: '5eme B', feeType: 'Minerval',
            amountUsd: '14.28571429', months: [9], feeTypes: ['Minerval'],
            currency: 'CDF', method: 'bank', reference: 'VIR-778', schoolYear: '2026-2027',
        );

        $clock->set('2026-11-03 14:05:00');
        $service->receivePayment(
            studentId: 'STU-3', className: '6eme A', feeType: 'Uniforme',
            amountUsd: '20.00000000', months: [10], feeTypes: ['Uniforme'],
            method: 'mobile', reference: 'MP-45', schoolYear: '2026-2027',
        );

        $clock->set('2026-11-10 16:20:00');
        $binned = $service->receivePayment(
            studentId: 'STU-1', className: '6eme A', feeType: 'Minerval',
            amountUsd: '5.00000000', months: [10], feeTypes: ['Minerval'],
            method: 'cash', schoolYear: '2026-2027',
        );
        $service->trashPayment($binned->paymentId, 'Saisie en double.');
    }
}
