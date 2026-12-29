<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Packman\Testkit\Support\Database\SuiteDatabaseConnection;
use Packman\Testkit\Support\Database\TestDatabaseGuard;
use Tenant\Postgres\Enums\ObservedEffect;
use Tenant\Postgres\Enums\OperationStatus;
use Tenant\Postgres\Exceptions\Claim\ClaimUnavailable;
use Tenant\Postgres\Internal\Database\DbRow;
use Tenant\Postgres\OperationReceipt;
use Tenant\Postgres\Tests\Feature\TenantPostgresTestCase;
use Tenant\Postgres\Tests\Support\VerifiedDropCatalog;

uses(TenantPostgresTestCase::class)->group('pg');

beforeEach(function (): void {
    TestDatabaseGuard::assertDestructiveSafe(SuiteDatabaseConnection::pgsqlIdentity());
    DB::connection('pgsql')->statement('DROP SCHEMA IF EXISTS public CASCADE');
    DB::connection('pgsql')->statement('CREATE SCHEMA public');
    DB::purge('pgsql');
    $this->migrateSchemaSets(['axiomasoft/tenant-postgres:tenant-postgres'], 'pgsql');
});

it('returns database_count from 1 to 0 when a verified drop is published', function (bool $cancelled): void {
    $connection = DB::connection('pgsql');
    $fixture = VerifiedDropCatalog::seed($connection, 'dropped', cancelRequested: $cancelled);

    expect(VerifiedDropCatalog::databaseCount($connection))->toBe(1)
        ->and(VerifiedDropCatalog::placeableClusterId($connection))->toBeNull();

    $receipt = $fixture->journal->reconcile($fixture->operation, $fixture->admission);

    expect($receipt->status)->toBe($cancelled ? OperationStatus::Cancelled : OperationStatus::Succeeded)
        ->and($receipt->observedEffect)->toBe(ObservedEffect::Dropped)
        ->and($receipt->cancellationRequested)->toBe($cancelled)
        ->and(VerifiedDropCatalog::databaseCount($connection))->toBe(0)
        ->and(VerifiedDropCatalog::placeableClusterId($connection))->toBe(VerifiedDropCatalog::ClusterId);
    $resource = $connection->table('tenant_pg_resources')->where('id', VerifiedDropCatalog::ResourceId)->first();
    expect($resource)->not->toBeNull();
    expect(DbRow::str($resource, 'status'))->toBe('deleted');
    expect(DbRow::raw($resource, 'deleted_at'))->not->toBeNull();
    expect(DbRow::bool($resource, 'capacity_released'))->toBeTrue();
    $outbox = $connection->table('tenant_pg_lifecycle_outbox')->where('operation_id', $fixture->operationId)->first();
    expect($outbox)->not->toBeNull();
    expect(DbRow::str($outbox, 'effect'))->toBe('dropped');

    expect($fixture->journal->reconcile($fixture->operation, $fixture->admission)->receiptVersion)->toBe($receipt->receiptVersion)
        ->and(VerifiedDropCatalog::databaseCount($connection))->toBe(0)
        ->and($connection->table('tenant_pg_lifecycle_outbox')->where('operation_id', $fixture->operationId)->count())->toBe(1);
})->with([
    'succeeded' => [false],
    'cancelled' => [true],
]);

it('does not release cluster capacity when the published effect is not a drop', function (): void {
    $connection = DB::connection('pgsql');
    $fixture = VerifiedDropCatalog::seed($connection, 'archived');

    $receipt = $fixture->journal->reconcile($fixture->operation, $fixture->admission);

    expect($receipt->status)->toBe(OperationStatus::Succeeded)
        ->and($receipt->observedEffect)->toBe(ObservedEffect::Archived)
        ->and(VerifiedDropCatalog::databaseCount($connection))->toBe(1)
        ->and(VerifiedDropCatalog::placeableClusterId($connection))->toBeNull();
});

it('does not release cluster capacity when the drop has not been observed', function (): void {
    $connection = DB::connection('pgsql');
    $fixture = VerifiedDropCatalog::seed($connection, 'unobserved');

    $receipt = $fixture->journal->reconcile($fixture->operation, $fixture->admission);

    expect($receipt->status)->toBe(OperationStatus::Unknown)
        ->and($receipt->observedEffect)->toBe(ObservedEffect::Quarantined)
        ->and(VerifiedDropCatalog::databaseCount($connection))->toBe(1);
    $resource = $connection->table('tenant_pg_resources')->where('id', VerifiedDropCatalog::ResourceId)->first();
    expect($resource)->not->toBeNull();
    expect(DbRow::str($resource, 'status'))->toBe('quarantined');
});

it('settles a quarantined resource once the original physical outcome is verified', function (string $scenario, string $finalStatus): void {
    $connection = DB::connection('pgsql');
    $fixture = VerifiedDropCatalog::seed($connection, $scenario);
    $resource = $connection->table('tenant_pg_resources')->where('id', VerifiedDropCatalog::ResourceId);
    $resource->update(['status' => 'quarantined']);
    $connection->table('tenant_pg_lifecycle_operations')->where('id', $fixture->operationId)
        ->update(['status' => 'unknown', 'observed_effect' => 'quarantined']);

    $receipt = $fixture->journal->reconcile($fixture->operation, $fixture->admission);

    expect($receipt->status)->toBe(OperationStatus::Succeeded)
        ->and($resource->value('status'))->toBe($finalStatus)
        ->and(VerifiedDropCatalog::databaseCount($connection))->toBe($scenario === 'dropped' ? 0 : 1);
})->with([['archived', 'exported'], ['dropped', 'deleted']]);

it('rolls the publication back when cluster database_count is already zero', function (): void {
    $connection = DB::connection('pgsql');
    $fixture = VerifiedDropCatalog::seed($connection, 'dropped', 0);

    try {
        $fixture->journal->reconcile($fixture->operation, $fixture->admission);
        throw new RuntimeException('Publication should have rolled back.');
    } catch (ClaimUnavailable $exception) {
        expect($exception::class)->toBe(ClaimUnavailable::class);
    }

    expect(VerifiedDropCatalog::databaseCount($connection))->toBe(0);
    $operation = $connection->table('tenant_pg_lifecycle_operations')->where('id', $fixture->operationId)->first();
    expect($operation)->not->toBeNull();
    expect(DbRow::str($operation, 'status'))->toBe('running');
    expect($connection->table('tenant_pg_lifecycle_outbox')->where('operation_id', $fixture->operationId)->exists())->toBeFalse();
    $resource = $connection->table('tenant_pg_resources')->where('id', VerifiedDropCatalog::ResourceId)->first();
    expect($resource)->not->toBeNull();
    expect(DbRow::str($resource, 'status'))->toBe('deleting');
    expect(DbRow::raw($resource, 'deleted_at'))->toBeNull();
});

it('rolls the publication back when the cluster row is missing', function (): void {
    $connection = DB::connection('pgsql');
    $fixture = VerifiedDropCatalog::seed($connection, 'dropped', withCluster: false);

    try {
        $fixture->journal->reconcile($fixture->operation, $fixture->admission);
        throw new RuntimeException('Publication should have rolled back.');
    } catch (ClaimUnavailable $exception) {
        expect($exception::class)->toBe(ClaimUnavailable::class);
    }

    expect(VerifiedDropCatalog::databaseCount($connection))->toBeNull();
    $operation = $connection->table('tenant_pg_lifecycle_operations')->where('id', $fixture->operationId)->first();
    expect($operation)->not->toBeNull();
    expect(DbRow::str($operation, 'status'))->toBe('running');
    expect($connection->table('tenant_pg_lifecycle_outbox')->where('operation_id', $fixture->operationId)->exists())->toBeFalse();
    $resource = $connection->table('tenant_pg_resources')->where('id', VerifiedDropCatalog::ResourceId)->first();
    expect($resource)->not->toBeNull();
    expect(DbRow::str($resource, 'status'))->toBe('deleting');
    expect(DbRow::raw($resource, 'deleted_at'))->toBeNull();
});

it('rolls back publication when the resource update does not match one row', function (): void {
    $connection = DB::connection('pgsql');
    $fixture = VerifiedDropCatalog::seed($connection, 'dropped');
    $connection->unprepared(<<<'SQL'
        CREATE FUNCTION block_resource_capacity_update() RETURNS trigger
        LANGUAGE plpgsql AS $$
        BEGIN
            RETURN NULL;
        END;
        $$
        SQL);
    $connection->unprepared(<<<'SQL'
        CREATE TRIGGER block_resource_capacity_update
        BEFORE UPDATE ON tenant_pg_resources
        FOR EACH ROW
        EXECUTE FUNCTION block_resource_capacity_update()
        SQL);

    expect(fn (): OperationReceipt => $fixture->journal->reconcile($fixture->operation, $fixture->admission))
        ->toThrow(ClaimUnavailable::class)
        ->and(VerifiedDropCatalog::databaseCount($connection))->toBe(1)
        ->and(VerifiedDropCatalog::placeableClusterId($connection))->toBeNull()
        ->and($connection->table('tenant_pg_lifecycle_operations')->where('id', $fixture->operationId)->value('status'))->toBe('running')
        ->and($connection->table('tenant_pg_lifecycle_outbox')->where('operation_id', $fixture->operationId)->exists())->toBeFalse();
    $resource = $connection->table('tenant_pg_resources')->where('id', VerifiedDropCatalog::ResourceId)->first();
    expect($resource)->not->toBeNull();
    expect(DbRow::str($resource, 'status'))->toBe('deleting');
    expect(DbRow::raw($resource, 'deleted_at'))->toBeNull();
});
