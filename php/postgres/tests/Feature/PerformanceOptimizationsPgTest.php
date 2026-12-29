<?php

declare(strict_types=1);

use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;
use Packman\Testkit\Support\Database\SuiteDatabaseConnection;
use Packman\Testkit\Support\Database\TestDatabaseGuard;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Postgres\Data\Binding\SignedRouteDescriptor;
use Tenant\Postgres\Internal\Database\DbRow;
use Tenant\Postgres\Internal\Database\SchemaCatalogueSerializer;
use Tenant\Postgres\Internal\Database\TemplateIntegrityLock;
use Tenant\Postgres\PhysicalAccessFactory;
use Tenant\Postgres\PostgresFactory;
use Tenant\Postgres\SchemaSearchPath;
use Tenant\Postgres\Tests\Feature\TenantPostgresTestCase;

uses(TenantPostgresTestCase::class)->group('pg');

beforeEach(function (): void {
    TestDatabaseGuard::assertDestructiveSafe(SuiteDatabaseConnection::pgsqlIdentity());
    DB::connection('pgsql')->statement('DROP SCHEMA IF EXISTS public CASCADE');
    DB::connection('pgsql')->statement('CREATE SCHEMA public');
    DB::purge('pgsql');
    $this->migrateSchemaSets(['axiomasoft/tenant-postgres:tenant-postgres'], 'pgsql');
});

it('verifies live PostgreSQL 18 runtime bindings in exactly 1 SQL query and hashes multi-table schemas in 5 queries', function (): void {
    $catalog = DB::connection('pgsql');
    $config = DbRow::configMap($catalog);
    $host = (string) ($config['host'] ?? '127.0.0.1');
    $port = (int) ($config['port'] ?? 5432);
    $adminUser = (string) ($config['username'] ?? 'postgres');
    $adminPassword = (string) ($config['password'] ?? '');
    $adminDb = $catalog->getDatabaseName();
    $runtimePassword = 'binding-perf-password';

    $suffix = bin2hex(random_bytes(4));
    $dbName = 'acc_perf_'.$suffix;
    $roleName = 'rt_perf_'.$suffix;

    $openPdo = static fn (string $db, string $user, string $pass): PDO => new PDO(
        sprintf('pgsql:host=%s;port=%d;dbname=%s', $host, $port, $db),
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_PERSISTENT => false,
        ],
    );

    $catalog->statement('CREATE DATABASE "'.$dbName.'"');
    try {
        $catalog->statement('CREATE ROLE "'.$roleName.'" LOGIN PASSWORD \''.$runtimePassword.'\'');
        $catalog->statement('REVOKE ALL ON DATABASE "'.$dbName.'" FROM PUBLIC');
        $catalog->statement('GRANT CONNECT ON DATABASE "'.$dbName.'" TO "'.$roleName.'"');

        $admin = $openPdo($dbName, $adminUser, $adminPassword);
        $admin->exec('CREATE TABLE public.tenant_binding (singleton boolean PRIMARY KEY CHECK(singleton), protocol text NOT NULL, owner_id text NOT NULL, resource_ref text NOT NULL, incarnation text NOT NULL, recovery_generation text NOT NULL)');
        $admin->exec("INSERT INTO public.tenant_binding (singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation) VALUES (true, 'tenant.binding/1', 'tenant-postgres', 'pg:perf-1', 'inc-1', 'gen-1')");
        $admin->exec('REVOKE ALL ON public.tenant_binding FROM PUBLIC');
        $admin->exec('REVOKE CREATE ON SCHEMA public FROM PUBLIC');
        $admin->exec('GRANT USAGE ON SCHEMA public TO "'.$roleName.'"');
        $admin->exec('GRANT SELECT ON public.tenant_binding TO "'.$roleName.'"');

        // Create 4 extra user tables with columns, constraints, and indexes to verify 5-query bulk catalogue.
        for ($i = 1; $i <= 4; $i++) {
            $admin->exec("CREATE TABLE public.perf_items_{$i} (id bigserial PRIMARY KEY, code text NOT NULL UNIQUE, amount integer DEFAULT 0 CHECK (amount >= 0))");
            $admin->exec("CREATE INDEX perf_items_{$i}_amount_idx ON public.perf_items_{$i} (amount)");
        }
        $admin = null;

        // 1. Live PostgreSQL 18 single-query RuntimePostgresBindingVerifier::verifyConnection().
        $pair = sodium_crypto_sign_keypair();
        $b64 = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        $signed = SignedRouteDescriptor::sign(
            resourceRef: 'pg:perf-1',
            incarnation: 'inc-1',
            routeRevision: 'rev-1',
            recoveryGeneration: 'gen-1',
            clusterId: 'cluster-1',
            host: $host,
            port: $port,
            database: $dbName,
            keyId: 'k1',
            secretKeyBase64Url: $b64(sodium_crypto_sign_secretkey($pair)),
        );
        $route = [
            'driver' => 'pgsql',
            'host' => $host,
            'port' => $port,
            'database' => $dbName,
            'username' => $roleName,
            'password' => $runtimePassword,
        ];
        $access = (new PhysicalAccessFactory)->fromRoute($route, ['signed_route' => $signed->toArray()]);
        $verifier = PostgresFactory::runtimeVerifier(
            trustedKeys: ['k1' => $b64(sodium_crypto_sign_publickey($pair))],
            expectedRecoveryGeneration: 'gen-1',
        );

        $dsn = sprintf('pgsql:host=%s;port=%d;dbname=%s', $host, $port, $dbName);
        $countingPdo = new class($dsn, $roleName, $runtimePassword) extends PDO
        {
            public int $queryCount = 0;

            public function __construct(string $dsn, string $user, string $password)
            {
                parent::__construct($dsn, $user, $password, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_PERSISTENT => false,
                ]);
            }

            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
            {
                $this->queryCount++;

                return parent::query($query, $fetchMode, ...$fetchModeArgs);
            }
        };

        SchemaSearchPath::default()->apply($countingPdo);
        $countingPdo->queryCount = 0;

        $verified = $verifier->verifyConnection(
            new BindingVerificationInput(new BindingExpectation('pg:perf-1', 'inc-1', 'rev-1'), $access),
            $countingPdo,
        );
        expect($verified->ownerId)->toBe('tenant-postgres')
            ->and($verified->recoveryGeneration)->toBe('gen-1')
            ->and($countingPdo->queryCount)->toBe(1);
        $countingPdo = null;

        // 2. Live PostgreSQL 18 5-query bulk SchemaCatalogueSerializer::catalogue() over 5 tables.
        $adminPdo = $openPdo($dbName, $adminUser, $adminPassword);
        $selectCount = 0;
        $pgConn = new class($adminPdo, $dbName, $selectCount) extends PostgresConnection
        {
            public function __construct(PDO $pdo, string $database, private int &$selectCount)
            {
                parent::__construct($pdo, $database);
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                $this->selectCount++;

                return parent::select($query, $bindings, $useReadPdo, $fetchUsing);
            }
        };

        $serializer = new SchemaCatalogueSerializer;
        $catalogue = $serializer->catalogue($pgConn);
        expect($selectCount)->toBe(5)
            ->and($catalogue['format_version'])->toBe(1)
            ->and($catalogue['schemas'])->toHaveCount(1)
            ->and($catalogue['schemas'][0]['tables'])->toHaveCount(5);

        $hash1 = $serializer->hash($pgConn);
        $hash2 = $serializer->hash($pgConn);
        expect($hash1)->toBe($hash2)
            ->and($hash1)->toMatch('/^[a-f0-9]{64}$/');
        $adminPdo = null;

        // 3. Shared TemplateIntegrityLock allows concurrent shared acquisition on two PG sessions.
        $templateId = '22222222-2222-4222-8222-222222222222';
        $pdo2 = $openPdo($adminDb, $adminUser, $adminPassword);
        $conn2 = new PostgresConnection($pdo2, $adminDb);

        $catalog->transaction(static function () use ($catalog, $conn2, $templateId): void {
            (new TemplateIntegrityLock)->shared($catalog, $templateId);
            $conn2->transaction(static function () use ($conn2, $templateId): void {
                // Second concurrent shared lock must acquire immediately without blocking.
                (new TemplateIntegrityLock)->shared($conn2, $templateId);
                $count = $conn2->selectOne("SELECT count(*) AS cnt FROM pg_locks WHERE locktype = 'advisory' AND mode = 'ShareLock' AND granted");
                expect((int) ($count->cnt ?? 0))->toBeGreaterThanOrEqual(2);
            });
        });
        $pdo2 = null;
    } finally {
        $catalog->statement('DROP DATABASE IF EXISTS "'.$dbName.'" WITH (FORCE)');
        $catalog->statement('DROP ROLE IF EXISTS "'.$roleName.'"');
    }
});
