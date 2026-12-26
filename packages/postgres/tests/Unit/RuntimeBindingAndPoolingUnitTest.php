<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\SQLiteConnection;
use Tenant\Contracts\Verification\BindingVerifier;
use Tenant\Contracts\Verification\FacetAccessFactory;
use Tenant\Contracts\Verification\ManagementBindingVerifier;
use Tenant\Contracts\Verification\RuntimeBindingVerifier;
use Tenant\Contracts\Verification\RuntimeConnectionVerifier;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Postgres\Admission;
use Tenant\Postgres\ArchiveManifest;
use Tenant\Postgres\Contracts\Lifecycle\RecoveryAnchor;
use Tenant\Postgres\Contracts\Provisioning\ResourceBindings;
use Tenant\Postgres\Data\Binding\ClusterRoute;
use Tenant\Postgres\Data\Binding\ClusterRouteCatalog;
use Tenant\Postgres\Data\Binding\PhysicalAccess;
use Tenant\Postgres\Data\Binding\SignedRouteDescriptor;
use Tenant\Postgres\Data\Provisioning\ResourceSnapshot;
use Tenant\Postgres\Data\Provisioning\TemplateTrust;
use Tenant\Postgres\Enums\ObservedEffect;
use Tenant\Postgres\Enums\OperationStatus;
use Tenant\Postgres\Exceptions\OperationUnknown;
use Tenant\Postgres\Exceptions\Provisioning\TemplateIntegrityException;
use Tenant\Postgres\Exceptions\ResourceQuarantined;
use Tenant\Postgres\ExportRef;
use Tenant\Postgres\Internal\Binding\PostgresBindingVerifier;
use Tenant\Postgres\Internal\Claim\ProvisionJournal;
use Tenant\Postgres\Internal\Crypto\Base64Url;
use Tenant\Postgres\Internal\Database\PostgresRoute;
use Tenant\Postgres\Internal\Database\SchemaCatalogueSerializer;
use Tenant\Postgres\Internal\Database\TemplateClonePostgreSQLManager;
use Tenant\Postgres\Internal\Database\TemplateIntegrityLock;
use Tenant\Postgres\Internal\Database\TemplateIntegrityVerifier;
use Tenant\Postgres\Internal\Lifecycle\CatalogPayloadDecoder;
use Tenant\Postgres\Internal\Lifecycle\LifecycleJournal;
use Tenant\Postgres\OperationKey;
use Tenant\Postgres\OperationReceipt;
use Tenant\Postgres\OperationRef;
use Tenant\Postgres\PhysicalAccessFactory;
use Tenant\Postgres\PostgresFactory;
use Tenant\Postgres\RecoveryOperator;
use Tenant\Postgres\RuntimePostgresBindingVerifier;

it('preserves BindingVerifier::verify(BindingVerificationInput) and separates Runtime vs Management verifiers', function (): void {
    $method = new ReflectionMethod(BindingVerifier::class, 'verify');
    $params = $method->getParameters();

    expect($params)->toHaveCount(1)
        ->and($params[0]->getType()?->__toString())->toBe(BindingVerificationInput::class)
        ->and(is_subclass_of(RuntimeBindingVerifier::class, BindingVerifier::class))->toBeTrue()
        ->and(is_subclass_of(RuntimeConnectionVerifier::class, RuntimeBindingVerifier::class))->toBeTrue()
        ->and(is_subclass_of(ManagementBindingVerifier::class, BindingVerifier::class))->toBeTrue()
        ->and(is_subclass_of(ResourceBindings::class, ManagementBindingVerifier::class))->toBeTrue()
        ->and(is_subclass_of(RuntimePostgresBindingVerifier::class, RuntimeConnectionVerifier::class))->toBeTrue()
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
        ->and($descriptor->matchesRoute(['host' => 'cell02.pg.internal', 'port' => '6432invalid', 'database' => 'acc_demo']))->toBeFalse()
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
    expect(static fn (): VerifiedBinding => $pooledBindings->verify($verifyInput))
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

    expect(static fn (): VerifiedBinding => $multiClusterBindings->verify($verifyInput))
        ->toThrow(BindingMismatch::class);
});

it('executes zero central queries in RuntimePostgresBindingVerifier and rejects stale claims, privileged roles, or tampering', function (): void {
    $pair = sodium_crypto_sign_keypair();
    $b64Url = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    $trustedKeys = ['k1' => $b64Url(sodium_crypto_sign_publickey($pair))];
    $secretKey = $b64Url(sodium_crypto_sign_secretkey($pair));

    $sqlitePdo = new PDO('sqlite::memory:');
    $sqlitePdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $sqlitePdo->exec('CREATE TABLE tenant_binding (protocol text, owner_id text, resource_ref text, incarnation text, recovery_generation text)');
    $sqlitePdo->exec("INSERT INTO tenant_binding VALUES ('tenant.binding/1', 'tenant-postgres', 'pg:res-1', 'inc-1', 'gen-1')");

    $makeBoolStmt = static fn (string $column, bool $value): PDOStatement => new class($column, $value) extends PDOStatement
    {
        public function __construct(private readonly string $column, private readonly bool $value) {}

        public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
        {
            return [$this->column => $this->value];
        }
    };

    $makeMockPgPdo = (static fn (
        PDO $sqlitePdo,
        bool $privileged = false,
        bool $writable = false,
        string $firstSchema = 'pg_catalog',
        string $searchPath = '"public", "pg_temp"',
        string $database = 'acc_demo',
        bool $ordinaryTable = true,
        bool $persistent = false,
    ): PDO => new class($sqlitePdo, $privileged, $writable, $firstSchema, $searchPath, $database, $ordinaryTable, $persistent, $makeBoolStmt) extends PDO
    {
        /** @var list<string> */
        public array $executed = [];

        /** @param Closure(string, bool): PDOStatement $makeBoolStmt */
        public function __construct(
            private readonly PDO $inner,
            private readonly bool $privileged,
            private readonly bool $writable,
            private readonly string $firstSchema,
            private readonly string $searchPath,
            private readonly string $database,
            private readonly bool $ordinaryTable,
            private readonly bool $persistent,
            private readonly Closure $makeBoolStmt,
        ) {
            parent::__construct('sqlite::memory:');
        }

        public function getAttribute(int $attribute): mixed
        {
            return match ($attribute) {
                PDO::ATTR_DRIVER_NAME => 'pgsql',
                PDO::ATTR_PERSISTENT => $this->persistent,
                default => $this->inner->getAttribute($attribute),
            };
        }

        public function exec(string $statement): int|false
        {
            $this->executed[] = $statement;

            return 0;
        }

        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
        {
            if (str_contains($query, 'pg_catalog.current_schemas')) {
                return new class($this->firstSchema, $this->searchPath) extends PDOStatement
                {
                    public function __construct(private readonly string $firstSchema, private readonly string $searchPath) {}

                    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
                    {
                        return ['first_schema' => $this->firstSchema, 'search_path' => $this->searchPath];
                    }
                };
            }
            if (str_contains($query, 'pg_catalog.current_database() AS db_name')) {
                return new class($this->database) extends PDOStatement
                {
                    public function __construct(private readonly string $database) {}

                    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
                    {
                        return ['db_name' => $this->database];
                    }
                };
            }
            if (str_contains($query, 'AS privileged')) {
                return ($this->makeBoolStmt)('privileged', $this->privileged);
            }
            if (str_contains($query, 'AS writable')) {
                return ($this->makeBoolStmt)('writable', $this->writable);
            }
            if (str_contains($query, 'AS ordinary_table')) {
                return ($this->makeBoolStmt)('ordinary_table', $this->ordinaryTable);
            }

            $mapped = str_replace(['FROM ONLY public.tenant_binding', 'public.tenant_binding'], ['FROM tenant_binding', 'tenant_binding'], $query);

            return $this->inner->query($mapped);
        }
    });

    $rewrittenPdo = $makeMockPgPdo($sqlitePdo);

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
        'port' => '6432',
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
        ->and($seenRoute['port'] ?? null)->toBe(6432)
        ->and($seenRoute['options'][PDO::ATTR_PERSISTENT] ?? null)->toBeFalse()
        ->and($rewrittenPdo->executed)->toBe(['SET search_path TO "public", "pg_temp"', 'RESET search_path']);

    // Direct admitted-connection verification runs against the provided PDO without clobbering search_path.
    $admittedPdo = $makeMockPgPdo($sqlitePdo);
    $admittedVerified = $verifier->verifyConnection(new BindingVerificationInput(
        new BindingExpectation('pg:res-1', 'inc-1', 'rev-1'),
        $access,
    ), $admittedPdo);
    expect($admittedVerified->ownerId)->toBe('tenant-postgres')
        ->and($admittedPdo->executed)->toBe([]);

    // Reject privileged/writable roles, pg_temp first, and persistent PDO on runtime verification.
    foreach ([
        'privileged' => $makeMockPgPdo($sqlitePdo, privileged: true),
        'writable' => $makeMockPgPdo($sqlitePdo, writable: true),
        'persistent' => $makeMockPgPdo($sqlitePdo, persistent: true),
    ] as $badPdo) {
        $badVerifier = PostgresFactory::runtimeVerifier(
            trustedKeys: $trustedKeys,
            connector: static fn (array $connRoute): PDO => $badPdo,
            clock: static fn (): int => 1500,
            expectedRecoveryGeneration: 'gen-1',
        );
        expect(static fn (): VerifiedBinding => $badVerifier->verify(new BindingVerificationInput(
            new BindingExpectation('pg:res-1', 'inc-1', 'rev-1'),
            $access,
        )))->toThrow(BindingMismatch::class)
            ->and(static fn (): VerifiedBinding => $verifier->verifyConnection(new BindingVerificationInput(
                new BindingExpectation('pg:res-1', 'inc-1', 'rev-1'),
                $access,
            ), $badPdo))->toThrow(BindingMismatch::class);
    }

    $pgTempFirstPdo = $makeMockPgPdo($sqlitePdo, firstSchema: 'pg_temp_7');
    expect(static fn (): VerifiedBinding => $verifier->verifyConnection(new BindingVerificationInput(
        new BindingExpectation('pg:res-1', 'inc-1', 'rev-1'),
        $access,
    ), $pgTempFirstPdo))->toThrow(BindingMismatch::class);

    expect(static fn (): VerifiedBinding => $verifier->verify(new BindingVerificationInput(
        new BindingExpectation('pg:res-1', 'inc-stale', 'rev-1'),
        $access,
    )))->toThrow(BindingMismatch::class);

    expect(static fn (): VerifiedBinding => $verifier->verify(new BindingVerificationInput(
        new BindingExpectation('pg:res-1', 'inc-1', 'rev-stale'),
        $access,
    )))->toThrow(BindingMismatch::class);

    $mismatchGenVerifier = PostgresFactory::runtimeVerifier(
        trustedKeys: $trustedKeys,
        connector: static fn (array $connRoute): PDO => $rewrittenPdo,
        clock: static fn (): int => 1500,
        expectedRecoveryGeneration: 'gen-2',
    );
    expect(static fn (): VerifiedBinding => $mismatchGenVerifier->verify(new BindingVerificationInput(
        new BindingExpectation('pg:res-1', 'inc-1', 'rev-1'),
        $access,
    )))->toThrow(BindingMismatch::class);

    $missingSignedRoute = (new PhysicalAccessFactory)->fromRoute($route);
    expect(static fn (): VerifiedBinding => $verifier->verify(new BindingVerificationInput(
        new BindingExpectation('pg:res-1', 'inc-1', 'rev-1'),
        $missingSignedRoute,
    )))->toThrow(BindingMismatch::class);

    $seenRoute = null;
    $badPort = (new PhysicalAccessFactory)->fromRoute([...$route, 'port' => '6432invalid'], ['signed_route' => $signed]);
    expect(static fn (): VerifiedBinding => $verifier->verify(new BindingVerificationInput(
        new BindingExpectation('pg:res-1', 'inc-1', 'rev-1'),
        $badPort,
    )))->toThrow(BindingMismatch::class)
        ->and($seenRoute)->toBeNull();
});

it('checks physical drop blockers and publishes anchorless compensation when absence is observed', function (string $physicalState): void {
    $sqlite = new PDO('sqlite::memory:');
    $sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $afterDropReached = false;

    $conn = new class($sqlite, $physicalState) extends SQLiteConnection
    {
        private bool $fenceHeld = false;

        public function __construct(PDO $pdo, private readonly string $physicalState)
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
                return $this->physicalState === 'absent' ? null : (object) ['oid' => '16401', 'datistemplate' => false];
            }
            if (str_contains($query, 'current_database()')) {
                return (object) ['name' => 'central_db'];
            }
            if (str_contains($query, 'pg_catalog.pg_prepared_xacts')) {
                return $this->physicalState === 'pg_prepared_xacts' ? (object) ['present' => 1] : null;
            }
            if (str_contains($query, 'pg_catalog.pg_replication_slots')) {
                return $this->physicalState === 'pg_replication_slots' ? (object) ['present' => 1] : null;
            }
            if (str_contains($query, 'pg_catalog.pg_subscription')) {
                return $this->physicalState === 'pg_subscription' ? (object) ['present' => 1] : null;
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
        $table->integer('receipt_version');
        $table->string('observed_effect');
        $table->boolean('cancel_requested')->default(false);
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
        'receipt_version' => 1,
        'observed_effect' => 'none',
    ]);

    $admission = new Admission(static fn (string $purpose, string $target): bool => $target === 'pg:res-row-1');
    $journal = new LifecycleJournal(
        $conn,
        static function (object $row): void {},
        checkpoint: static function (string $point, object $op) use (&$afterDropReached, &$journal, $physicalState, $admission): void {
            if ($point === 'after-drop-unactivated') {
                $afterDropReached = true;
            }
            if ($point === 'before-drop-unactivated' && $physicalState === 'absent') {
                $journal->cancel(new OperationRef($op->key_namespace, $op->id, $op->resource_ref, $op->incarnation), $admission);
            }
        },
    );

    if ($physicalState === 'absent') {
        $schema->create('tenant_pg_clusters', static function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->integer('database_count');
        });
        $conn->table('tenant_pg_clusters')->insert(['id' => 'cluster-1', 'database_count' => 1]);
        $schema->create('tenant_pg_lifecycle_outbox', static function (Blueprint $table): void {
            $table->string('operation_id')->primary();
            $table->string('resource_ref');
            $table->string('incarnation');
            $table->string('effect');
            $table->integer('receipt_version');
        });

        $receipt = $journal->dropUnactivated('pg:res-row-1', 'inc-1', $claimKey, $admission);
        $ref = new OperationRef($claimKey->namespace, $receipt->operationId, $receipt->resourceRef, $receipt->incarnation);
        expect($receipt->status)->toBe(OperationStatus::Cancelled)
            ->and($receipt->observedEffect)->toBe(ObservedEffect::Dropped)
            ->and($journal->query($ref, $admission))->toEqual($receipt)
            ->and($journal->dropUnactivated('pg:res-row-1', 'inc-1', $claimKey, $admission))->toEqual($receipt)
            ->and($conn->table('tenant_pg_clusters')->value('database_count'))->toBe(0)
            ->and($afterDropReached)->toBeFalse();

        return;
    }

    expect(static fn (): OperationReceipt => $journal->dropUnactivated('pg:res-row-1', 'inc-1', $claimKey, $admission, '16401'))
        ->toThrow(ResourceQuarantined::class)
        ->and($afterDropReached)->toBeFalse();
})->with([
    'pg_prepared_xacts',
    'pg_replication_slots',
    'pg_subscription',
    'absent',
]);

it('resolves management port independently (5432 default vs 6432 runtime) in PostgresBindingVerifier', function (): void {
    $sqlite = new PDO('sqlite::memory:');
    $sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $conn = new SQLiteConnection($sqlite, ':memory:', '', ['driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => '15432', 'database' => 'central']);

    $schema = $conn->getSchemaBuilder();
    $schema->create('tenant_pg_resources', static function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('cluster_id');
        $table->integer('template_version');
        $table->string('status');
        $table->string('deleted_at')->nullable();
        $table->string('resource_ref')->unique();
        $table->string('incarnation');
        $table->string('database_name')->unique();
        $table->string('route_revision');
        $table->string('recovery_generation');
    });
    $conn->table('tenant_pg_resources')->insert([
        'id' => 'r1',
        'cluster_id' => 'cluster-2',
        'template_version' => 1,
        'status' => 'ready',
        'deleted_at' => null,
        'resource_ref' => 'pg:r1',
        'incarnation' => 'inc-1',
        'database_name' => 'acc_cluster2',
        'route_revision' => 'rev-1',
        'recovery_generation' => 'gen-1',
    ]);

    $clusters = new ClusterRouteCatalog([
        new ClusterRoute(
            clusterId: 'cluster-2',
            managementRoute: [
                'driver' => 'pgsql',
                'host' => 'mgmt-c2.internal',
                // Intentionally omit 'port' to verify 5432 default is resolved independently of runtime's 6432.
                'username' => 'mgmt_user',
                'password' => 'secret',
            ],
            runtimeRoute: [
                'driver' => 'pgsql',
                'host' => 'pool-c2.internal',
                'port' => 6432,
                'sslmode' => 'verify-full',
                'username' => 'runtime_user',
                'password' => 'secret',
            ],
        ),
    ]);

    $runtimeRoute = [
        'driver' => 'pgsql',
        'host' => 'pool-c2.internal',
        'port' => 6432,
        'sslmode' => 'verify-full',
        'database' => 'acc_cluster2',
        'username' => 'runtime_user',
        'password' => 'secret',
    ];

    $bindingSqlite = new PDO('sqlite::memory:');
    $bindingSqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $bindingSqlite->exec('CREATE TABLE tenant_binding (protocol text, owner_id text, resource_ref text, incarnation text, recovery_generation text)');
    $bindingSqlite->exec("INSERT INTO tenant_binding VALUES ('tenant.binding/1', 'tenant-postgres', 'pg:r1', 'inc-1', 'gen-1')");

    $mockPgPdo = new class($bindingSqlite) extends PDO
    {
        /** @var list<string> */
        public array $executed = [];

        public function __construct(private readonly PDO $inner)
        {
            parent::__construct('sqlite::memory:');
        }

        public function exec(string $statement): int|false
        {
            $this->executed[] = $statement;

            return 0;
        }

        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
        {
            if (str_contains($query, 'AS privileged') || str_contains($query, 'AS writable') || str_contains($query, 'AS ordinary_table')) {
                $col = str_contains($query, 'AS privileged')
                    ? 'privileged'
                    : (str_contains($query, 'AS writable') ? 'writable' : 'ordinary_table');
                $val = $col === 'ordinary_table';

                return new class($col, $val) extends PDOStatement
                {
                    public function __construct(private readonly string $col, private readonly bool $val) {}

                    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed
                    {
                        return [$this->col => $this->val];
                    }
                };
            }

            return $this->inner->query(str_replace(['FROM ONLY public.tenant_binding', 'public.tenant_binding'], ['FROM tenant_binding', 'tenant_binding'], $query));
        }
    };

    $capturedConnectRoute = null;
    $verifier = new PostgresBindingVerifier(
        catalog: $conn,
        routeFor: static fn (object $row): array => $runtimeRoute,
        clusters: $clusters,
        connector: static function (array $route) use (&$capturedConnectRoute, $mockPgPdo): PDO {
            $capturedConnectRoute = $route;

            return $mockPgPdo;
        },
    );

    $verified = $verifier->verify(new BindingVerificationInput(
        new BindingExpectation('pg:r1', 'inc-1', 'rev-1'),
        new PhysicalAccess($runtimeRoute),
    ));

    expect($verified->ownerId)->toBe('tenant-postgres')
        ->and($capturedConnectRoute)->toBeArray()
        ->and($capturedConnectRoute['host'] ?? null)->toBe('mgmt-c2.internal')
        ->and($capturedConnectRoute['port'] ?? null)->toBe(5432)
        ->and(array_key_exists('sslmode', $capturedConnectRoute))->toBeFalse()
        ->and($mockPgPdo->executed)->toBe(['SET search_path TO "public", "pg_temp"', 'RESET search_path']);

    $sameHostRoute = [...$runtimeRoute, 'host' => '127.0.0.1'];
    $catalogPortVerifier = new PostgresBindingVerifier(
        catalog: $conn,
        routeFor: static fn (): array => $sameHostRoute,
        connector: static function (array $route) use (&$capturedConnectRoute, $mockPgPdo): PDO {
            $capturedConnectRoute = $route;

            return $mockPgPdo;
        },
    );
    $catalogPortVerifier->verify(new BindingVerificationInput(new BindingExpectation('pg:r1', 'inc-1', 'rev-1'), new PhysicalAccess($sameHostRoute)));
    expect($capturedConnectRoute['port'] ?? null)->toBe(15432);
});

it('fences the target DDL session in TemplateClonePostgreSQLManager when using a cluster management route', function (string $targetHost, string $targetDb): void {
    $catalogSqlite = new PDO('sqlite::memory:');
    $catalogSqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $targetSqlite = new PDO('sqlite::memory:');
    $targetSqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $templateUuid = '12121212-1212-4212-8212-121212121212';
    $clusterUuid = '11111111-1111-4111-8111-111111111111';

    $makePgMock = static function (PDO $sqlite, array $config, bool $loseLockAfterAcquire = false) use (&$trace): Connection {
        return new class($sqlite, $config, $loseLockAfterAcquire, $trace) extends SQLiteConnection
        {
            /** @var array<string, bool> */
            public array $locks = [];

            public int $execCount = 0;

            public bool $otherTargetActive = false;

            private ?PDO $wrappedPdo = null;

            /** @param array<string, mixed> $config
             *  @param list<string> $trace */
            public function __construct(
                PDO $pdo,
                array $config,
                private readonly bool $loseLockAfterAcquire,
                public array &$trace,
            ) {
                parent::__construct($pdo, ':memory:', '', $config);
            }

            public function getPdo(): PDO
            {
                if ($this->wrappedPdo !== null) {
                    return $this->wrappedPdo;
                }

                $outer = $this;
                $innerPdo = parent::getPdo();

                return $this->wrappedPdo = new class($outer, $innerPdo) extends PDO
                {
                    public function __construct(private readonly object $conn, private readonly PDO $inner)
                    {
                        parent::__construct('sqlite::memory:');
                    }

                    public function prepare(string $query, array $options = []): PDOStatement|false
                    {
                        return $this->inner->prepare($query, $options);
                    }

                    public function beginTransaction(): bool
                    {
                        return $this->inner->beginTransaction();
                    }

                    public function commit(): bool
                    {
                        return $this->inner->commit();
                    }

                    public function rollBack(): bool
                    {
                        return $this->inner->rollBack();
                    }

                    public function exec(string $statement): int|false
                    {
                        if (str_starts_with($statement, 'CREATE DATABASE')) {
                            $this->conn->execCount++;
                            $this->conn->trace[] = 'exec:'.$statement;

                            return 0;
                        }

                        return $this->inner->exec($statement);
                    }

                    public function inTransaction(): bool
                    {
                        return $this->inner->inTransaction();
                    }
                };
            }

            public function selectOne($query, $bindings = [], $useReadPdo = true)
            {
                if (str_contains($query, 'pid <> pg_backend_pid()')) {
                    return (object) ['held' => $this->otherTargetActive];
                }
                if (str_contains($query, 'FROM pg_locks')) {
                    $key = (string) ($bindings[0] ?? '');

                    return (object) ['held' => ($this->locks[$key] ?? false) && ! $this->loseLockAfterAcquire];
                }
                if (str_contains($query, 'pg_backend_pid()')) {
                    return (object) ['pid' => $this->getConfig('host') === 'cell01' ? 101 : 202];
                }
                if (str_contains($query, 'pg_try_advisory_lock')) {
                    $key = (string) ($bindings[0] ?? '');
                    $this->locks[$key] = true;
                    $this->trace[] = $this->getConfig('host').':try_lock:'.$key;

                    return (object) ['locked' => true];
                }
                if (str_contains($query, 'FROM pg_database')) {
                    return null;
                }

                return parent::selectOne($query, $bindings, $useReadPdo);
            }

            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = [])
            {
                if (str_contains($query, 'pg_advisory_xact_lock(')) {
                    return [(object) ['pg_advisory_xact_lock' => '']];
                }
                if (str_contains($query, 'pg_advisory_lock(')) {
                    $key = (string) ($bindings[0] ?? '');
                    $this->locks[$key] = true;
                    $this->trace[] = $this->getConfig('host').':lock:'.$key;

                    return [(object) ['pg_advisory_lock' => '']];
                }
                if (str_contains($query, 'pg_advisory_unlock(')) {
                    $key = (string) ($bindings[0] ?? '');
                    $this->locks[$key] = false;
                    $this->trace[] = $this->getConfig('host').':unlock:'.$key;

                    return [(object) ['pg_advisory_unlock' => true]];
                }

                return parent::select($query, $bindings, $useReadPdo, $fetchUsing);
            }
        };
    };

    $trace = [];
    $catalog = $makePgMock($catalogSqlite, ['driver' => 'pgsql', 'host' => 'cell01', 'port' => 5432, 'database' => 'central']);
    $schema = $catalog->getSchemaBuilder();
    $schema->create('tenant_pg_templates', static function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->integer('version');
        $table->string('status');
        $table->string('db_name');
        $table->string('schema_hash');
    });
    $schema->create('tenant_pg_clusters', static function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('status');
        $table->integer('template_version');
    });

    $serializer = new SchemaCatalogueSerializer;
    $tplDbConn = new class(new PDO('sqlite::memory:')) extends SQLiteConnection
    {
        /** @var list<string> */
        public array $statements = [];

        public function statement($query, $bindings = []): bool
        {
            $this->statements[] = $query;

            return true;
        }

        public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
        {
            return [];
        }
    };
    $schemaHash = $serializer->hash($tplDbConn);
    $pair = sodium_crypto_sign_keypair();
    $encode = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    $payload = ['template_id' => $templateUuid, 'template_version' => 1, 'canonical_schema_sha256' => $schemaHash];
    $encoded = $serializer->encode($payload);
    $signature = $encode(sodium_crypto_sign_detached("tenant-template-manifest/v1\0".$encoded, sodium_crypto_sign_secretkey($pair)));
    $trust = new TemplateTrust(
        [$templateUuid => ['payload' => $payload, 'signature' => $signature, 'trusted_key_id' => 'k1']],
        ['k1' => $encode(sodium_crypto_sign_publickey($pair))],
    );
    $catalog->table('tenant_pg_templates')->insert([
        'id' => $templateUuid,
        'version' => 1,
        'status' => 'ready',
        'db_name' => 'tpl_gold',
        'schema_hash' => $schemaHash,
    ]);
    $catalog->table('tenant_pg_clusters')->insert([
        'id' => $clusterUuid,
        'status' => 'active',
        'template_version' => 1,
    ]);

    $resolver = new class($catalog) implements ConnectionResolverInterface
    {
        public function __construct(private readonly Connection $catalog) {}

        public function connection($name = null): Connection
        {
            return $this->catalog;
        }

        public function getDefaultConnection(): string
        {
            return 'pgsql';
        }

        public function setDefaultConnection($name): void {}
    };

    $connFactory = new class($tplDbConn) extends ConnectionFactory
    {
        public function __construct(private readonly Connection $tplDb)
        {
            parent::__construct(new Container);
        }

        public function make(array $config, $name = null): Connection
        {
            return $this->tplDb;
        }
    };

    $integrity = new TemplateIntegrityVerifier('pgsql', $serializer, new TemplateIntegrityLock, $trust, $resolver, $connFactory);
    $snapshot = new ResourceSnapshot('pg:1', 'inc:1', 1, $clusterUuid, 'acc_target_1');

    $targetRoute = ['driver' => 'pgsql', 'host' => $targetHost, 'port' => 5432, 'database' => $targetDb, 'username' => 'mgmt', 'password' => 'secret'];
    $targetHealthy = $makePgMock($targetSqlite, $targetRoute);
    $cloner = new TemplateClonePostgreSQLManager(
        $catalog,
        $integrity,
        static function (): void {},
        static function (): void {},
        static function (): void {},
        $targetRoute,
        static fn (): Connection => $targetHealthy,
    );
    $physicalKey = $targetHost === 'cell01' ? 'tenant:physical-target:acc_target_1' : 'tenant:physical:acc_target_1';
    expect($cloner->createOrVerify($snapshot, 'tpl_gold'))->toBeTrue()
        ->and($trace)->toContain($targetHost.':try_lock:'.$physicalKey)
        ->and($trace)->toContain($targetHost.':try_lock:tenant-template-target:'.$templateUuid)
        ->and($trace)->toContain($targetHost.':unlock:tenant-template-target:'.$templateUuid)
        ->and($trace)->toContain($targetHost.':unlock:'.$physicalKey);

    $catalog->otherTargetActive = true;
    expect(static fn () => $catalog->transaction(static fn () => new TemplateIntegrityLock()->acquire($catalog, $templateUuid)))
        ->toThrow(ResourceQuarantined::class);
    $catalog->otherTargetActive = false;

    // Lost target fence prevents CREATE DATABASE with OperationUnknown.
    $targetLostFence = $makePgMock($targetSqlite, $targetRoute, loseLockAfterAcquire: true);
    $clonerLostTarget = new TemplateClonePostgreSQLManager(
        $catalog,
        $integrity,
        static function (): void {},
        static function (): void {},
        static function (): void {},
        $targetRoute,
        static fn (): Connection => $targetLostFence,
    );
    expect(static fn (): bool => $clonerLostTarget->createOrVerify($snapshot, 'tpl_gold'))
        ->toThrow(OperationUnknown::class)
        ->and($targetLostFence->execCount)->toBe(0);
})->with([
    'separate server' => ['cell02', 'postgres'],
    'same server and separate management database' => ['cell01', 'postgres'],
    'same database and separate login' => ['cell01', 'central'],
]);

it('never executes raw SET search_path TO public in management paths', function (): void {
    $srcRoot = dirname(__DIR__, 2).'/src';
    foreach ([
        '/Internal/Binding/PostgresBindingVerifier.php',
        '/Internal/Database/MarkerWriter.php',
        '/RecoveryOperator.php',
    ] as $file) {
        $content = (string) file_get_contents($srcRoot.$file);
        expect($content)->not->toContain('SET search_path TO public')
            ->and($content)->toContain('SchemaSearchPath::default()->apply(');
    }
});

it('merges validated non-persistent PDO options into PhysicalAccessFactory routes while rejecting persistent PDO', function (): void {
    $factory = new PhysicalAccessFactory;
    $route = [
        'driver' => 'pgsql',
        'host' => '127.0.0.1',
        'port' => 5432,
        'database' => 'acc_demo',
        'username' => 'tenant_rt',
        'password' => 'secret',
        'options' => [
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 3,
        ],
    ];

    $access = $factory->fromRoute($route, [
        'options' => [
            PDO::ATTR_TIMEOUT => 10,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ],
    ]);

    expect($access->route['options'])->toBe([
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 10,
        PDO::ATTR_STRINGIFY_FETCHES => false,
        PDO::ATTR_PERSISTENT => false,
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    expect(static fn (): PhysicalAccess => $factory->fromRoute($route, [
        'options' => [PDO::ATTR_PERSISTENT => true],
    ]))->toThrow(InvalidArgumentException::class, 'non-persistent');
});

it('unifies endpoint comparison, base64url coding, and catalog payload decoding', function (): void {
    $left = ['host' => 'db.internal', 'port' => 5432, 'database' => 'central', 'username' => 'mgmt'];
    $right = ['host' => 'db.internal', 'port' => '5432', 'database' => 'postgres', 'username' => 'mgmt'];

    expect(PostgresRoute::sameEndpoint($left, $right))->toBeTrue()
        ->and(PostgresRoute::sameEndpoint($left, $right, matchDatabase: true))->toBeFalse()
        ->and(PostgresRoute::sameEndpoint($left, [...$right, 'database' => 'central'], matchDatabase: true, matchUsername: true))->toBeTrue()
        ->and(PostgresRoute::sameEndpoint($left, [...$left, 'port' => 6432]))->toBeFalse();

    $encoded = Base64Url::encode("\x00\xff\xfehello");
    expect(Base64Url::decode($encoded))->toBe("\x00\xff\xfehello")
        ->and(static fn (): string => Base64Url::decode('***invalid***'))
        ->toThrow(TemplateIntegrityException::class);

    $manifest = new ArchiveManifest(
        '11111111-1111-4111-8111-111111111111',
        'op:1',
        'pg:1',
        'inc:1',
        'rev:1',
        'gen:1',
        'archive:local',
        str_repeat('a', 64),
        42,
    );
    expect(CatalogPayloadDecoder::manifest(json_encode(get_object_vars($manifest), JSON_THROW_ON_ERROR)))
        ->toEqual($manifest);

    $exportRef = new ExportRef(
        '11111111-1111-4111-8111-111111111111',
        new OperationRef('acct', 'op:1', 'pg:1', 'inc:1'),
    );
    $encodedRef = json_encode(['exportId' => $exportRef->exportId, 'operation' => get_object_vars($exportRef->operation)], JSON_THROW_ON_ERROR);
    expect(CatalogPayloadDecoder::exportRef($encodedRef))->toEqual($exportRef);
});

it('increments receipt_version monotonically in ProvisionJournal::markUnknown and skips null database_name in RecoveryOperator', function (): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $connection = new SQLiteConnection($pdo, ':memory:');
    $connection->getSchemaBuilder()->create('tenant_pg_provision_attempts', static function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('status');
        $table->integer('attempt_generation');
        $table->integer('receipt_version');
    });
    $connection->getSchemaBuilder()->create('tenant_pg_resources', static function (Blueprint $table): void {
        $table->string('id')->primary();
        $table->string('database_name')->nullable();
    });

    $connection->table('tenant_pg_provision_attempts')->insert([
        'id' => 'att-1',
        'status' => OperationStatus::Running->value,
        'attempt_generation' => 1,
        'receipt_version' => 4,
    ]);
    $connection->table('tenant_pg_resources')->insert([
        ['id' => 'r1', 'database_name' => null],
        ['id' => 'r2', 'database_name' => 'acc_alpha'],
        ['id' => 'r3', 'database_name' => 'acc_beta'],
    ]);

    $journal = new ReflectionClass(ProvisionJournal::class)->newInstanceWithoutConstructor();
    new ReflectionProperty($journal, 'connection')->setValue($journal, $connection);
    $markUnknown = new ReflectionMethod($journal, 'markUnknown');

    // Simulate execute() failure after a concurrent cancel already bumped receipt_version to 4.
    $markUnknown->invoke($journal, 'att-1', 1);
    $afterExecuteFailure = $connection->table('tenant_pg_provision_attempts')->where('id', 'att-1')->first();
    expect($afterExecuteFailure->status)->toBe(OperationStatus::Unknown->value)
        ->and((int) $afterExecuteFailure->receipt_version)->toBe(5);

    // Simulate reconcile() keeping Unknown: receipt_version must still increment monotonically.
    $markUnknown->invoke($journal, 'att-1', null);
    $afterReconcileFailure = $connection->table('tenant_pg_provision_attempts')->where('id', 'att-1')->first();
    expect($afterReconcileFailure->status)->toBe(OperationStatus::Unknown->value)
        ->and((int) $afterReconcileFailure->receipt_version)->toBe(6);

    $operator = new ReflectionClass(RecoveryOperator::class)->newInstanceWithoutConstructor();
    new ReflectionProperty($operator, 'catalog')->setValue($operator, $connection);
    $names = new ReflectionMethod($operator, 'catalogDatabaseNames')->invoke($operator);
    expect($names)->toBe(['acc_alpha', 'acc_beta']);
});
