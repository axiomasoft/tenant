<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Packman\Testkit\Support\Database\SuiteDatabaseConnection;
use Packman\Testkit\Support\Database\TestDatabaseGuard;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;
use Tenant\Exceptions\Context\ContextUnavailable;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Postgres\Admission;
use Tenant\Postgres\ArchiveManifest;
use Tenant\Postgres\Contracts\Lifecycle\ArchiveStore;
use Tenant\Postgres\Contracts\Lifecycle\RecoveryAnchor;
use Tenant\Postgres\Data\Binding\ClusterRoute;
use Tenant\Postgres\Data\Binding\ClusterRouteCatalog;
use Tenant\Postgres\Data\Binding\PhysicalAccess;
use Tenant\Postgres\Data\Provisioning\ClaimRequest;
use Tenant\Postgres\Data\Provisioning\ResourceSnapshot;
use Tenant\Postgres\Data\Provisioning\TemplateTrust;
use Tenant\Postgres\DeleteIntent;
use Tenant\Postgres\Enums\ObservedEffect;
use Tenant\Postgres\Enums\OperationStatus;
use Tenant\Postgres\Enums\RecoveryKind;
use Tenant\Postgres\Exceptions\Claim\ClaimConflict;
use Tenant\Postgres\Exceptions\Claim\ClaimUnavailable;
use Tenant\Postgres\Exceptions\IdempotencyConflict;
use Tenant\Postgres\Exceptions\ResourceQuarantined;
use Tenant\Postgres\ExportIntent;
use Tenant\Postgres\Internal\Binding\PostgresBindingVerifier;
use Tenant\Postgres\Internal\Claim\ProvisionJournal;
use Tenant\Postgres\Internal\Database\DbRow;
use Tenant\Postgres\Internal\Database\MarkerWriter;
use Tenant\Postgres\Internal\Database\PostgresRoute;
use Tenant\Postgres\Internal\Database\SchemaCatalogueSerializer;
use Tenant\Postgres\Internal\Database\TemplateClonePostgreSQLManager;
use Tenant\Postgres\Internal\Database\TemplateIntegrityLock;
use Tenant\Postgres\Internal\Database\TemplateIntegrityVerifier;
use Tenant\Postgres\Internal\Lifecycle\LifecycleJournal;
use Tenant\Postgres\Internal\Pool\PendingPool;
use Tenant\Postgres\OperationKey;
use Tenant\Postgres\OperationReceipt;
use Tenant\Postgres\OperationRef;
use Tenant\Postgres\PostgresFactory;
use Tenant\Postgres\ProvisionIntent;
use Tenant\Postgres\RecoveryIntent;
use Tenant\Postgres\Tests\Feature\TenantPostgresTestCase;

uses(TenantPostgresTestCase::class)->group('pg');

beforeEach(function (): void {
    TestDatabaseGuard::assertDestructiveSafe(SuiteDatabaseConnection::pgsqlIdentity());
    DB::connection('pgsql')->statement('DROP SCHEMA IF EXISTS public CASCADE');
    DB::connection('pgsql')->statement('CREATE SCHEMA public');
    DB::purge('pgsql');
    $this->migrateSchemaSets(['axiomasoft/tenant-postgres:tenant-postgres'], 'pgsql');
});

/**
 * @param  list<string>  $clusterIds
 * @return array{
 *     connection: Connection,
 *     clusterIds: list<string>,
 *     templateId: string,
 *     templateDatabase: string,
 *     manifestHash: string,
 *     trust: TemplateTrust,
 *     runtimeRole: string,
 *     runtimePassword: string,
 *     managementRole: string,
 *     templateMarker: array<string, string>,
 *     trackDatabase: Closure(string): void,
 *     cleanup: Closure(): void
 * }
 */
function setupProvisioningCluster(
    array $clusterIds = ['11111111-1111-4111-8111-111111111111'],
    int $capacity = 2,
    bool $lockTemplate = false,
): array {
    $connection = DB::connection('pgsql');
    $suffix = bin2hex(random_bytes(5));
    $templateDatabase = 'tenant_saga_tpl_'.$suffix.'_test';
    $runtimeRole = 'tenant_saga_rt_'.$suffix.'_test';
    $runtimePassword = 'saga-runtime-password';
    $templateId = (string) Str::uuid7();
    $identity = SuiteDatabaseConnection::pgsqlIdentity();
    $managementRole = $identity->username;
    $trackedDatabases = [$templateDatabase];
    $templateMarker = [
        'protocol' => 'tenant.binding/1',
        'owner_id' => 'template',
        'resource_ref' => 'template',
        'incarnation' => 'template',
        'recovery_generation' => 'template',
    ];

    $connection->statement('CREATE ROLE "'.$runtimeRole.'" LOGIN PASSWORD \''.$runtimePassword.'\'');
    $connection->statement('CREATE DATABASE "'.$templateDatabase.'"');

    $tplPdo = new PDO(
        sprintf('pgsql:host=%s;port=%d;dbname=%s', $identity->host, $identity->port, $templateDatabase),
        $identity->username,
        SuiteDatabaseConnection::pgsqlPassword(),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_PERSISTENT => false],
    );
    $tplPdo->exec('REVOKE CREATE ON SCHEMA public FROM PUBLIC');
    $tplPdo->exec('CREATE TABLE public.tenant_binding (singleton boolean PRIMARY KEY CHECK(singleton), protocol text NOT NULL, owner_id text NOT NULL, resource_ref text NOT NULL, incarnation text NOT NULL, recovery_generation text NOT NULL)');
    $tplPdo->exec(sprintf(
        "INSERT INTO public.tenant_binding (singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation) VALUES (true, '%s', '%s', '%s', '%s', '%s')",
        $templateMarker['protocol'],
        $templateMarker['owner_id'],
        $templateMarker['resource_ref'],
        $templateMarker['incarnation'],
        $templateMarker['recovery_generation'],
    ));
    $tplPdo->exec('CREATE TABLE public.widgets (id integer PRIMARY KEY, label text NOT NULL)');
    $tplPdo->exec('REVOKE ALL ON public.tenant_binding FROM PUBLIC');
    $tplPdo->exec('GRANT USAGE ON SCHEMA public TO "'.$runtimeRole.'"');
    $tplPdo->exec('GRANT SELECT ON public.tenant_binding TO "'.$runtimeRole.'"');
    $tplPdo->exec('GRANT SELECT, INSERT ON public.widgets TO "'.$runtimeRole.'"');
    $tplPdo = null;

    if ($lockTemplate) {
        PostgresFactory::lockTemplate($connection, $templateDatabase, $managementRole);
    }

    $factory = new ConnectionFactory(new Container);
    $serializer = new SchemaCatalogueSerializer;
    $tplConfig = PostgresRoute::enforceNonPersistent(DbRow::configMap($connection));
    $tplConfig['database'] = $templateDatabase;
    $tplConn = $factory->make($tplConfig, 'tenant-pg-setup-tpl');
    try {
        $schemaHash = $serializer->hash($tplConn);
    } finally {
        $tplConn->disconnect();
    }

    $pair = sodium_crypto_sign_keypair();
    $encode = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    $publicKey = $encode(sodium_crypto_sign_publickey($pair));
    $secretKey = sodium_crypto_sign_secretkey($pair);

    $payload = [
        'template_id' => $templateId,
        'template_version' => 1,
        'canonical_schema_sha256' => $schemaHash,
    ];
    $encodedPayload = $serializer->encode($payload);
    $signature = $encode(sodium_crypto_sign_detached("tenant-template-manifest/v1\0".$encodedPayload, $secretKey));
    $manifestHash = hash('sha256', $encodedPayload);

    $trust = new TemplateTrust(
        templateIntegrityManifests: [
            $templateId => [
                'payload' => $payload,
                'signature' => $signature,
                'trusted_key_id' => 'tpl-key-1',
            ],
        ],
        templateIntegrityTrustedKeys: [
            'tpl-key-1' => $publicKey,
        ],
    );

    $connection->table('tenant_pg_control')->insert([
        'id' => 1,
        'recovery_generation' => 'gen-1',
    ]);
    $connection->table('tenant_pg_templates')->insert([
        'id' => $templateId,
        'version' => 1,
        'status' => 'ready',
        'db_name' => $templateDatabase,
        'schema_hash' => $schemaHash,
    ]);
    foreach ($clusterIds as $clusterId) {
        $connection->table('tenant_pg_clusters')->insert([
            'id' => $clusterId,
            'status' => 'active',
            'template_version' => 1,
            'database_count' => 0,
            'capacity' => $capacity,
        ]);
    }

    return [
        'connection' => $connection,
        'clusterIds' => $clusterIds,
        'templateId' => $templateId,
        'templateDatabase' => $templateDatabase,
        'manifestHash' => $manifestHash,
        'trust' => $trust,
        'runtimeRole' => $runtimeRole,
        'runtimePassword' => $runtimePassword,
        'managementRole' => $managementRole,
        'templateMarker' => $templateMarker,
        'trackDatabase' => static function (string $db) use (&$trackedDatabases): void {
            $trackedDatabases[] = $db;
        },
        'cleanup' => static function () use ($connection, $suffix, &$trackedDatabases, $runtimeRole): void {
            $rows = $connection->table('tenant_pg_resources')->pluck('database_name')->all();
            foreach ($rows as $rowDb) {
                if (is_string($rowDb) && $rowDb !== '') {
                    $trackedDatabases[] = $rowDb;
                }
            }
            $prefixPattern = 'tenant_saga_%_'.$suffix.'_test';
            $matching = $connection->select('SELECT datname FROM pg_database WHERE datname LIKE ?', [$prefixPattern]);
            foreach ($matching as $match) {
                $name = DbRow::optStr($match, 'datname');
                if ($name !== null) {
                    $trackedDatabases[] = $name;
                }
            }
            foreach (array_values(array_unique($trackedDatabases)) as $dbName) {
                $quoted = '"'.str_replace('"', '""', $dbName).'"';
                try {
                    $connection->statement('ALTER DATABASE '.$quoted.' WITH IS_TEMPLATE = false ALLOW_CONNECTIONS = true');
                } catch (Throwable) {
                }
                $connection->statement('DROP DATABASE IF EXISTS '.$quoted.' WITH (FORCE)');
            }
            $connection->statement('DROP ROLE IF EXISTS "'.$runtimeRole.'"');
        },
    ];
}

function makeStatelessAnchor(): RecoveryAnchor
{
    return new class implements RecoveryAnchor
    {
        private string $generation = 'gen-1';

        /** @var array<string, array<string, mixed>> */
        private array $entries = [];

        public function generation(): string
        {
            return $this->generation;
        }

        /** @return array<string, array<string, mixed>> */
        public function entries(): array
        {
            return $this->entries;
        }

        /** @param array<string, mixed> $original */
        public function remember(string $keyHash, array $original): void
        {
            $this->entries[$keyHash] = $original;
        }

        public function advance(string $expectedGeneration): string
        {
            if ($expectedGeneration !== $this->generation) {
                throw new RuntimeException('Generation mismatch on anchor advance.');
            }
            $this->generation = $expectedGeneration.'-advanced';

            return $this->generation;
        }
    };
}

it('locks template database with ALLOW_CONNECTIONS=true, denies runtime role, and clones via WAL_LOG', function (): void {
    $env = setupProvisioningCluster(lockTemplate: true);
    $suffix = bin2hex(random_bytes(4));
    $dbCounter = 0;

    try {
        $catalog = $env['connection'];
        $identity = SuiteDatabaseConnection::pgsqlIdentity();

        $row = $catalog->selectOne('SELECT datistemplate, datallowconn FROM pg_database WHERE datname = ?', [$env['templateDatabase']]);
        expect($row)->not->toBeNull()
            ->and((bool) ($row->datistemplate ?? false))->toBeTrue()
            ->and((bool) ($row->datallowconn ?? false))->toBeTrue();

        expect(fn (): PDO => new PDO(
            sprintf('pgsql:host=%s;port=%d;dbname=%s', $identity->host, $identity->port, $env['templateDatabase']),
            $env['runtimeRole'],
            $env['runtimePassword'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_PERSISTENT => false],
        ))->toThrow(PDOException::class);

        $verifier = new TemplateIntegrityVerifier(
            'pgsql',
            new SchemaCatalogueSerializer,
            new TemplateIntegrityLock,
            $env['trust'],
            $this->app->make('db'),
            new ConnectionFactory(new Container),
        );
        $qualified = $verifier->qualify(new ClaimRequest('req:tpl-lock', $env['clusterIds'][0], $env['templateId'], str_repeat('a', 64)));
        expect($qualified->templateVersion)->toBe(1);
        $verifier->verifyCurrent(1, $env['clusterIds'][0]);

        $anchor = makeStatelessAnchor();
        $owner = PostgresFactory::owner(
            $catalog,
            $this->app->make('db'),
            $env['trust'],
            static fn (object $r): array => [
                'driver' => 'pgsql',
                'host' => $catalog->getConfig('host'),
                'port' => $catalog->getConfig('port'),
                'database' => DbRow::str($r, 'database_name'),
                'username' => $env['runtimeRole'],
                'password' => $env['runtimePassword'],
            ],
            static function (string $id) use (&$dbCounter, $suffix, $env): string {
                $dbCounter++;
                $name = 'tenant_saga_c'.$dbCounter.'_'.$suffix.'_test';
                ($env['trackDatabase'])($name);

                return $name;
            },
            $env['runtimeRole'],
            $env['templateMarker'],
            anchor: $anchor,
        );

        $allow = new Admission(static fn (): bool => true);
        $receipt = $owner->claim(
            new ProvisionIntent('host:tpl-clone', $env['clusterIds'][0], $env['templateId'], 1, $env['manifestHash'], []),
            new OperationKey('saga', 'claim-locked-tpl'),
            $allow,
        );
        expect($receipt->status)->toBe(OperationStatus::Succeeded);

        $resource = $catalog->table('tenant_pg_resources')->where('resource_ref', $receipt->resourceRef)->first();
        expect($resource)->not->toBeNull();
        $clonedDb = DbRow::str($resource, 'database_name');
        $exists = $catalog->selectOne('SELECT 1 FROM pg_database WHERE datname = ?', [$clonedDb]);
        expect($exists)->not->toBeNull();
    } finally {
        ($env['cleanup'])();
    }
});

it('drops unactivated databases without an archive using PhysicalFence and WITH FORCE, enforces activation race and OID checks, and recovers unknown crashes', function (): void {
    $env = setupProvisioningCluster(capacity: 2, lockTemplate: true);
    $suffix = bin2hex(random_bytes(4));
    $dbCounter = 0;

    try {
        $catalog = $env['connection'];
        $identity = SuiteDatabaseConnection::pgsqlIdentity();
        $anchor = makeStatelessAnchor();

        $runtimeRoute = static fn (object $r): array => [
            'driver' => 'pgsql',
            'host' => $catalog->getConfig('host'),
            'port' => $catalog->getConfig('port'),
            'database' => DbRow::str($r, 'database_name'),
            'username' => $env['runtimeRole'],
            'password' => $env['runtimePassword'],
        ];
        $databaseNameFor = static function (string $id) use (&$dbCounter, $suffix, $env): string {
            $dbCounter++;
            $name = 'tenant_saga_u'.$dbCounter.'_'.$suffix.'_test';
            ($env['trackDatabase'])($name);

            return $name;
        };

        $owner = PostgresFactory::owner(
            $catalog,
            $this->app->make('db'),
            $env['trust'],
            $runtimeRoute,
            $databaseNameFor,
            $env['runtimeRole'],
            $env['templateMarker'],
            anchor: $anchor,
        );

        // Build matching PendingPool to create real unactivated 'provisioning' resources before activation.
        $factory = new ConnectionFactory(new Container);
        $management = PostgresRoute::enforceNonPersistent(DbRow::configMap($catalog));
        $integrity = new TemplateIntegrityVerifier('pgsql', new SchemaCatalogueSerializer, new TemplateIntegrityLock, $env['trust'], $this->app->make('db'), $factory);
        $bindingVerifier = new PostgresBindingVerifier($catalog, $runtimeRoute, $anchor, maintenance: true);
        $verifySnapshot = static function (ResourceSnapshot $s) use ($catalog, $bindingVerifier, $runtimeRoute): void {
            $r = $catalog->table('tenant_pg_resources')->where('resource_ref', $s->resourceRef)->first() ?? throw new RuntimeException('Missing resource');
            $bindingVerifier->verify(new BindingVerificationInput(
                new BindingExpectation(DbRow::str($r, 'resource_ref'), DbRow::str($r, 'incarnation'), DbRow::str($r, 'route_revision')),
                new PhysicalAccess($runtimeRoute($r)),
            ));
        };
        $journal = new ProvisionJournal($catalog, $integrity, $verifySnapshot, $anchor);
        $clonerFactory = static function (Closure $fence, ResourceSnapshot $s) use ($catalog, $integrity, $factory, $management, $env, $verifySnapshot): TemplateClonePostgreSQLManager {
            $gen = DbRow::str($catalog->table('tenant_pg_resources')->where('resource_ref', $s->resourceRef)->first(), 'recovery_generation');
            $writer = new MarkerWriter($factory, $management, $env['runtimeRole'], $gen, $env['templateMarker'], $fence);

            return new TemplateClonePostgreSQLManager($catalog, $integrity, $verifySnapshot, $writer->stamp(...), $fence);
        };
        $pool = new PendingPool($catalog, $integrity, $journal, $clonerFactory, $verifySnapshot, $databaseNameFor, $anchor);

        $allow = new Admission(static fn (): bool => true);

        // 1. Happy archive-free drop WITH (FORCE) over a lingering idle connection, capacity 1->0, idempotent retry, reused name/OID refusal.
        $key1 = new OperationKey('saga', 'unactivated-1');
        $intent1 = new ProvisionIntent('host:unactivated-1', $env['clusterIds'][0], $env['templateId'], 1, $env['manifestHash'], []);
        $allocReceipt1 = $pool->allocate($intent1, $key1, $allow);
        expect($allocReceipt1->status)->toBe(OperationStatus::Succeeded);

        $row1 = $catalog->table('tenant_pg_resources')->where('resource_ref', $allocReceipt1->resourceRef)->first();
        expect($row1)->not->toBeNull()
            ->and(DbRow::str($row1, 'status'))->toBe('provisioning')
            ->and($catalog->table('tenant_pg_operations')->where('resource_ref', $allocReceipt1->resourceRef)->exists())->toBeFalse()
            ->and(DbRow::int($catalog->table('tenant_pg_clusters')->where('id', $env['clusterIds'][0])->first(), 'database_count'))->toBe(1);

        $unactivatedDb1 = DbRow::str($row1, 'database_name');
        $oid1 = (string) DbRow::raw($catalog->selectOne('SELECT oid FROM pg_database WHERE datname = ?', [$unactivatedDb1]), 'oid');

        // Open an active idle connection to prove DROP DATABASE ... WITH (FORCE) terminates backends.
        $idlePdo = new PDO(
            sprintf('pgsql:host=%s;port=%d;dbname=%s', $identity->host, $identity->port, $unactivatedDb1),
            $env['runtimeRole'],
            $env['runtimePassword'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_PERSISTENT => false],
        );

        $dropReceipt = $owner->dropUnactivated($allocReceipt1->resourceRef, $allocReceipt1->incarnation, $key1, $allow, $oid1);
        expect($dropReceipt->status)->toBe(OperationStatus::Succeeded)
            ->and($catalog->selectOne('SELECT 1 FROM pg_database WHERE datname = ?', [$unactivatedDb1]))->toBeNull()
            ->and(DbRow::int($catalog->table('tenant_pg_clusters')->where('id', $env['clusterIds'][0])->first(), 'database_count'))->toBe(0);

        $row1After = $catalog->table('tenant_pg_resources')->where('resource_ref', $allocReceipt1->resourceRef)->first();
        expect(DbRow::str($row1After, 'status'))->toBe('deleted')
            ->and(DbRow::raw($row1After, 'deleted_at'))->not->toBeNull()
            ->and(DbRow::bool($row1After, 'capacity_released'))->toBeTrue();

        // Lingering idle connection was forcibly disconnected by WITH (FORCE).
        expect(static fn (): PDOStatement|false => $idlePdo->query('SELECT 1'))->toThrow(PDOException::class);
        $idlePdo = null;

        // Idempotent retry returns the same succeeded operation receipt without decrementing capacity again.
        $retryReceipt = $owner->dropUnactivated($allocReceipt1->resourceRef, $allocReceipt1->incarnation, $key1, $allow, $oid1);
        expect($retryReceipt->operationId)->toBe($dropReceipt->operationId)
            ->and(DbRow::int($catalog->table('tenant_pg_clusters')->where('id', $env['clusterIds'][0])->first(), 'database_count'))->toBe(0);

        // Retry against a newly created database reusing the same name must refuse fail-closed.
        $catalog->getPdo()->exec('CREATE DATABASE "'.$unactivatedDb1.'"');
        try {
            try {
                $owner->dropUnactivated($allocReceipt1->resourceRef, $allocReceipt1->incarnation, $key1, $allow, $oid1);
                $this->fail('Expected ContextUnavailable wrapping ClaimUnavailable.');
            } catch (ContextUnavailable $failure) {
                expect($failure->getPrevious())->toBeInstanceOf(ClaimUnavailable::class);
            }
        } finally {
            $catalog->statement('DROP DATABASE IF EXISTS "'.$unactivatedDb1.'" WITH (FORCE)');
        }

        // 2. Wrong incarnation, wrong OID, wrong claimKey, concurrent 'deleting' claim refusal, and crash recovery resume.
        $key2 = new OperationKey('saga', 'unactivated-2');
        $intent2 = new ProvisionIntent('host:unactivated-2', $env['clusterIds'][0], $env['templateId'], 1, $env['manifestHash'], []);
        $allocReceipt2 = $pool->allocate($intent2, $key2, $allow);
        $row2 = $catalog->table('tenant_pg_resources')->where('resource_ref', $allocReceipt2->resourceRef)->first();
        $unactivatedDb2 = DbRow::str($row2, 'database_name');
        $oid2 = (string) DbRow::raw($catalog->selectOne('SELECT oid FROM pg_database WHERE datname = ?', [$unactivatedDb2]), 'oid');

        expect(fn (): OperationReceipt => $owner->dropUnactivated($allocReceipt2->resourceRef, 'wrong-incarnation', $key2, $allow))
            ->toThrow(StaleIncarnation::class);
        try {
            $owner->dropUnactivated($allocReceipt2->resourceRef, $allocReceipt2->incarnation, $key2, $allow, '99999999');
            $this->fail('Expected ContextUnavailable wrapping ClaimUnavailable on mismatched OID.');
        } catch (ContextUnavailable $failure) {
            expect($failure->getPrevious())->toBeInstanceOf(ClaimUnavailable::class);
        }
        try {
            $owner->dropUnactivated($allocReceipt2->resourceRef, $allocReceipt2->incarnation, new OperationKey('saga', 'other-key'), $allow);
            $this->fail('Expected IdempotencyConflict wrapping ClaimConflict on mismatched claimKey.');
        } catch (IdempotencyConflict $failure) {
            expect($failure->getPrevious())->toBeInstanceOf(ClaimConflict::class);
        }

        // Simulate concurrent drop-vs-claim race: once 'deleting' is persisted, ClaimReceiptStore refuses to activate.
        $catalog->table('tenant_pg_resources')->where('resource_ref', $allocReceipt2->resourceRef)->update(['status' => 'deleting']);
        expect(fn (): OperationReceipt => $owner->claim($intent2, $key2, $allow))
            ->toThrow(ResourceQuarantined::class);

        // Resume after a crash with the original physical database still present.
        $compKeyHash = hash('sha256', "tenant:drop_unactivated:v1\0".$key2->storageKey()."\0".$allocReceipt2->resourceRef."\0".$allocReceipt2->incarnation);
        $unknownOpId = (string) Str::uuid7();
        $digest2 = hash('sha256', 'unknown-resume');
        $catalog->table('tenant_pg_lifecycle_operations')->insert([
            'id' => $unknownOpId,
            'key_namespace' => $key2->namespace,
            'operation_key' => $key2->key,
            'key_hash' => $compKeyHash,
            'kind' => 'drop_unactivated',
            'purpose_ref' => 'saga:drop_unactivated',
            'resource_ref' => $allocReceipt2->resourceRef,
            'incarnation' => $allocReceipt2->incarnation,
            'cluster_id' => $env['clusterIds'][0],
            'database_name' => $unactivatedDb2,
            'route_revision' => DbRow::str($row2, 'route_revision'),
            'recovery_generation' => DbRow::str($row2, 'recovery_generation'),
            'input_digest' => $digest2,
            'intent_digest' => $digest2,
            'status' => 'unknown',
            'attempt_generation' => 1,
            'receipt_version' => 1,
            'observed_effect' => 'none',
            'cancel_requested' => false,
            'database_oid' => $oid2,
        ]);

        expect(fn (): OperationReceipt => $owner->dropUnactivated($allocReceipt2->resourceRef, $allocReceipt2->incarnation, $key2, $allow))
            ->toThrow(ContextUnavailable::class);
        $resumedReceipt = $owner->dropUnactivated($allocReceipt2->resourceRef, $allocReceipt2->incarnation, $key2, $allow, $oid2);
        expect($resumedReceipt->status)->toBe(OperationStatus::Succeeded)
            ->and($resumedReceipt->operationId)->toBe($unknownOpId)
            ->and($catalog->selectOne('SELECT 1 FROM pg_database WHERE datname = ?', [$unactivatedDb2]))->toBeNull()
            ->and(DbRow::int($catalog->table('tenant_pg_clusters')->where('id', $env['clusterIds'][0])->first(), 'database_count'))->toBe(0);

        // 3. Activated resource ('ready') must never be droppable via dropUnactivated.
        $key3 = new OperationKey('saga', 'activated-3');
        $intent3 = new ProvisionIntent('host:activated-3', $env['clusterIds'][0], $env['templateId'], 1, $env['manifestHash'], []);
        $activatedReceipt = $owner->claim($intent3, $key3, $allow);
        expect($activatedReceipt->status)->toBe(OperationStatus::Succeeded);

        expect(fn (): OperationReceipt => $owner->dropUnactivated($activatedReceipt->resourceRef, $activatedReceipt->incarnation, $key3, $allow))
            ->toThrow(ResourceQuarantined::class);
    } finally {
        ($env['cleanup'])();
    }
});

it('requires original physical identity, queries anchorless compensation, and preserves cancellation effects', function (): void {
    $env = setupProvisioningCluster(capacity: 3, lockTemplate: true);
    $suffix = bin2hex(random_bytes(4));
    $dbCounter = 0;

    try {
        $catalog = $env['connection'];
        $anchor = makeStatelessAnchor();

        $runtimeRoute = static fn (object $r): array => [
            'driver' => 'pgsql',
            'host' => $catalog->getConfig('host'),
            'port' => $catalog->getConfig('port'),
            'database' => DbRow::str($r, 'database_name'),
            'username' => $env['runtimeRole'],
            'password' => $env['runtimePassword'],
        ];
        $databaseNameFor = static function (string $id) use (&$dbCounter, $suffix, $env): string {
            $dbCounter++;
            $name = 'tenant_saga_r2_'.$dbCounter.'_'.$suffix.'_test';
            ($env['trackDatabase'])($name);

            return $name;
        };

        $owner = PostgresFactory::owner(
            $catalog,
            $this->app->make('db'),
            $env['trust'],
            $runtimeRoute,
            $databaseNameFor,
            $env['runtimeRole'],
            $env['templateMarker'],
        );

        $factory = new ConnectionFactory(new Container);
        $management = PostgresRoute::enforceNonPersistent(DbRow::configMap($catalog));
        $integrity = new TemplateIntegrityVerifier('pgsql', new SchemaCatalogueSerializer, new TemplateIntegrityLock, $env['trust'], $this->app->make('db'), $factory);
        $bindingVerifier = new PostgresBindingVerifier($catalog, $runtimeRoute, $anchor, maintenance: true);
        $verifySnapshot = static function (ResourceSnapshot $s) use ($catalog, $bindingVerifier, $runtimeRoute): void {
            $r = $catalog->table('tenant_pg_resources')->where('resource_ref', $s->resourceRef)->first() ?? throw new RuntimeException('Missing resource');
            $bindingVerifier->verify(new BindingVerificationInput(
                new BindingExpectation(DbRow::str($r, 'resource_ref'), DbRow::str($r, 'incarnation'), DbRow::str($r, 'route_revision')),
                new PhysicalAccess($runtimeRoute($r)),
            ));
        };
        $journal = new ProvisionJournal($catalog, $integrity, $verifySnapshot, $anchor);
        $clonerFactory = static function (Closure $fence, ResourceSnapshot $s) use ($catalog, $integrity, $factory, $management, $env, $verifySnapshot): TemplateClonePostgreSQLManager {
            $gen = DbRow::str($catalog->table('tenant_pg_resources')->where('resource_ref', $s->resourceRef)->first(), 'recovery_generation');
            $writer = new MarkerWriter($factory, $management, $env['runtimeRole'], $gen, $env['templateMarker'], $fence);

            return new TemplateClonePostgreSQLManager($catalog, $integrity, $verifySnapshot, $writer->stamp(...), $fence);
        };
        $pool = new PendingPool($catalog, $integrity, $journal, $clonerFactory, $verifySnapshot, $databaseNameFor, $anchor);
        $allow = new Admission(static fn (): bool => true);

        // A clone with the original marker must fail both without an OID and with the retained original OID.
        $key1 = new OperationKey('saga', 'r2-replaced-1');
        $intent1 = new ProvisionIntent('host:r2-replaced-1', $env['clusterIds'][0], $env['templateId'], 1, $env['manifestHash'], []);
        $alloc1 = $pool->allocate($intent1, $key1, $allow);
        $row1 = $catalog->table('tenant_pg_resources')->where('resource_ref', $alloc1->resourceRef)->first();
        $db1 = DbRow::str($row1, 'database_name');

        $originalOid = (string) DbRow::raw($catalog->selectOne('SELECT oid FROM pg_database WHERE datname = ?', [$db1]), 'oid');
        $originalName = 'tenant_saga_r2_original_'.$suffix.'_test';
        ($env['trackDatabase'])($originalName);
        $catalog->getPdo()->exec('ALTER DATABASE "'.$db1.'" RENAME TO "'.$originalName.'"');
        $catalog->getPdo()->exec('CREATE DATABASE "'.$db1.'" TEMPLATE "'.$originalName.'" STRATEGY WAL_LOG');

        try {
            $owner->dropUnactivated($alloc1->resourceRef, $alloc1->incarnation, $key1, $allow);
            $this->fail('Expected ContextUnavailable wrapping ClaimUnavailable when database was replaced before first call without OID.');
        } catch (ContextUnavailable $failure) {
            expect($failure->getPrevious())->toBeInstanceOf(ClaimUnavailable::class);
        }
        try {
            $owner->dropUnactivated($alloc1->resourceRef, $alloc1->incarnation, $key1, $allow, $originalOid);
            $this->fail('Expected ContextUnavailable wrapping ClaimUnavailable when a clone has a different OID.');
        } catch (ContextUnavailable $failure) {
            expect($failure->getPrevious())->toBeInstanceOf(ClaimUnavailable::class);
        }
        expect($catalog->selectOne('SELECT 1 FROM pg_database WHERE datname = ?', [$db1]))->not->toBeNull();
        $catalog->getPdo()->exec('DROP DATABASE "'.$db1.'" WITH (FORCE)');

        $key2 = new OperationKey('saga', 'r2-original-2');
        $intent2 = new ProvisionIntent('host:r2-original-2', $env['clusterIds'][0], $env['templateId'], 1, $env['manifestHash'], []);
        $alloc2 = $pool->allocate($intent2, $key2, $allow);
        $row2 = $catalog->table('tenant_pg_resources')->where('resource_ref', $alloc2->resourceRef)->first();
        $db2 = DbRow::str($row2, 'database_name');
        $expectedOid2 = (string) DbRow::raw($catalog->selectOne('SELECT oid FROM pg_database WHERE datname = ?', [$db2]), 'oid');

        $dropReceipt = $owner->dropUnactivated($alloc2->resourceRef, $alloc2->incarnation, $key2, $allow, $expectedOid2);
        $dropRef = new OperationRef($key2->namespace, $dropReceipt->operationId, $dropReceipt->resourceRef, $dropReceipt->incarnation);
        expect($dropReceipt->status)->toBe(OperationStatus::Succeeded)
            ->and($owner->queryOperation($dropRef, $allow))->toEqual($dropReceipt)
            ->and($catalog->selectOne('SELECT 1 FROM pg_database WHERE datname = ?', [$db2]))->toBeNull()
            ->and(DbRow::int($catalog->table('tenant_pg_clusters')->where('id', $env['clusterIds'][0])->first(), 'database_count'))->toBe(1);

        // 3. Compensating an accepted (pre-CREATE) provision attempt closes it atomically so a delayed worker cannot CREATE DATABASE.
        $key3 = new OperationKey('saga', 'r2-delayed-3');
        $intent3 = new ProvisionIntent('host:r2-delayed-3', $env['clusterIds'][0], $env['templateId'], 1, $env['manifestHash'], []);
        $delayedDb3 = 'tenant_saga_r2_delayed_'.$suffix.'_test';
        ($env['trackDatabase'])($delayedDb3);
        $resId3 = (string) Str::uuid7();
        $resRef3 = 'pg:'.$resId3;
        $inc3 = (string) Str::uuid7();
        $catalog->table('tenant_pg_resources')->insert([
            'id' => $resId3,
            'cluster_id' => $env['clusterIds'][0],
            'template_version' => 1,
            'status' => 'provisioning',
            'signup_key' => $key3->storageKey(),
            'signup_request_digest' => $intent3->digest(),
            'signup_cluster_id' => $env['clusterIds'][0],
            'signup_template_id' => $env['templateId'],
            'resource_ref' => $resRef3,
            'incarnation' => $inc3,
            'database_name' => $delayedDb3,
            'route_revision' => '1',
            'recovery_generation' => 'gen-1',
            'capacity_released' => false,
        ]);
        $catalog->table('tenant_pg_clusters')->where('id', $env['clusterIds'][0])->increment('database_count');
        $acceptedReceipt3 = $journal->register(
            $intent3,
            $key3,
            new ResourceSnapshot($resRef3, $inc3, 1, $env['clusterIds'][0], $delayedDb3),
            $env['templateDatabase'],
            $allow,
        );
        expect($acceptedReceipt3->status)->toBe(OperationStatus::Accepted);

        $compReceipt3 = $owner->dropUnactivated($resRef3, $inc3, $key3, $allow);
        expect($compReceipt3->status)->toBe(OperationStatus::Succeeded)
            ->and($catalog->table('tenant_pg_provision_attempts')->where('id', $acceptedReceipt3->operationId)->value('status'))->toBe('cancelled')
            ->and(DbRow::str($catalog->table('tenant_pg_resources')->where('id', $resId3)->first(), 'status'))->toBe('deleted')
            ->and(DbRow::int($catalog->table('tenant_pg_clusters')->where('id', $env['clusterIds'][0])->first(), 'database_count'))->toBe(1);

        expect(fn (): OperationReceipt => $journal->execute(
            $acceptedReceipt3->operationId,
            $allow,
            static fn (Closure $fence): TemplateClonePostgreSQLManager => $clonerFactory(
                $fence,
                new ResourceSnapshot($resRef3, $inc3, 1, $env['clusterIds'][0], $delayedDb3),
            ),
        ))->toThrow(ClaimUnavailable::class);
        expect($catalog->selectOne('SELECT 1 FROM pg_database WHERE datname = ?', [$delayedDb3]))->toBeNull();

        foreach (['before-drop-unactivated' => ObservedEffect::None, 'after-drop-unactivated' => ObservedEffect::Dropped] as $cancelAt => $effect) {
            $key = new OperationKey('saga', 'cancel-'.$cancelAt);
            $intent = new ProvisionIntent('host:cancel-'.$cancelAt, $env['clusterIds'][0], $env['templateId'], 1, $env['manifestHash'], []);
            $allocated = $pool->allocate($intent, $key, $allow);
            $db = $catalog->table('tenant_pg_resources')->where('resource_ref', $allocated->resourceRef)->value('database_name');
            $oid = (string) DbRow::raw($catalog->selectOne('SELECT oid FROM pg_database WHERE datname = ?', [$db]), 'oid');
            $compensation = new LifecycleJournal($catalog, static function (): void {}, checkpoint: static function (string $point, object $op) use ($owner, $allow, $cancelAt): void {
                if ($point === $cancelAt) {
                    $owner->cancelIntent(new OperationRef(DbRow::str($op, 'key_namespace'), DbRow::str($op, 'id'), DbRow::str($op, 'resource_ref'), DbRow::str($op, 'incarnation')), $allow);
                }
            });
            $receipt = $compensation->dropUnactivated($allocated->resourceRef, $allocated->incarnation, $key, $allow, $oid);
            $ref = new OperationRef($key->namespace, $receipt->operationId, $receipt->resourceRef, $receipt->incarnation);
            expect($receipt->status)->toBe(OperationStatus::Cancelled)
                ->and($receipt->observedEffect)->toBe($effect)
                ->and($owner->queryOperation($ref, $allow))->toEqual($receipt)
                ->and($owner->dropUnactivated($allocated->resourceRef, $allocated->incarnation, $key, $allow, $oid))->toEqual($receipt)
                ->and($catalog->selectOne('SELECT 1 FROM pg_database WHERE datname = ?', [$db]) === null)->toBe($effect === ObservedEffect::Dropped);
        }
    } finally {
        ($env['cleanup'])();
    }
});

it('supports stateless implementations of legacy ArchiveStore and RecoveryAnchor aliases through claim, export, delete, quarantine, restore, complete, and reopen', function (): void {
    $env = setupProvisioningCluster(capacity: 2, lockTemplate: true);
    $suffix = bin2hex(random_bytes(4));
    $dbCounter = 0;

    try {
        $catalog = $env['connection'];
        $identity = SuiteDatabaseConnection::pgsqlIdentity();

        $anchor = makeStatelessAnchor();
        $archives = new class implements ArchiveStore
        {
            /** @var array<string, ArchiveManifest> */
            private array $objects = [];

            public function write(object $resource, string $operationId, string $exportId, string $destinationRef): ArchiveManifest
            {
                $payload = json_encode([
                    'resource_ref' => DbRow::str($resource, 'resource_ref'),
                    'incarnation' => DbRow::str($resource, 'incarnation'),
                    'export_id' => $exportId,
                ], JSON_THROW_ON_ERROR);
                $manifest = new ArchiveManifest(
                    $exportId,
                    $operationId,
                    DbRow::str($resource, 'resource_ref'),
                    DbRow::str($resource, 'incarnation'),
                    DbRow::str($resource, 'route_revision'),
                    DbRow::str($resource, 'recovery_generation'),
                    $destinationRef,
                    hash('sha256', $payload),
                    strlen($payload),
                );
                $this->objects[$exportId] = $manifest;

                return $manifest;
            }

            public function verify(ArchiveManifest $manifest): bool
            {
                return ($this->objects[$manifest->exportId] ?? null) == $manifest;
            }

            public function recover(string $exportId): ?ArchiveManifest
            {
                return $this->objects[$exportId] ?? null;
            }
        };

        expect($anchor)->toBeInstanceOf(RecoveryAnchor::class)
            ->and($archives)->toBeInstanceOf(ArchiveStore::class);

        $runtimeRoute = static fn (object $r): array => [
            'driver' => 'pgsql',
            'host' => $catalog->getConfig('host'),
            'port' => $catalog->getConfig('port'),
            'database' => DbRow::str($r, 'database_name'),
            'username' => $env['runtimeRole'],
            'password' => $env['runtimePassword'],
        ];

        $owner = PostgresFactory::owner(
            $catalog,
            $this->app->make('db'),
            $env['trust'],
            $runtimeRoute,
            static function (string $id) use (&$dbCounter, $suffix, $env): string {
                $dbCounter++;
                $name = 'tenant_saga_r'.$dbCounter.'_'.$suffix.'_test';
                ($env['trackDatabase'])($name);

                return $name;
            },
            $env['runtimeRole'],
            $env['templateMarker'],
            archives: $archives,
            anchor: $anchor,
            retentionPolicy: static fn (): bool => true,
        );

        $allow = new Admission(static fn (): bool => true);
        $claimReceipt = $owner->claim(
            new ProvisionIntent('host:s3-lifecycle', $env['clusterIds'][0], $env['templateId'], 1, $env['manifestHash'], []),
            new OperationKey('lifecycle', 'claim-1'),
            $allow,
        );
        expect($claimReceipt->status)->toBe(OperationStatus::Succeeded);

        $resource = $catalog->table('tenant_pg_resources')->where('resource_ref', $claimReceipt->resourceRef)->first();
        $targetDatabase = DbRow::str($resource, 'database_name');

        $exportReceipt = $owner->requestExport(
            new ExportIntent($claimReceipt->resourceRef, $claimReceipt->incarnation, 'archive:s3-bucket', 'retention:standard'),
            new OperationKey('lifecycle', 'export-1'),
            $allow,
        );
        expect($exportReceipt->status)->toBe(OperationStatus::Succeeded)
            ->and($exportReceipt->exportRef)->not->toBeNull();

        $exportRef = $exportReceipt->exportRef;
        $exportSummary = $owner->queryExport($exportRef, $allow);
        $manifest = $archives->recover($exportRef->exportId);
        expect($manifest)->toBeInstanceOf(ArchiveManifest::class)
            ->and($exportSummary->manifest?->sha256)->toBe($manifest->sha256)
            ->and($owner->queryOperation(new OperationRef($exportRef->operation->namespace, $exportReceipt->operationId, $claimReceipt->resourceRef, $claimReceipt->incarnation), $allow)->status)->toBe(OperationStatus::Succeeded);

        $deleteReceipt = $owner->requestDelete(
            new DeleteIntent($claimReceipt->resourceRef, $claimReceipt->incarnation, $exportRef, 'policy:retain-export'),
            new OperationKey('lifecycle', 'delete-1'),
            $allow,
        );
        expect($deleteReceipt->status)->toBe(OperationStatus::Succeeded)
            ->and($catalog->selectOne('SELECT 1 FROM pg_database WHERE datname = ?', [$targetDatabase]))->toBeNull()
            ->and(DbRow::int($catalog->table('tenant_pg_clusters')->where('id', $env['clusterIds'][0])->first(), 'database_count'))->toBe(0);

        $plan = $owner->admitRecovery(
            new RecoveryIntent(
                RecoveryKind::Restore,
                $exportRef,
                $manifest->sha256,
                $claimReceipt->resourceRef,
                $claimReceipt->incarnation,
                $env['clusterIds'][0],
                $targetDatabase,
                'recovery:restore',
            ),
            $allow,
        );

        $operator = $owner->recoveryOperator();
        $newGen = $operator->quarantine($plan, $allow);
        expect($newGen)->not->toBe('gen-1');

        // Operator restores archived physical DB containing original binding marker.
        $catalog->getPdo()->exec('CREATE DATABASE "'.$targetDatabase.'"');
        $restoredPdo = new PDO(
            sprintf('pgsql:host=%s;port=%d;dbname=%s', $identity->host, $identity->port, $targetDatabase),
            $identity->username,
            SuiteDatabaseConnection::pgsqlPassword(),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_PERSISTENT => false],
        );
        $restoredPdo->exec('REVOKE CREATE ON SCHEMA public FROM PUBLIC');
        $restoredPdo->exec('CREATE TABLE public.tenant_binding (singleton boolean PRIMARY KEY CHECK(singleton), protocol text NOT NULL, owner_id text NOT NULL, resource_ref text NOT NULL, incarnation text NOT NULL, recovery_generation text NOT NULL)');
        $restoredPdo->exec(sprintf(
            "INSERT INTO public.tenant_binding (singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation) VALUES (true, 'tenant.binding/1', 'tenant-postgres', '%s', '%s', '%s')",
            $plan->archive->resourceRef,
            $plan->archive->incarnation,
            $plan->archive->recoveryGeneration,
        ));
        $restoredPdo->exec('REVOKE ALL ON public.tenant_binding FROM PUBLIC');
        $restoredPdo->exec('GRANT USAGE ON SCHEMA public TO "'.$env['runtimeRole'].'"');
        $restoredPdo->exec('GRANT SELECT ON public.tenant_binding TO "'.$env['runtimeRole'].'"');
        $restoredPdo = null;

        $recovery = $operator->complete($plan, $newGen, $allow);
        $operator->reopen($recovery, $allow);

        $restoredRow = $catalog->table('tenant_pg_resources')->where('resource_ref', $claimReceipt->resourceRef)->first();
        expect(DbRow::str($restoredRow, 'status'))->toBe('ready')
            ->and(DbRow::str($restoredRow, 'recovery_generation'))->toBe($newGen)
            ->and(DbRow::int($catalog->table('tenant_pg_clusters')->where('id', $env['clusterIds'][0])->first(), 'database_count'))->toBe(1);

        $bindings = PostgresFactory::bindings($catalog, $runtimeRoute, $anchor);
        $verified = $bindings->resolve($recovery->resourceRef);
        expect($verified->recoveryGeneration)->toBe($newGen)
            ->and($verified->expected->incarnation)->toBe($recovery->incarnation);

        expect(fn (): OperationReceipt => $owner->queryOperation(new OperationRef($exportRef->operation->namespace, $exportReceipt->operationId, $claimReceipt->resourceRef, $claimReceipt->incarnation), $allow))
            ->toThrow(StaleIncarnation::class);
    } finally {
        ($env['cleanup'])();
    }
});

it('routes pooled runtime endpoints separately from direct management routes via ClusterRouteCatalog', function (): void {
    $cluster1 = '11111111-1111-4111-8111-111111111111';
    $cluster2 = '22222222-2222-4222-8222-222222222222';
    $env = setupProvisioningCluster(clusterIds: [$cluster1, $cluster2], capacity: 2, lockTemplate: true);
    $suffix = bin2hex(random_bytes(4));
    $dbCounter = 0;

    try {
        $catalog = $env['connection'];
        $anchor = makeStatelessAnchor();
        $identity = SuiteDatabaseConnection::pgsqlIdentity();
        $managementBase = PostgresRoute::enforceNonPersistent(DbRow::configMap($catalog));

        $catalogRoutes = new ClusterRouteCatalog([
            new ClusterRoute(
                clusterId: $cluster1,
                managementRoute: [
                    'driver' => 'pgsql',
                    'host' => $identity->host,
                    'port' => $identity->port,
                    'username' => $managementBase['username'] ?? $identity->username,
                    'password' => $managementBase['password'] ?? SuiteDatabaseConnection::pgsqlPassword(),
                ],
                runtimeRoute: [
                    'driver' => 'pgsql',
                    'host' => $identity->host,
                    'port' => 6432,
                    'username' => $env['runtimeRole'],
                    'password' => $env['runtimePassword'],
                ],
            ),
            new ClusterRoute(
                clusterId: $cluster2,
                managementRoute: [
                    'driver' => 'pgsql',
                    'host' => $identity->host,
                    'port' => $identity->port,
                    'username' => $managementBase['username'] ?? $identity->username,
                    'password' => $managementBase['password'] ?? SuiteDatabaseConnection::pgsqlPassword(),
                ],
                runtimeRoute: [
                    'driver' => 'pgsql',
                    'host' => 'pool-secondary.internal',
                    'port' => 6432,
                    'username' => $env['runtimeRole'],
                    'password' => $env['runtimePassword'],
                ],
            ),
        ]);

        $pooledRuntimeRoute = static fn (object $r): array => [
            'driver' => 'pgsql',
            'host' => DbRow::str($r, 'cluster_id') === $cluster2 ? 'pool-secondary.internal' : $identity->host,
            'port' => 6432,
            'database' => DbRow::str($r, 'database_name'),
            'username' => $env['runtimeRole'],
            'password' => $env['runtimePassword'],
        ];

        $owner = PostgresFactory::owner(
            $catalog,
            $this->app->make('db'),
            $env['trust'],
            $pooledRuntimeRoute,
            static function (string $id) use (&$dbCounter, $suffix, $env): string {
                $dbCounter++;
                $name = 'tenant_saga_p'.$dbCounter.'_'.$suffix.'_test';
                ($env['trackDatabase'])($name);

                return $name;
            },
            $env['runtimeRole'],
            $env['templateMarker'],
            anchor: $anchor,
            clusters: $catalogRoutes,
        );

        $allow = new Admission(static fn (): bool => true);
        $receipt1 = $owner->claim(
            new ProvisionIntent('host:pooled-c1', $cluster1, $env['templateId'], 1, $env['manifestHash'], []),
            new OperationKey('pool', 'claim-c1'),
            $allow,
        );
        $receipt2 = $owner->claim(
            new ProvisionIntent('host:pooled-c2', $cluster2, $env['templateId'], 1, $env['manifestHash'], []),
            new OperationKey('pool', 'claim-c2'),
            $allow,
        );
        expect($receipt1->status)->toBe(OperationStatus::Succeeded)
            ->and($receipt2->status)->toBe(OperationStatus::Succeeded);

        $bindings = PostgresFactory::bindings($catalog, $pooledRuntimeRoute, $anchor, $catalogRoutes);
        $resolved2 = $bindings->resolve($receipt2->resourceRef);
        expect($resolved2->access->route['host'])->toBe('pool-secondary.internal')
            ->and($resolved2->access->route['port'])->toBe(6432);

        $verified = $bindings->verify(new BindingVerificationInput($resolved2->expected, $resolved2->access));
        expect($verified)->toBeInstanceOf(VerifiedBinding::class);

        $spoofedRoute = [...$resolved2->access->route, 'host' => 'spoofed-host.internal'];
        expect(fn (): VerifiedBinding => $bindings->verify(new BindingVerificationInput($resolved2->expected, new PhysicalAccess($spoofedRoute))))
            ->toThrow(BindingMismatch::class);
    } finally {
        ($env['cleanup'])();
    }
});
