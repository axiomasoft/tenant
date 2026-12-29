<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Packman\Testkit\Support\Database\SuiteDatabaseConnection;
use Packman\Testkit\Support\Database\TestDatabaseGuard;
use Tenant\Postgres\Enums\OperationStatus;
use Tenant\Postgres\Exceptions\ResourceQuarantined;
use Tenant\Postgres\Internal\Database\ResourceStatus;
use Tenant\Postgres\Internal\Recovery\RecoveryTarget;
use Tenant\Postgres\Tests\Feature\TenantPostgresTestCase;
use Tenant\Postgres\Tests\Support\VerifiedDropCatalog;

uses(TenantPostgresTestCase::class)->group('pg');

beforeEach(function (): void {
    TestDatabaseGuard::assertDestructiveSafe(SuiteDatabaseConnection::pgsqlIdentity());
    DB::connection('pgsql')->statement('DROP SCHEMA IF EXISTS public CASCADE');
    DB::connection('pgsql')->statement('CREATE SCHEMA public');
    DB::purge('pgsql');
    $this->migrateSchemaSets(['axiomasoft/tenant-postgres:tenant-postgres'], 'pgsql');
    VerifiedDropCatalog::seed(DB::connection('pgsql'), 'archived');
});

/** Places a row in $from without a real transition (the trigger is disabled only for this fixture), then tries $to. */
function transitionAllowed(Connection $connection, string $table, string $trigger, string $key, string $id, string $from, string $to): bool
{
    $connection->statement("ALTER TABLE {$table} DISABLE TRIGGER {$trigger}");
    $connection->table($table)->where($key, $id)->update(['status' => $from]);
    $connection->statement("ALTER TABLE {$table} ENABLE TRIGGER {$trigger}");

    $connection->beginTransaction();
    try {
        $connection->table($table)->where($key, $id)->update(['status' => $to]);

        return true;
    } catch (QueryException $e) {
        expect($e->getCode())->toBe('23514')->and($e->getMessage())->toContain('Illegal status transition');

        return false;
    } finally {
        $connection->rollBack();
    }
}

it('lets a resource follow exactly the ResourceStatus transition table', function (): void {
    $connection = DB::connection('pgsql');
    foreach (ResourceStatus::cases() as $from) {
        foreach (ResourceStatus::cases() as $to) {
            expect(transitionAllowed($connection, 'tenant_pg_resources', 'tenant_pg_resources_status_transition', 'id', VerifiedDropCatalog::ResourceId, $from->value, $to->value))
                ->toBe($from->canMoveTo($to), "{$from->value} -> {$to->value}");
        }
    }
});

it('lets an operation follow exactly the OperationStatus transition table', function (): void {
    $connection = DB::connection('pgsql');
    foreach (OperationStatus::cases() as $from) {
        foreach (OperationStatus::cases() as $to) {
            expect(transitionAllowed($connection, 'tenant_pg_lifecycle_operations', 'tenant_pg_lifecycle_operations_status_transition', 'id', VerifiedDropCatalog::ExportOperationId, $from->value, $to->value))
                ->toBe($from->canMoveTo($to), "{$from->value} -> {$to->value}");
        }
    }
});

it('guards every operation table and the resource table with a transition trigger', function (): void {
    $triggers = array_map(
        static fn (object $row): string => (string) $row->tgname,
        DB::connection('pgsql')->select("SELECT tgname FROM pg_trigger WHERE NOT tgisinternal AND tgname LIKE '%\\_status\\_transition' ORDER BY tgname"),
    );

    expect($triggers)->toBe([
        'tenant_pg_lifecycle_operations_status_transition',
        'tenant_pg_operations_status_transition',
        'tenant_pg_provision_attempts_status_transition',
        'tenant_pg_resources_status_transition',
    ]);
});

/** Attempts recovery using the snapshot read before an optional concurrent change. */
function claimRecoveryFrom(string $status, array $changed = []): object
{
    $connection = DB::connection('pgsql');
    $connection->statement('ALTER TABLE tenant_pg_resources DISABLE TRIGGER tenant_pg_resources_status_transition');
    $connection->table('tenant_pg_resources')->where('id', VerifiedDropCatalog::ResourceId)->update(['status' => $status]);
    $connection->statement('ALTER TABLE tenant_pg_resources ENABLE TRIGGER tenant_pg_resources_status_transition');

    $resource = $connection->table('tenant_pg_resources')->where('id', VerifiedDropCatalog::ResourceId);
    $row = $resource->firstOrFail();
    if ($changed !== []) {
        $resource->update($changed);
    }
    new RecoveryTarget($connection)->claim($row, 'inc:recovered', 'route:2', 'gen-2');

    return $connection->table('tenant_pg_resources')->where('id', VerifiedDropCatalog::ResourceId)->first();
}

it('claims a recovery target only from quarantined, deleted or recovering resources', function (string $status): void {
    $row = claimRecoveryFrom($status);

    expect($row->status)->toBe('recovering')
        ->and($row->incarnation)->toBe('inc:recovered')
        ->and($row->route_revision)->toBe('route:2');
})->with(['quarantined', 'deleted', 'recovering']);

it('refuses to claim a recovery target that is in service or in flight', function (string $status): void {
    expect(fn (): object => claimRecoveryFrom($status))->toThrow(ResourceQuarantined::class);
})->with(['ready', 'provisioning', 'pending', 'exporting', 'exported', 'deleting']);

it('refuses a stale physical route when claiming recovery', function (string $column, string $value): void {
    expect(fn (): object => claimRecoveryFrom('quarantined', [$column => $value]))->toThrow(ResourceQuarantined::class);
    expect(DB::connection('pgsql')->table('tenant_pg_resources')->where('id', VerifiedDropCatalog::ResourceId)->value('incarnation'))
        ->toBe(VerifiedDropCatalog::Incarnation);
})->with([
    ['cluster_id', '12345678-1234-4321-8123-123456789012'],
    ['database_name', 'different_database'],
    ['route_revision', 'different-revision'],
    ['recovery_generation', 'different-generation'],
]);

it('restamps eligible catalog rows that have no previous route revision or generation', function (): void {
    DB::connection('pgsql')->table('tenant_pg_resources')->where('id', VerifiedDropCatalog::ResourceId)
        ->update(['route_revision' => null, 'recovery_generation' => null]);
    $row = claimRecoveryFrom('quarantined');

    expect($row->route_revision)->toBe('route:2')
        ->and($row->recovery_generation)->toBe('gen-2');
});
