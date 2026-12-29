<?php

declare(strict_types=1);

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Packman\Testkit\Support\Database\SuiteDatabaseConnection;
use Packman\Testkit\Support\Database\TestDatabaseGuard;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Postgres\Data\Binding\PhysicalAccess;
use Tenant\Postgres\Data\Binding\SignedRouteDescriptor;
use Tenant\Postgres\Internal\Binding\PostgresBindingVerifier;
use Tenant\Postgres\Internal\Database\DbRow;
use Tenant\Postgres\PostgresFactory;
use Tenant\Postgres\Tests\Feature\TenantPostgresTestCase;
use Tenant\Postgres\Tests\Support\BindingIsolationRig;

uses(TenantPostgresTestCase::class)->group('pg');

beforeEach(function (): void {
    TestDatabaseGuard::assertDestructiveSafe(SuiteDatabaseConnection::pgsqlIdentity());
    DB::connection('pgsql')->statement('DROP SCHEMA IF EXISTS public CASCADE');
    DB::connection('pgsql')->statement('CREATE SCHEMA public');
    DB::purge('pgsql');
    $this->migrateSchemaSets(['axiomasoft/tenant-postgres:tenant-postgres'], 'pgsql');
});

it('opens ordinary bindings only after technical readiness while allowing owner verification during provisioning', function (): void {
    $rig = new BindingIsolationRig(DB::connection('pgsql'));
    try {
        $rig->status('ready');
        expect($rig->verifier->verify($rig->input)->recoveryGeneration)->toBe('generation:1');
        foreach (['pending', 'provisioning', 'exporting', 'exported', 'deleting', 'quarantined', 'recovering', 'deleted'] as $status) {
            $rig->status($status);
            expect(fn (): VerifiedBinding => $rig->verifier->verify($rig->input))->toThrow(BindingMismatch::class);
        }
        foreach (['active', 'unknown', ''] as $status) {
            expect(fn () => $rig->status($status))->toThrow(QueryException::class);
        }
        $rig->status('provisioning');
        expect($rig->maintenance->verify($rig->input)->recoveryGeneration)->toBe('generation:1');
    } finally {
        $rig->close();
    }
});

it('refuses marker mutation through column privileges even without table privileges', function (): void {
    $rig = new BindingIsolationRig(DB::connection('pgsql'));
    try {
        foreach (['INSERT', 'UPDATE', 'REFERENCES'] as $privilege) {
            $rig->connection->statement('GRANT '.$privilege.' (resource_ref) ON tenant_binding TO "'.$rig->role.'"');
            $table = $rig->connection->selectOne("SELECT has_table_privilege(?, 'tenant_binding', ?) AS permitted", [$rig->role, $privilege]);
            expect($table->permitted)->toBeFalse();
            expect(fn (): VerifiedBinding => $rig->verifier->verify($rig->input))->toThrow(BindingMismatch::class);
            expect(fn (): VerifiedBinding => $rig->maintenance->verify($rig->input))->toThrow(BindingMismatch::class);
            $rig->connection->statement('REVOKE '.$privilege.' (resource_ref) ON tenant_binding FROM "'.$rig->role.'"');
        }
        expect($rig->verifier->verify($rig->input)->recoveryGeneration)->toBe('generation:1');
    } finally {
        $rig->close();
    }
});

it('refuses marker owners even after ordinary write privileges have been revoked', function (): void {
    $rig = new BindingIsolationRig(DB::connection('pgsql'));
    try {
        $rig->connection->statement('ALTER TABLE tenant_binding OWNER TO "'.$rig->role.'"');
        $rig->connection->statement('REVOKE ALL ON tenant_binding FROM "'.$rig->role.'"');
        $rig->connection->statement('GRANT SELECT ON tenant_binding TO "'.$rig->role.'"');
        $table = $rig->connection->selectOne("SELECT has_table_privilege(?, 'tenant_binding', 'INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER') AS permitted", [$rig->role]);
        expect($table->permitted)->toBeFalse();
        expect(fn (): VerifiedBinding => $rig->verifier->verify($rig->input))->toThrow(BindingMismatch::class);
    } finally {
        $rig->close();
    }
});

it('refuses connector aliases that connect to a different database or port than the declared route', function (): void {
    $rig = new BindingIsolationRig(DB::connection('pgsql'));
    try {
        $base = [...DbRow::configMap($rig->connection), 'username' => $rig->role, 'password' => 'binding-test-password'];
        foreach ([
            ['database' => 'tenant_binding_not_the_declared_target_test', 'connect_via_database' => $rig->connection->getDatabaseName()],
            ['port' => 1, 'connect_via_port' => $base['port']],
        ] as $overrides) {
            $route = [...$base, ...$overrides];
            $rig->connection->table('tenant_pg_resources')->update(['database_name' => $route['database']]);
            $input = new BindingVerificationInput($rig->input->expected, new PhysicalAccess($route));
            $verifier = new PostgresBindingVerifier($rig->connection, static fn (object $row): array => $route);
            expect(fn (): VerifiedBinding => $verifier->verify($input))->toThrow(BindingMismatch::class);
        }
    } finally {
        $rig->close();
    }
});

it('refuses schema owners even when their current create privilege is revoked', function (): void {
    $rig = new BindingIsolationRig(DB::connection('pgsql'));
    try {
        $rig->connection->statement('ALTER SCHEMA public OWNER TO "'.$rig->role.'"');
        $rig->connection->statement('REVOKE CREATE ON SCHEMA public FROM "'.$rig->role.'"');
        $schema = $rig->connection->selectOne("SELECT has_schema_privilege(?, 'public', 'CREATE') AS permitted", [$rig->role]);
        expect($schema->permitted)->toBeFalse();
        expect(fn (): VerifiedBinding => $rig->verifier->verify($rig->input))->toThrow(BindingMismatch::class);
    } finally {
        $rig->connection->statement('ALTER SCHEMA public OWNER TO CURRENT_USER');
        $rig->close();
    }
});

it('refuses a privileged login hidden behind a restricted current role', function (): void {
    $rig = new BindingIsolationRig(DB::connection('pgsql'));
    try {
        $route = [...DbRow::configMap($rig->connection), 'server_options' => ['role' => $rig->role]];
        $input = new BindingVerificationInput($rig->input->expected, new PhysicalAccess($route));
        $verifier = new PostgresBindingVerifier($rig->connection, static fn (object $row): array => $route);
        expect(fn (): VerifiedBinding => $verifier->verify($input))->toThrow(BindingMismatch::class);
    } finally {
        $rig->close();
    }
});

it('refuses write privileges reachable through noninherited role membership', function (string $privilege): void {
    $rig = new BindingIsolationRig(DB::connection('pgsql'));
    $writer = 'tenant_writer_'.bin2hex(random_bytes(8)).'_test';
    $rig->connection->statement('CREATE ROLE "'.$writer.'"');
    try {
        $rig->connection->statement('ALTER ROLE "'.$rig->role.'" NOINHERIT');
        $rig->connection->statement('GRANT "'.$writer.'" TO "'.$rig->role.'"');
        $grant = match ($privilege) {
            'schema' => 'CREATE ON SCHEMA public',
            'database' => 'CREATE ON DATABASE "'.str_replace('"', '""', $rig->connection->getDatabaseName()).'"',
            default => $privilege.' ON tenant_binding',
        };
        $rig->connection->statement('GRANT '.$grant.' TO "'.$writer.'"');
        $table = $rig->connection->selectOne("SELECT has_table_privilege(?, 'tenant_binding', 'UPDATE') AS table_write, has_any_column_privilege(?, 'tenant_binding', 'UPDATE') AS column_write", [$rig->role, $rig->role]);
        expect($table->table_write)->toBeFalse()->and($table->column_write)->toBeFalse();
        $objects = $rig->connection->selectOne("SELECT has_schema_privilege(?, 'public', 'CREATE') AS schema_create, has_database_privilege(?, current_database(), 'CREATE') AS database_create", [$rig->role, $rig->role]);
        expect($objects->schema_create)->toBeFalse()->and($objects->database_create)->toBeFalse();
        expect(fn (): VerifiedBinding => $rig->verifier->verify($rig->input))->toThrow(BindingMismatch::class);
    } finally {
        $rig->connection->statement('DROP OWNED BY "'.$writer.'"');
        $rig->connection->statement('DROP ROLE "'.$writer.'"');
        $rig->close();
    }
})->with(['UPDATE', 'UPDATE (resource_ref)', 'schema', 'database']);

it('refuses runtime roles with BYPASSRLS, SUPERUSER, or direct UPDATE privilege on public.tenant_binding', function (string $grant): void {
    $rig = new BindingIsolationRig(DB::connection('pgsql'));
    try {
        expect($rig->verifier->verify($rig->input))->toBeInstanceOf(VerifiedBinding::class);
        $rig->connection->statement(match ($grant) {
            'BYPASSRLS' => 'ALTER ROLE "'.$rig->role.'" BYPASSRLS',
            'SUPERUSER' => 'ALTER ROLE "'.$rig->role.'" SUPERUSER',
            'UPDATE' => 'GRANT UPDATE ON public.tenant_binding TO "'.$rig->role.'"',
        });
        expect(fn (): VerifiedBinding => $rig->verifier->verify($rig->input))->toThrow(BindingMismatch::class);
    } finally {
        $rig->close();
    }
})->with(['BYPASSRLS', 'SUPERUSER', 'UPDATE']);

it('refuses runtime roles with BYPASSRLS, SUPERUSER, or UPDATE on public.tenant_binding in RuntimePostgresBindingVerifier', function (string $grant): void {
    $rig = new BindingIsolationRig(DB::connection('pgsql'));
    try {
        $pair = sodium_crypto_sign_keypair();
        $encode = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        $trustedKeys = ['rt-1' => $encode(sodium_crypto_sign_publickey($pair))];
        $secretKey = $encode(sodium_crypto_sign_secretkey($pair));

        $route = $rig->input->access->route;
        $signed = SignedRouteDescriptor::sign(
            resourceRef: $rig->input->expected->resourceRef,
            incarnation: $rig->input->expected->incarnation,
            routeRevision: $rig->input->expected->routeRevision,
            recoveryGeneration: 'generation:1',
            clusterId: 'cluster:1',
            host: (string) $route['host'],
            port: (int) ($route['port'] ?? 5432),
            database: (string) $route['database'],
            keyId: 'rt-1',
            secretKeyBase64Url: $secretKey,
        );
        $runtimeInput = new BindingVerificationInput(
            $rig->input->expected,
            new PhysicalAccess($route, $signed),
        );
        $runtimeVerifier = PostgresFactory::runtimeVerifier(
            trustedKeys: $trustedKeys,
            expectedRecoveryGeneration: 'generation:1',
        );

        expect($runtimeVerifier->verify($runtimeInput))->toBeInstanceOf(VerifiedBinding::class);

        $rig->connection->statement(match ($grant) {
            'BYPASSRLS' => 'ALTER ROLE "'.$rig->role.'" BYPASSRLS',
            'SUPERUSER' => 'ALTER ROLE "'.$rig->role.'" SUPERUSER',
            'UPDATE' => 'GRANT UPDATE ON public.tenant_binding TO "'.$rig->role.'"',
        });

        expect(fn (): VerifiedBinding => $runtimeVerifier->verify($runtimeInput))->toThrow(BindingMismatch::class);

        $admittedPdo = new PDO(
            sprintf('pgsql:host=%s;port=%d;dbname=%s', (string) $route['host'], (int) ($route['port'] ?? 5432), (string) $route['database']),
            (string) $route['username'],
            (string) $route['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_PERSISTENT => false],
        );
        try {
            $admittedPdo->exec('SET search_path TO "public", "pg_temp"');
            expect(fn (): VerifiedBinding => $runtimeVerifier->verifyConnection($runtimeInput, $admittedPdo))
                ->toThrow(BindingMismatch::class);
        } finally {
            $admittedPdo = null;
        }
    } finally {
        $rig->close();
    }
})->with(['BYPASSRLS', 'SUPERUSER', 'UPDATE']);

it('rejects default search_path before temp creation, missing pg_temp, wrong current_database(), dangerous predefined roles, and RLS on tenant_binding', function (): void {
    $rig = new BindingIsolationRig(DB::connection('pgsql'));
    try {
        $pair = sodium_crypto_sign_keypair();
        $trustedKeys = ['rt-1' => sodium_bin2base64(sodium_crypto_sign_publickey($pair), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING)];
        $secretKey = sodium_bin2base64(sodium_crypto_sign_secretkey($pair), SODIUM_BASE64_VARIANT_URLSAFE_NO_PADDING);

        $route = $rig->input->access->route;
        $signed = SignedRouteDescriptor::sign(
            resourceRef: $rig->input->expected->resourceRef,
            incarnation: $rig->input->expected->incarnation,
            routeRevision: $rig->input->expected->routeRevision,
            recoveryGeneration: 'generation:1',
            clusterId: 'cluster:1',
            host: (string) $route['host'],
            port: (int) ($route['port'] ?? 5432),
            database: (string) $route['database'],
            keyId: 'rt-1',
            secretKeyBase64Url: $secretKey,
        );
        $runtimeInput = new BindingVerificationInput($rig->input->expected, new PhysicalAccess($route, $signed));
        $runtimeVerifier = PostgresFactory::runtimeVerifier(trustedKeys: $trustedKeys, expectedRecoveryGeneration: 'generation:1');

        $admittedPdo = new PDO(
            sprintf('pgsql:host=%s;port=%d;dbname=%s', (string) $route['host'], (int) ($route['port'] ?? 5432), (string) $route['database']),
            (string) $route['username'],
            (string) $route['password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_PERSISTENT => false],
        );
        try {
            // Default '"$user", public' search_path BEFORE any temp table is created must fail closed!
            $admittedPdo->exec('RESET search_path');
            expect(fn (): VerifiedBinding => $runtimeVerifier->verifyConnection($runtimeInput, $admittedPdo))
                ->toThrow(BindingMismatch::class);

            // Explicit '"public"' without trailing pg_temp must also fail closed!
            $admittedPdo->exec('SET search_path TO "public"');
            expect(fn (): VerifiedBinding => $runtimeVerifier->verifyConnection($runtimeInput, $admittedPdo))
                ->toThrow(BindingMismatch::class);

            // Proper search_path passes!
            $admittedPdo->exec('SET search_path TO "public", "pg_temp"');
            expect($runtimeVerifier->verifyConnection($runtimeInput, $admittedPdo))->toBeInstanceOf(VerifiedBinding::class);

            // Wrong current_database() (signed route claims another database name) fails closed!
            $otherDbSigned = SignedRouteDescriptor::sign(
                resourceRef: $rig->input->expected->resourceRef,
                incarnation: $rig->input->expected->incarnation,
                routeRevision: $rig->input->expected->routeRevision,
                recoveryGeneration: 'generation:1',
                clusterId: 'cluster:1',
                host: (string) $route['host'],
                port: (int) ($route['port'] ?? 5432),
                database: 'other_tenant_db',
                keyId: 'rt-1',
                secretKeyBase64Url: $secretKey,
            );
            $otherDbInput = new BindingVerificationInput(
                $rig->input->expected,
                new PhysicalAccess([...$route, 'database' => 'other_tenant_db'], $otherDbSigned),
            );
            expect(fn (): VerifiedBinding => $runtimeVerifier->verifyConnection($otherDbInput, $admittedPdo))
                ->toThrow(BindingMismatch::class);

            // Predefined dangerous PG roles rejected (including via NOINHERIT membership).
            foreach (['pg_read_all_data', 'pg_write_all_data', 'pg_execute_server_program', 'pg_signal_backend'] as $dangerousRole) {
                $rig->connection->statement('GRANT "'.$dangerousRole.'" TO "'.$rig->role.'"');
                try {
                    expect(fn (): VerifiedBinding => $rig->verifier->verify($rig->input))->toThrow(BindingMismatch::class)
                        ->and(fn (): VerifiedBinding => $runtimeVerifier->verifyConnection($runtimeInput, $admittedPdo))->toThrow(BindingMismatch::class);
                } finally {
                    $rig->connection->statement('REVOKE "'.$dangerousRole.'" FROM "'.$rig->role.'"');
                }
            }

            // Enabling RLS on public.tenant_binding must fail pg_class metadata verification!
            $rig->connection->statement('ALTER TABLE public.tenant_binding ENABLE ROW LEVEL SECURITY');
            try {
                expect(fn (): VerifiedBinding => $rig->verifier->verify($rig->input))->toThrow(BindingMismatch::class)
                    ->and(fn (): VerifiedBinding => $runtimeVerifier->verifyConnection($runtimeInput, $admittedPdo))->toThrow(BindingMismatch::class);
            } finally {
                $rig->connection->statement('ALTER TABLE public.tenant_binding DISABLE ROW LEVEL SECURITY');
            }

            // Clean state passes again.
            expect($runtimeVerifier->verifyConnection($runtimeInput, $admittedPdo))->toBeInstanceOf(VerifiedBinding::class);
        } finally {
            $admittedPdo = null;
        }
    } finally {
        $rig->close();
    }
});
