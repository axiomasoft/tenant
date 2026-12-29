<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Packman\Testkit\Support\Database\SuiteDatabaseConnection;
use Packman\Testkit\Support\Database\TestDatabaseGuard;
use Tenant\Postgres\PostgresSchema;
use Tenant\Postgres\Tests\Feature\TenantPostgresTestCase;
use Tenant\Postgres\Tests\Support\VerifiedDropCatalog;

uses(TenantPostgresTestCase::class)->group('pg');

it('upgrades a populated catalog without recreating tables', function (): void {
    TestDatabaseGuard::assertDestructiveSafe(SuiteDatabaseConnection::pgsqlIdentity());
    $db = DB::connection('pgsql');
    $db->statement('DROP SCHEMA IF EXISTS public CASCADE');
    $db->statement('CREATE SCHEMA public');
    $migrator = $this->app->make(Migrator::class);
    $migrator->usingConnection('pgsql', function () use ($migrator): void {
        $migrator->getRepository()->createRepository();
        $files = glob(PostgresSchema::migrationPath().'/2026_10_29_00000[1-7]_*.php');
        expect($files)->toBeArray()->toHaveCount(7);
        $migrator->run($files ?: []);
    });

    VerifiedDropCatalog::seed($db, 'archived');
    $resources = $db->table('tenant_pg_resources')->where('id', VerifiedDropCatalog::ResourceId);
    $receipt = $db->table('tenant_pg_lifecycle_operations')->where('id', VerifiedDropCatalog::ExportOperationId);
    $resources->update(['status' => 'active']);
    $before = (clone $receipt)->first();
    $receipt->update(['observed_effect' => 'unrecognized']);
    expect(fn () => $this->migrateSchemaSets(['axiomasoft/tenant-postgres:tenant-postgres'], 'pgsql'))
        ->toThrow(QueryException::class, 'observed_effect_check');
    expect((clone $resources)->value('status'))->toBe('active');

    $receipt->update(['observed_effect' => 'none']);
    $this->migrateSchemaSets(['axiomasoft/tenant-postgres:tenant-postgres'], 'pgsql');
    expect((clone $receipt)->first())->toEqual($before)
        ->and((clone $resources)->value('status'))->toBe('ready');
    expect(fn (): int => $resources->update(['status' => 'deleted']))->toThrow(QueryException::class, 'Illegal status transition');
});
