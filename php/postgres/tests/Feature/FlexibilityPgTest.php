<?php

declare(strict_types=1);

use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Packman\Testkit\Support\Database\SuiteDatabaseConnection;
use Packman\Testkit\Support\Database\TestDatabaseGuard;
use Tenant\Postgres\Admission;
use Tenant\Postgres\ArchiveManifest;
use Tenant\Postgres\Contracts\Binding\ClusterRouteResolver;
use Tenant\Postgres\Contracts\Lifecycle\ArchiveStore;
use Tenant\Postgres\Data\Binding\ClusterRoute;
use Tenant\Postgres\Data\Provisioning\PostgresOwnerOptions;
use Tenant\Postgres\Data\Provisioning\TemplateTrust;
use Tenant\Postgres\DeleteIntent;
use Tenant\Postgres\Enums\CloneStrategy;
use Tenant\Postgres\Enums\ObservedEffect;
use Tenant\Postgres\Enums\OperationStatus;
use Tenant\Postgres\ExportIntent;
use Tenant\Postgres\FileRecoveryAnchor;
use Tenant\Postgres\Internal\Crypto\Base64Url;
use Tenant\Postgres\Internal\Database\DbRow;
use Tenant\Postgres\Internal\Database\PostgresIdentifier;
use Tenant\Postgres\Internal\Database\SchemaCatalogueSerializer;
use Tenant\Postgres\Internal\Database\TemplateManifest;
use Tenant\Postgres\OperationKey;
use Tenant\Postgres\PostgresFactory;
use Tenant\Postgres\ProvisionIntent;
use Tenant\Postgres\Tests\Feature\TenantPostgresTestCase;

uses(TenantPostgresTestCase::class)->group('pg');

beforeEach(function (): void {
    TestDatabaseGuard::assertDestructiveSafe(SuiteDatabaseConnection::pgsqlIdentity());
    DB::connection('pgsql')->statement('DROP SCHEMA IF EXISTS public CASCADE');
    DB::connection('pgsql')->statement('CREATE SCHEMA public');
    DB::purge('pgsql');
    $this->migrateSchemaSets(['axiomasoft/tenant-postgres:tenant-postgres'], 'pgsql');
});

it('pre-warms pending pool with FileCopy, selects least-loaded cluster, uses ClusterRouteResolver and forceDropOnDelete on PG 18', function (): void {
    $catalog = DB::connection('pgsql');
    $identity = SuiteDatabaseConnection::pgsqlIdentity();
    $suffix = bin2hex(random_bytes(5));
    $templateDb = 'tenant_flex_tpl_'.$suffix.'_test';
    $runtimeRole = 'tenant_flex_rt_'.$suffix.'_test';
    $runtimePassword = 'flex-runtime-password';
    $templateId = (string) Str::uuid7();
    $clusterA = '11111111-1111-4111-8111-111111111111';
    $clusterB = '22222222-2222-4222-8222-222222222222';
    $anchorDir = sys_get_temp_dir().'/tenant-flex-anchor-'.bin2hex(random_bytes(6));
    mkdir($anchorDir, 0700);
    $anchorPath = $anchorDir.'/anchor.json';
    $trackedDbs = [$templateDb];
    $idleBlocker = null;

    $templateMarker = [
        'protocol' => 'tenant.binding/1',
        'owner_id' => 'template',
        'resource_ref' => 'template',
        'incarnation' => 'template',
        'recovery_generation' => 'template',
    ];

    try {
        $anchor = FileRecoveryAnchor::create($anchorPath);
        $generation = $anchor->generation();

        $catalog->getPdo()->exec(sprintf(
            'CREATE ROLE %s LOGIN PASSWORD %s',
            PostgresIdentifier::quote($runtimeRole),
            $catalog->getPdo()->quote($runtimePassword),
        ));
        $catalog->getPdo()->exec('CREATE DATABASE '.PostgresIdentifier::quote($templateDb));

        $tplConfig = DbRow::configMap($catalog);
        $tplConfig['database'] = $templateDb;
        $tplPdo = (new PostgresConnector)->connect($tplConfig);
        try {
            $tplPdo->exec('REVOKE CREATE ON SCHEMA public FROM PUBLIC');
            $tplPdo->exec('CREATE TABLE public.tenant_binding (singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton), protocol text NOT NULL, owner_id text NOT NULL, resource_ref text NOT NULL, incarnation text NOT NULL, recovery_generation text NOT NULL)');
            $stmt = $tplPdo->prepare('INSERT INTO public.tenant_binding (singleton, protocol, owner_id, resource_ref, incarnation, recovery_generation) VALUES (true, ?, ?, ?, ?, ?)');
            $stmt->execute(array_values($templateMarker));
            $stmt = null;
            $tplPdo->exec('REVOKE ALL ON public.tenant_binding FROM PUBLIC');
            $tplPdo->exec('GRANT USAGE ON SCHEMA public TO '.PostgresIdentifier::quote($runtimeRole));
            $tplPdo->exec('GRANT SELECT ON public.tenant_binding TO '.PostgresIdentifier::quote($runtimeRole));
        } finally {
            $stmt = null;
            $tplPdo = null;
        }

        // Compute real schema hash and sign TemplateManifest with Ed25519.
        $factory = new ConnectionFactory($this->app);
        $tplConn = $factory->make($tplConfig, 'tenant-flex-tpl-hash');
        try {
            $schemaHash = (new SchemaCatalogueSerializer)->hash($tplConn);
        } finally {
            $tplConn->disconnect();
        }

        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = Base64Url::encode(sodium_crypto_sign_publickey($keypair));
        $serializer = new SchemaCatalogueSerializer;
        $payload = [
            'template_id' => $templateId,
            'template_version' => 1,
            'canonical_schema_sha256' => $schemaHash,
        ];
        $sig = Base64Url::encode(sodium_crypto_sign_detached(
            "tenant-template-manifest/v1\0".$serializer->encode($payload),
            $secretKey,
        ));
        $manifest = [
            'payload' => $payload,
            'trusted_key_id' => 'flex-k1',
            'signature' => $sig,
        ];
        $manifestHash = TemplateManifest::fromConfig($manifest)->digest($serializer);

        $catalog->table('tenant_pg_control')->insert(['id' => 1, 'recovery_generation' => $generation]);
        $catalog->table('tenant_pg_clusters')->insert([
            ['id' => $clusterA, 'status' => 'active', 'template_version' => 1, 'database_count' => 2, 'capacity' => 5],
            ['id' => $clusterB, 'status' => 'active', 'template_version' => 1, 'database_count' => 0, 'capacity' => 5],
        ]);
        $catalog->table('tenant_pg_templates')->insert([
            'id' => $templateId,
            'version' => 1,
            'db_name' => $templateDb,
            'schema_hash' => $schemaHash,
            'status' => 'ready',
        ]);

        $trust = new TemplateTrust(
            templateIntegrityManifests: [$templateId => $manifest],
            templateIntegrityTrustedKeys: ['flex-k1' => $publicKey],
        );

        $mgmtRoute = DbRow::configMap($catalog);
        $runtimeBase = [
            'driver' => 'pgsql',
            'host' => $identity->host,
            'port' => $identity->port,
            'username' => $runtimeRole,
            'password' => $runtimePassword,
        ];
        $clusterRoutes = [
            $clusterA => new ClusterRoute($clusterA, $mgmtRoute, $runtimeBase),
            $clusterB => new ClusterRoute($clusterB, $mgmtRoute, $runtimeBase),
        ];
        $clusterResolver = new class($clusterRoutes) implements ClusterRouteResolver
        {
            /** @param array<string, ClusterRoute> $routes */
            public function __construct(private array $routes) {}

            public function route(string $clusterId): ClusterRoute
            {
                return $this->routes[$clusterId] ?? throw new InvalidArgumentException('Unknown cluster');
            }

            public function has(string $clusterId): bool
            {
                return isset($this->routes[$clusterId]);
            }
        };

        $memoryArchives = new class implements ArchiveStore
        {
            /** @var array<string, ArchiveManifest> */
            private array $manifests = [];

            public function write(object $resource, string $operationId, string $exportId, string $destinationRef): ArchiveManifest
            {
                $manifest = new ArchiveManifest(
                    $exportId,
                    $operationId,
                    DbRow::str($resource, 'resource_ref'),
                    DbRow::str($resource, 'incarnation'),
                    DbRow::str($resource, 'route_revision'),
                    DbRow::str($resource, 'recovery_generation'),
                    $destinationRef,
                    hash('sha256', $exportId),
                    128,
                );
                $this->manifests[$exportId] = $manifest;

                return $manifest;
            }

            public function verify(ArchiveManifest $manifest): bool
            {
                return isset($this->manifests[$manifest->exportId])
                    && get_object_vars($this->manifests[$manifest->exportId]) === get_object_vars($manifest);
            }

            public function recover(string $exportId): ?ArchiveManifest
            {
                return $this->manifests[$exportId] ?? null;
            }
        };

        $runtimeRouteFor = static fn (object $r): array => [...$runtimeBase, 'database' => DbRow::str($r, 'database_name')];
        $databaseNameFor = static function (string $id) use ($suffix, &$trackedDbs): string {
            $name = 'tenant_flex_'.str_replace('-', '', substr($id, 0, 12)).'_'.$suffix.'_test';
            $trackedDbs[] = $name;

            return $name;
        };

        $owner = PostgresFactory::owner(
            catalog: $catalog,
            connections: DB::getFacadeRoot(),
            trust: $trust,
            runtimeRoute: $runtimeRouteFor,
            databaseNameFor: $databaseNameFor,
            runtimeRole: $runtimeRole,
            templateMarker: $templateMarker,
            archives: $memoryArchives,
            anchor: $anchor,
            retentionPolicy: static fn (): bool => true,
            clusters: $clusterResolver,
            options: new PostgresOwnerOptions(
                cloneStrategy: CloneStrategy::FileCopy,
                maxClaimAttempts: 5,
                connectTimeoutSeconds: 10,
                lockTimeoutMs: 5000,
                statementTimeoutMs: 15000,
                forceDropOnDelete: true,
            ),
        );

        // leastLoadedCluster picks clusterB (0/5 < 2/5), returns null for nonexistent template version, rejects < 1.
        expect($owner->leastLoadedCluster(1))->toBe($clusterB)
            ->and($owner->leastLoadedCluster(99))->toBeNull()
            ->and(fn (): ?string => $owner->leastLoadedCluster(0))->toThrow(InvalidArgumentException::class);

        $admission = new Admission(static fn (): bool => true);

        // Pre-warm one pending database on clusterB using CloneStrategy::FileCopy.
        $fillIntent = new ProvisionIntent('pool:warm:1', $clusterB, $templateId, 1, $manifestHash, ['tier' => 'warm']);
        $fillReceipt = $owner->fillPool($fillIntent, new OperationKey('pool', 'warm-1'), $admission);
        expect($fillReceipt->status)->toBe(OperationStatus::Succeeded)
            ->and($fillReceipt->observedEffect)->toBe(ObservedEffect::Verified);

        $warmRow = $catalog->table('tenant_pg_resources')->where('resource_ref', $fillReceipt->resourceRef)->first();
        expect($warmRow)->not->toBeNull()
            ->and(DbRow::str($warmRow, 'status'))->toBe('pending')
            ->and(DbRow::raw($warmRow, 'signup_key'))->toBeNull()
            ->and(DbRow::str($warmRow, 'cluster_id'))->toBe($clusterB);

        // Claim consumes the pre-warmed pending database with VerifiedPool (no cold clone).
        $claimIntent = new ProvisionIntent('signup:tenant-1', $clusterB, $templateId, 1, $manifestHash, ['plan' => 'pro']);
        $claimReceipt = $owner->claim($claimIntent, new OperationKey('signup', 'tenant-1'), $admission);
        expect($claimReceipt->status)->toBe(OperationStatus::Succeeded)
            ->and($claimReceipt->observedEffect)->toBe(ObservedEffect::VerifiedPool)
            ->and($claimReceipt->resourceRef)->toBe($fillReceipt->resourceRef);

        // Bindings resolve through the custom ClusterRouteResolver.
        $bindings = PostgresFactory::bindings($catalog, $runtimeRouteFor, $anchor, $clusterResolver);
        $resolved = $bindings->resolve($claimReceipt->resourceRef);
        expect($resolved->expected->resourceRef)->toBe($claimReceipt->resourceRef)
            ->and($resolved->recoveryGeneration)->toBe($generation);

        // Export + delete with forceDropOnDelete=true drops the database even with an active idle session attached!
        $exportReceipt = $owner->requestExport(
            new ExportIntent($claimReceipt->resourceRef, $claimReceipt->incarnation, 'archive:flex', 'retention:standard'),
            new OperationKey('lifecycle', 'export-1'),
            $admission,
        );
        expect($exportReceipt->status)->toBe(OperationStatus::Succeeded)
            ->and($exportReceipt->exportRef)->not->toBeNull();

        $targetDbName = DbRow::str($warmRow, 'database_name');
        $idleBlocker = (new PostgresConnector)->connect([...$runtimeBase, 'database' => $targetDbName]);
        expect($idleBlocker->query('SELECT 1')->fetchColumn())->toBe(1);

        $deleteReceipt = $owner->requestDelete(
            new DeleteIntent($claimReceipt->resourceRef, $claimReceipt->incarnation, $exportReceipt->exportRef, 'policy:delete-1'),
            new OperationKey('lifecycle', 'delete-1'),
            $admission,
        );
        expect($deleteReceipt->status)->toBe(OperationStatus::Succeeded)
            ->and($deleteReceipt->observedEffect)->toBe(ObservedEffect::Dropped);

        // Verify the database was actually dropped and clusterB capacity returned to 0.
        expect($catalog->selectOne('SELECT datname FROM pg_database WHERE datname = ?', [$targetDbName]))->toBeNull()
            ->and($catalog->table('tenant_pg_clusters')->where('id', $clusterB)->value('database_count'))->toBe(0);
    } finally {
        $idleBlocker = null;
        foreach (array_unique($trackedDbs) as $db) {
            try {
                $catalog->getPdo()->exec('DROP DATABASE IF EXISTS '.PostgresIdentifier::quote($db).' WITH (FORCE)');
            } catch (Throwable) {
            }
        }
        try {
            $catalog->getPdo()->exec('DROP ROLE IF EXISTS '.PostgresIdentifier::quote($runtimeRole));
        } catch (Throwable) {
        }
        foreach (glob($anchorDir.'/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($anchorDir);
    }
});
