<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Tenant\Contracts\Verification\BindingVerifier;
use Tenant\Contracts\Verification\FacetAccessFactory;
use Tenant\Contracts\Verification\ManagementBindingVerifier;
use Tenant\Contracts\Verification\RuntimeBindingVerifier;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Exceptions\ResourceQuarantined;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Postgres\Admission;
use Tenant\Postgres\Contracts\Lifecycle\RecoveryAnchor;
use Tenant\Postgres\Data\Binding\ClusterRoute;
use Tenant\Postgres\Data\Binding\ClusterRouteCatalog;
use Tenant\Postgres\Data\Binding\PhysicalAccess;
use Tenant\Postgres\Data\Binding\SignedRouteDescriptor;
use Tenant\Postgres\Exceptions\Provisioning\TemplateIntegrityException;
use Tenant\Postgres\Internal\Binding\PostgresBindingVerifier;
use Tenant\Postgres\Internal\Lifecycle\LifecycleJournal;
use Tenant\Postgres\OperationKey;
use Tenant\Postgres\PhysicalAccessFactory;
use Tenant\Postgres\PostgresFactory;
use Tenant\Postgres\RuntimePostgresBindingVerifier;

it('preserves BindingVerifier::verify(BindingVerificationInput) and separates Runtime vs Management verifiers', function (): void {
    $method = new ReflectionMethod(BindingVerifier::class, 'verify');
    $params = $method->getParameters();

    expect($params)->toHaveCount(1)
        ->and($params[0]->getType()?->__toString())->toBe(BindingVerificationInput::class)
        ->and(is_subclass_of(RuntimeBindingVerifier::class, BindingVerifier::class))->toBeTrue()
        ->and(is_subclass_of(ManagementBindingVerifier::class, BindingVerifier::class))->toBeTrue()
        ->and(is_subclass_of(RuntimePostgresBindingVerifier::class, RuntimeBindingVerifier::class))->toBeTrue()
        ->and(is_subclass_of(PostgresBindingVerifier::class, ManagementBindingVerifier::class))->toBeTrue()
        ->and(is_subclass_of(PhysicalAccessFactory::class, FacetAccessFactory::class))->toBeTrue();
});

it('signs and verifies Ed25519 SignedRouteDescriptor and decouples ClusterRoute endpoints', function (): void {
    $pair = sodium_crypto_sign_keypair();
    $b64Url = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    $publicKey = $b64Url(sodium_crypto_sign_publickey($pair));
    $secretKey = $b64Url(sodium_crypto_sign_secretkey($pair));
    $trustedKeys = ['rt-key-1' => $publicKey];

    $descriptor = SignedRouteDescriptor::sign(
        resourceRef: 'pg:11111111-1111-4111-8111-111111111111',
        incarnation: 'inc:1',
        routeRevision: 'rev:1',
        recoveryGeneration: 'gen:1',
        clusterId: 'cluster-secondary',
        host: 'cell02.pg.internal',
        port: 6432,
        database: 'acc_demo',
        keyId: 'rt-key-1',
        secretKeyBase64Url: $secretKey,
        expiresAt: 2000,
    );

    $descriptor->assertTrusted($trustedKeys, 1500);
    expect($descriptor->matchesRoute(['host' => 'cell02.pg.internal', 'port' => 6432, 'database' => 'acc_demo']))->toBeTrue()
        ->and($descriptor->matchesRoute(['host' => 'cell02.pg.internal', 'port' => 5432, 'database' => 'acc_demo']))->toBeFalse()
        ->and($descriptor->matchesRoute(['host' => 'cell01.pg.internal', 'port' => 6432, 'database' => 'acc_demo']))->toBeFalse();

    $roundTrip = SignedRouteDescriptor::fromArray($descriptor->toArray());
    $roundTrip->assertTrusted($trustedKeys, 1500);

    expect(static fn () => $descriptor->assertTrusted($trustedKeys, 2500))
        ->toThrow(TemplateIntegrityException::class, 'expired')
        ->and(static fn () => $descriptor->assertTrusted(['other' => $publicKey], 1500))
        ->toThrow(TemplateIntegrityException::class, 'not trusted');

    $tampered = SignedRouteDescriptor::fromArray([...$descriptor->toArray(), 'port' => 5432]);
    expect(static fn () => $tampered->assertTrusted($trustedKeys, 1500))
        ->toThrow(TemplateIntegrityException::class, 'signature');

    $catalog = new ClusterRouteCatalog([
        new ClusterRoute(
            'cluster-secondary',
            ['driver' => 'pgsql', 'host' => 'cell02.direct.internal', 'port' => 5432, 'username' => 'mgmt', 'password' => 'secret'],
            ['driver' => 'pgsql', 'host' => 'cell02.pg.internal', 'port' => 6432, 'username' => 'runtime', 'password' => 'secret'],
        ),
    ]);

    $mgmt = $catalog->managementRouteFor('cluster-secondary', 'acc_demo');
    $rt = $catalog->runtimeRouteFor((object) ['cluster_id' => 'cluster-secondary', 'database_name' => 'acc_demo']);
    expect($mgmt['port'])->toBe(5432)
        ->and($mgmt['host'])->toBe('cell02.direct.internal')
        ->and($mgmt['options'][PDO::ATTR_PERSISTENT] ?? null)->toBeFalse()
        ->and($rt['port'])->toBe(6432)
        ->and($rt['host'])->toBe('cell02.pg.internal')
        ->and($rt['options'][PDO::ATTR_PERSISTENT] ?? null)->toBeFalse();
});

it('allows pooled 6432 runtime route vs 5432 catalog and secondary cluster hosts in PostgresFactory::bindings', function (): void {
    $catalog = new Connection(static fn (): never => throw new RuntimeException('No connection expected.'), 'catalog', '', [
        'driver' => 'pgsql',
        'host' => 'cell01.direct.internal',
        'port' => 5432,
        'database' => 'central_catalog',
    ]);
    $anchor = new class implements RecoveryAnchor
    {
        public function generation(): string
        {
            return 'gen-1';
        }

        public function entries(): array
        {
            return [];
        }

        public function remember(string $keyHash, array $original): void {}

        public function advance(string $expectedGeneration): string
        {
            return $expectedGeneration;
        }
    };

    // PR-T2B: pooled 6432 on same host as 5432 catalog passes route freezing.
    $pooledBindings = PostgresFactory::bindings($catalog, static fn (object $row): array => [
        'driver' => 'pgsql',
        'host' => 'cell01.direct.internal',
        'port' => 6432,
        'database' => $row->database_name,
    ], $anchor);

    $verifyInput = new BindingVerificationInput(
        new BindingExpectation('pg:1', 'inc:1', 'rev:1'),
        new PhysicalAccess([
            'driver' => 'pgsql',
            'host' => 'cell01.direct.internal',
            'port' => 6432,
            'database' => 'acc_one',
        ]),
    );
    // Reaches physical verify stage (fails on fake catalog PDO rather than frozenRoute).
    expect(static fn () => $pooledBindings->verify($verifyInput))
        ->toThrow(BindingMismatch::class);

    // PR-T2C: secondary cluster_id host passes route freezing when ClusterRouteCatalog is supplied.
    $clusters = new ClusterRouteCatalog([
        new ClusterRoute(
            'cluster-2',
            ['driver' => 'pgsql', 'host' => 'cell02.direct.internal', 'port' => 5432, 'username' => 'mgmt', 'password' => 'secret'],
            ['driver' => 'pgsql', 'host' => 'cell02.pool.internal', 'port' => 6432, 'username' => 'runtime', 'password' => 'secret'],
        ),
    ]);
    $multiClusterBindings = PostgresFactory::bindings($catalog, static fn (object $row): array => [
        'driver' => 'pgsql',
        'host' => 'cell02.pool.internal',
        'port' => 6432,
        'database' => $row->database_name,
    ], $anchor, $clusters);

    expect(static fn () => $multiClusterBindings->verify($verifyInput))
        ->toThrow(BindingMismatch::class);
});

it('executes zero central queries in RuntimePostgresBindingVerifier and rejects stale claims or tampering', function (): void {
    $pair = sodium_crypto_sign_keypair();
    $b64Url = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    $trustedKeys = ['k1' => $b64Url(sodium_crypto_sign_publickey($pair))];
    $secretKey = $b64Url(sodium_crypto_sign_secretkey($pair));

    $sqlitePdo = new PDO('sqlite::memory:');
    $sqlitePdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $sqlitePdo->exec('CREATE TABLE tenant_binding (protocol text, owner_id text, resource_ref text, incarnation text, recovery_generation text)');
    $sqlitePdo->exec("INSERT INTO tenant_binding VALUES ('tenant.binding/1', 'tenant-postgres', 'pg:res-1', 'inc-1', 'gen-1')");

    $rewrittenPdo = new class($sqlitePdo) extends PDO
    {
        public function __construct(private readonly PDO $inner) {}

        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
        {
            $mapped = str_replace('public.tenant_binding', 'tenant_binding', $query);

            return $this->inner->query($mapped);
        }
    };

    $signed = SignedRouteDescriptor::sign(
        resourceRef: 'pg:res-1',
        incarnation: 'inc-1',
        routeRevision: 'rev-1',
        recoveryGeneration: 'gen-1',
        clusterId: 'cluster-2',
        host: 'cell02.pool.internal',
        port: 6432,
        database: 'acc_demo',
        keyId: 'k1',
        secretKeyBase64Url: $secretKey,
        expiresAt: 2000,
    );

    $route = [
        'driver' => 'pgsql',
        'host' => 'cell02.pool.internal',
        'port' => 6432,
        'database' => 'acc_demo',
        'username' => 'runtime_role',
        'password' => 'secret',
    ];
    $access = (new PhysicalAccessFactory)->fromRoute($route, ['signed_route' => $signed->toArray()]);

    $seenRoute = null;
    $verifier = PostgresFactory::runtimeVerifier(
        trustedKeys: $trustedKeys,
        connector: static function (array $connRoute) use (&$seenRoute, $rewrittenPdo): PDO {
            $seenRoute = $connRoute;

            return $rewrittenPdo;
        },
        clock: static fn (): int => 1500,
        expectedRecoveryGeneration: static fn (): string => 'gen-1',
    );

    $verified = $verifier->verify(new BindingVerificationInput(
        new BindingExpectation('pg:res-1', 'inc-1', 'rev-1'),
        $access,
    ));

    expect($verified->ownerId)->toBe('tenant-postgres')
        ->and($verified->recoveryGeneration)->toBe('gen-1')
        ->and($seenRoute['options'][PDO::ATTR_PERSISTENT] ?? null)->toBeFalse();

    expect(static fn () => $verifier->verify(new BindingVerificationInput(
        new BindingExpectation('pg:res-1', 'inc-stale', 'rev-1'),
        $access,
    )))->toThrow(BindingMismatch::class);

    expect(static fn () => $verifier->verify(new BindingVerificationInput(
        new BindingExpectation('pg:res-1', 'inc-1', 'rev-stale'),
        $access,
    )))->toThrow(BindingMismatch::class);

    $mismatchGenVerifier = PostgresFactory::runtimeVerifier(
        trustedKeys: $trustedKeys,
        connector: static fn (array $connRoute): PDO => $rewrittenPdo,
        clock: static fn (): int => 1500,
        expectedRecoveryGeneration: 'gen-2',
    );
    expect(static fn () => $mismatchGenVerifier->verify(new BindingVerificationInput(
        new BindingExpectation('pg:res-1', 'inc-1', 'rev-1'),
        $access,
    )))->toThrow(BindingMismatch::class);

    $missingSignedRoute = (new PhysicalAccessFactory)->fromRoute($route);
    expect(static fn () => $verifier->verify(new BindingVerificationInput(
        new BindingExpectation('pg:res-1', 'inc-1', 'rev-1'),
        $missingSignedRoute,
    )))->toThrow(BindingMismatch::class);
});

it('refuses dropUnactivated when pg_prepared_xacts, pg_replication_slots, or pg_subscription are non-empty before issuing DROP', function (string $blockingCatalog): void {
    $sqlite = new PDO('sqlite::memory:');
    $sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $afterDropReached = false;

    $conn = new class($sqlite, $blockingCatalog) extends SQLiteConnection
    {
        private bool $fenceHeld = false;

        public function __construct(PDO $pdo, private readonly string $blockingCatalog)
        {
            parent::__construct($pdo, ':memory:', '', ['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'central_db']);
        }

        public function selectOne($query, $bindings = [], $useReadPdo = true)
        {
            if (str_contains($query, 'FROM pg_locks')) {
                return (object) ['held' => $this->fenceHeld];
            }
            if (str_contains($query, 'pg_backend_pid()')) {
                return (object) ['pid' => 4242];
            }
            if (str_contains($query, 'pg_try_advisory_lock')) {
                $this->fenceHeld = true;

                return (object) ['locked' => true];
            }
            if (str_contains($query, 'FROM pg_catalog.pg_database')) {
                return (object) ['oid' => '16401', 'datistemplate' => false];
            }
            if (str_contains($query, 'current_database()')) {
                return (object) ['name' => 'central_db'];
            }
            if (str_contains($query, 'pg_catalog.pg_prepared_xacts')) {
                return $this->blockingCatalog === 'pg_prepared_xacts' ? (object) ['present' => 1] : null;
            }
            if (str_contains($query, 'pg_catalog.pg_replication_slots')) {
                return $this->blockingCatalog === 'pg_replication_slots' ? (object) ['present' => 1] : null;
            }
            if (str_contains($query, 'pg_catalog.pg_subscription')) {
                return $this->blockingCatalog === 'pg_subscription' ? (object) ['present' => 1] : null;
            }

            return parent::selectOne($query, $bindings, $useReadPdo);
        }

        public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
        {
            if (str_contains($query, 'pg_advisory_unlock')) {
                $this->fenceHeld = false;

                return [(object) ['pg_advisory_unlock' => true]];
            }

            return parent::select($query, $bindings, $useReadPdo, $fetchUsing);
        }
    };

    $schema = $conn->getSchemaBuilder();
    $schema->create('tenant_pg_resources', static function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('cluster_id');
        $table->integer('template_version');
        $table->string('status');
        $table->string('deleted_at')->nullable();
        $table->string('signup_key')->nullable();
        $table->string('resource_ref')->unique();
        $table->string('incarnation');
        $table->string('database_name')->unique();
        $table->string('route_revision');
        $table->string('recovery_generation');
        $table->boolean('capacity_released')->default(false);
    });
    $schema->create('tenant_pg_provision_attempts', static function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('key_hash')->unique();
        $table->string('key_namespace');
        $table->string('operation_key');
        $table->string('resource_ref');
        $table->string('incarnation');
        $table->string('cluster_id');
        $table->string('database_name');
        $table->string('status');
    });
    $schema->create('tenant_pg_operations', static function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('resource_id');
        $table->string('resource_ref');
        $table->string('incarnation');
    });
    $schema->create('tenant_pg_lifecycle_operations', static function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('key_hash')->unique();
        $table->string('key_namespace');
        $table->string('operation_key');
        $table->string('input_digest');
        $table->string('intent_digest');
        $table->string('kind');
        $table->string('purpose_ref');
        $table->string('resource_ref');
        $table->string('incarnation');
        $table->string('cluster_id');
        $table->string('database_name');
        $table->string('route_revision');
        $table->string('recovery_generation');
        $table->string('status');
        $table->integer('attempt_generation');
        $table->integer('receipt_version');
        $table->string('observed_effect');
        $table->boolean('cancel_requested')->default(false);
        $table->string('export_id')->nullable();
        $table->string('export_ref')->nullable();
        $table->string('destination_ref')->nullable();
        $table->string('retention_ref')->nullable();
        $table->string('manifest')->nullable();
        $table->integer('backend_pid')->nullable();
        $table->string('backend_start')->nullable();
        $table->string('database_oid')->nullable();
    });

    $claimKey = new OperationKey('signup', 'saga-1');
    $conn->table('tenant_pg_resources')->insert([
        'id' => 'res-row-1',
        'cluster_id' => 'cluster-1',
        'template_version' => 1,
        'status' => 'provisioning',
        'deleted_at' => null,
        'signup_key' => $claimKey->storageKey(),
        'resource_ref' => 'pg:res-row-1',
        'incarnation' => 'inc-1',
        'database_name' => 'acc_unactivated',
        'route_revision' => '1',
        'recovery_generation' => 'gen-1',
        'capacity_released' => false,
    ]);
    $conn->table('tenant_pg_provision_attempts')->insert([
        'id' => 'prov-1',
        'key_hash' => $claimKey->storageKey(),
        'key_namespace' => $claimKey->namespace,
        'operation_key' => $claimKey->key,
        'resource_ref' => 'pg:res-row-1',
        'incarnation' => 'inc-1',
        'cluster_id' => 'cluster-1',
        'database_name' => 'acc_unactivated',
        'status' => 'running',
    ]);

    $journal = new LifecycleJournal(
        $conn,
        static function (object $row): void {},
        checkpoint: static function (string $point) use (&$afterDropReached): void {
            if ($point === 'after-drop-unactivated') {
                $afterDropReached = true;
            }
        },
    );
    $admission = new Admission(static fn (string $purpose, string $target): bool => $target === 'pg:res-row-1');

    expect(static fn () => $journal->dropUnactivated('pg:res-row-1', 'inc-1', $claimKey, $admission, '16401'))
        ->toThrow(ResourceQuarantined::class)
        ->and($afterDropReached)->toBeFalse();
})->with([
    'pg_prepared_xacts',
    'pg_replication_slots',
    'pg_subscription',
]);
