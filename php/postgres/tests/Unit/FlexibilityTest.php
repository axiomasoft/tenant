<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Postgres\Contracts\Binding\ClusterRouteResolver;
use Tenant\Postgres\Contracts\Lifecycle\SnapshotRecoveryAnchor;
use Tenant\Postgres\Data\Binding\ClusterRoute;
use Tenant\Postgres\Data\Binding\ClusterRouteCatalog;
use Tenant\Postgres\Data\Binding\PhysicalAccess;
use Tenant\Postgres\Data\Binding\ResolvedBinding;
use Tenant\Postgres\Data\Binding\SignedRouteDescriptor;
use Tenant\Postgres\Data\Binding\SignedRoutePolicy;
use Tenant\Postgres\Data\Provisioning\PostgresOwnerOptions;
use Tenant\Postgres\Enums\CloneStrategy;
use Tenant\Postgres\Exceptions\Provisioning\TemplateIntegrityException;
use Tenant\Postgres\FileRecoveryAnchor;
use Tenant\Postgres\Internal\Binding\PostgresBindingVerifier;
use Tenant\Postgres\Internal\Crypto\Base64Url;
use Tenant\Postgres\Internal\Database\PostgresRoute;
use Tenant\Postgres\Internal\Recovery\AnchorHistory;
use Tenant\Postgres\PgDumpArchiveStore;
use Tenant\Postgres\PostgresFactory;

it('exposes CloneStrategy enum and validates PostgresOwnerOptions bounds', function (): void {
    expect(CloneStrategy::WalLog->value)->toBe('WAL_LOG')
        ->and(CloneStrategy::FileCopy->value)->toBe('FILE_COPY');

    $defaults = new PostgresOwnerOptions;
    expect($defaults->claim)->toBeNull()
        ->and($defaults->templateIntegrity)->toBeNull()
        ->and($defaults->connectionFactory)->toBeNull()
        ->and($defaults->cloneStrategy)->toBe(CloneStrategy::WalLog)
        ->and($defaults->maxClaimAttempts)->toBe(3)
        ->and($defaults->connectTimeoutSeconds)->toBeNull()
        ->and($defaults->lockTimeoutMs)->toBeNull()
        ->and($defaults->statementTimeoutMs)->toBeNull()
        ->and($defaults->forceDropOnDelete)->toBeFalse();

    $custom = new PostgresOwnerOptions(
        cloneStrategy: CloneStrategy::FileCopy,
        maxClaimAttempts: 10,
        connectTimeoutSeconds: 5,
        lockTimeoutMs: 2500,
        statementTimeoutMs: 10000,
        forceDropOnDelete: true,
    );
    expect($custom->cloneStrategy)->toBe(CloneStrategy::FileCopy)
        ->and($custom->maxClaimAttempts)->toBe(10)
        ->and($custom->connectTimeoutSeconds)->toBe(5)
        ->and($custom->lockTimeoutMs)->toBe(2500)
        ->and($custom->statementTimeoutMs)->toBe(10000)
        ->and($custom->forceDropOnDelete)->toBeTrue();

    expect(fn (): PostgresOwnerOptions => new PostgresOwnerOptions(maxClaimAttempts: 0))->toThrow(InvalidArgumentException::class)
        ->and(fn (): PostgresOwnerOptions => new PostgresOwnerOptions(maxClaimAttempts: 21))->toThrow(InvalidArgumentException::class)
        ->and(fn (): PostgresOwnerOptions => new PostgresOwnerOptions(connectTimeoutSeconds: 0))->toThrow(InvalidArgumentException::class)
        ->and(fn (): PostgresOwnerOptions => new PostgresOwnerOptions(lockTimeoutMs: 0))->toThrow(InvalidArgumentException::class)
        ->and(fn (): PostgresOwnerOptions => new PostgresOwnerOptions(statementTimeoutMs: 0))->toThrow(InvalidArgumentException::class);
});

it('enforces SignedRoutePolicy clock skew, required expiration, and strict TLS hierarchy', function (): void {
    expect(fn (): SignedRoutePolicy => new SignedRoutePolicy(clockSkewSeconds: -1))->toThrow(InvalidArgumentException::class)
        ->and(fn (): SignedRoutePolicy => new SignedRoutePolicy(clockSkewSeconds: 301))->toThrow(InvalidArgumentException::class)
        ->and(fn (): SignedRoutePolicy => new SignedRoutePolicy(minimumSslMode: 'bogus'))->toThrow(InvalidArgumentException::class);

    $requirePolicy = new SignedRoutePolicy(minimumSslMode: 'require');
    expect($requirePolicy->meetsMinimumSslMode(null))->toBeFalse()
        ->and($requirePolicy->meetsMinimumSslMode('disable'))->toBeFalse()
        ->and($requirePolicy->meetsMinimumSslMode('allow'))->toBeFalse()
        ->and($requirePolicy->meetsMinimumSslMode('prefer'))->toBeFalse()
        ->and($requirePolicy->meetsMinimumSslMode('require'))->toBeTrue()
        ->and($requirePolicy->meetsMinimumSslMode('verify-ca'))->toBeTrue()
        ->and($requirePolicy->meetsMinimumSslMode('verify-full'))->toBeTrue();

    $verifyFullPolicy = new SignedRoutePolicy(minimumSslMode: 'verify-full');
    expect($verifyFullPolicy->meetsMinimumSslMode('verify-ca'))->toBeFalse()
        ->and($verifyFullPolicy->meetsMinimumSslMode('verify-full'))->toBeTrue();

    $keypair = sodium_crypto_sign_keypair();
    $secret = Base64Url::encode(sodium_crypto_sign_secretkey($keypair));
    $public = Base64Url::encode(sodium_crypto_sign_publickey($keypair));
    $trustedKeys = ['k1' => $public];

    $withoutExpiry = SignedRouteDescriptor::sign('pg:1', 'inc:1', 'rev:1', 'gen:1', 'c1', 'db.internal', 6432, 'tenant_1', 'k1', $secret);
    $withExpiry = SignedRouteDescriptor::sign('pg:1', 'inc:1', 'rev:1', 'gen:1', 'c1', 'db.internal', 6432, 'tenant_1', 'k1', $secret, 1_700_000_000);

    // requireExpiration refuses descriptors without expiresAt.
    $expPolicy = new SignedRoutePolicy(clockSkewSeconds: 30, requireExpiration: true);
    expect(fn () => $withoutExpiry->assertTrusted($trustedKeys, 1_700_000_000, $expPolicy))
        ->toThrow(TemplateIntegrityException::class, 'requires an expiration timestamp');

    // clockSkewSeconds tolerates up to 30 seconds past expiresAt and rejects 31 seconds past.
    $withExpiry->assertTrusted($trustedKeys, 1_700_000_030, $expPolicy);
    expect(fn () => $withExpiry->assertTrusted($trustedKeys, 1_700_000_031, $expPolicy))
        ->toThrow(TemplateIntegrityException::class, 'expired');

    // RuntimePostgresBindingVerifier enforces SignedRoutePolicy minimumSslMode and requireExpiration before connecting.
    $connected = false;
    $verifier = PostgresFactory::runtimeVerifier(
        $trustedKeys,
        connector: static function () use (&$connected): never {
            $connected = true;
            throw new RuntimeException('Should not connect when policy fails');
        },
        clock: static fn (): int => 1_700_000_020,
        policy: new SignedRoutePolicy(clockSkewSeconds: 30, requireExpiration: true, minimumSslMode: 'verify-ca'),
    );

    $expectation = new BindingExpectation('pg:1', 'inc:1', 'rev:1');
    $weakRoute = ['driver' => 'pgsql', 'host' => 'db.internal', 'port' => 6432, 'database' => 'tenant_1', 'sslmode' => 'require'];
    $noSslRoute = ['driver' => 'pgsql', 'host' => 'db.internal', 'port' => 6432, 'database' => 'tenant_1'];

    expect(fn (): VerifiedBinding => $verifier->verify(new BindingVerificationInput($expectation, new PhysicalAccess($weakRoute, $withExpiry))))
        ->toThrow(BindingMismatch::class)
        ->and(fn (): VerifiedBinding => $verifier->verify(new BindingVerificationInput($expectation, new PhysicalAccess($noSslRoute, $withExpiry))))
        ->toThrow(BindingMismatch::class)
        ->and(fn (): VerifiedBinding => $verifier->verify(new BindingVerificationInput($expectation, new PhysicalAccess([...$weakRoute, 'sslmode' => 'verify-full'], $withoutExpiry))))
        ->toThrow(BindingMismatch::class)
        ->and($connected)->toBeFalse();

    // Compliant sslmode passes policy check and reaches connector.
    expect(fn (): VerifiedBinding => $verifier->verify(new BindingVerificationInput($expectation, new PhysicalAccess([...$weakRoute, 'sslmode' => 'verify-full'], $withExpiry))))
        ->toThrow(BindingMismatch::class);
    expect($connected)->toBeTrue();
});

it('validates expanded TLS options strictly in PostgresRoute::isDirect() and forwards options in PgDumpArchiveStore', function (): void {
    $base = ['driver' => 'pgsql', 'host' => 'db.internal', 'port' => 5432, 'database' => 't1'];

    expect(PostgresRoute::isDirect([
        ...$base,
        'sslmode' => 'verify-full',
        'sslcert' => '/etc/tls/client.crt',
        'sslkey' => '/etc/tls/client.key',
        'sslrootcert' => '/etc/tls/ca.crt',
        'sslcrl' => '/etc/tls/ca.crl',
        'sslpassword' => 'key-passphrase-123',
        'channel_binding' => 'require',
    ]))->toBeTrue();

    foreach ([
        ['channel_binding' => 'always'],
        ['channel_binding' => ''],
        ['channel_binding' => "require\n"],
        ['sslcrl' => ''],
        ['sslcrl' => '/tmp/ca.crl;sslmode=disable'],
        ['sslcrl' => "/tmp/ca.crl\n"],
        ['sslpassword' => ''],
        ['sslpassword' => 'pass;sslmode=disable'],
        ['sslpassword' => 'pass word'],
        ['sslpassword' => "pass'quote"],
        ['sslpassword' => "pass\nword"],
    ] as $bad) {
        expect(PostgresRoute::isDirect([...$base, ...$bad]))->toBeFalse();
    }

    // PgDumpArchiveStore validates bounds.
    $noopRoute = static fn (): array => $base;
    expect(fn (): PgDumpArchiveStore => new PgDumpArchiveStore('/tmp', 'dest', $noopRoute, '/bin/true', connectTimeoutSeconds: 0))->toThrow(InvalidArgumentException::class)
        ->and(fn (): PgDumpArchiveStore => new PgDumpArchiveStore('/tmp', 'dest', $noopRoute, '/bin/true', processTimeoutSeconds: 0))->toThrow(InvalidArgumentException::class)
        ->and(fn (): PgDumpArchiveStore => new PgDumpArchiveStore('/tmp', 'dest', $noopRoute, '/bin/true', lockWaitTimeoutMs: 0))->toThrow(InvalidArgumentException::class)
        ->and(fn (): PgDumpArchiveStore => new PgDumpArchiveStore('/tmp', 'dest', $noopRoute, '/bin/true', compressionLevel: -1))->toThrow(InvalidArgumentException::class)
        ->and(fn (): PgDumpArchiveStore => new PgDumpArchiveStore('/tmp', 'dest', $noopRoute, '/bin/true', compressionLevel: 10))->toThrow(InvalidArgumentException::class);

    // PgDumpArchiveStore forwards all 7 TLS env vars, connectTimeoutSeconds, lockWaitTimeoutMs, and compressionLevel.
    $dir = sys_get_temp_dir().'/tenant-pgdump-flex-'.bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    $fakeDump = $dir.'/fake-pg-dump';
    file_put_contents($fakeDump, '#!'.PHP_BINARY."\n<?php\necho json_encode(['argv' => array_slice(\$argv, 1), 'env' => getenv()], JSON_THROW_ON_ERROR);\n");
    chmod($fakeDump, 0700);

    $route = [
        'driver' => 'pgsql',
        'database' => 'archive_flex',
        'host' => 'database.invalid',
        'port' => 5432,
        'username' => 'archive_user',
        'password' => 'archive-pass',
        'sslmode' => 'verify-full',
        'sslcert' => '/private/client.pem',
        'sslkey' => '/private/client.key',
        'sslrootcert' => '/private/ca.pem',
        'sslcrl' => '/private/ca.crl',
        'sslpassword' => 'tls-key-pass',
        'channel_binding' => 'require',
    ];
    $resource = (object) [
        'database_name' => 'archive_flex',
        'resource_ref' => 'pg:flex',
        'incarnation' => 'inc:1',
        'route_revision' => 'rev:1',
        'recovery_generation' => 'gen:1',
    ];

    $store = new PgDumpArchiveStore(
        $dir,
        'archive:flex',
        static fn (): array => $route,
        $fakeDump,
        connectTimeoutSeconds: 25,
        processTimeoutSeconds: 60,
        lockWaitTimeoutMs: 4500,
        compressionLevel: 6,
    );

    expect($store->__debugInfo()['managementRoute'])->toBe('[REDACTED]')
        ->and($store->__debugInfo()['connectTimeoutSeconds'])->toBe(25)
        ->and($store->__debugInfo()['lockWaitTimeoutMs'])->toBe(4500)
        ->and($store->__debugInfo()['compressionLevel'])->toBe(6);

    $exportId = '33333333-3333-4333-8333-333333333333';
    try {
        $store->write($resource, 'op:1', $exportId, 'archive:flex');
        $captured = json_decode((string) file_get_contents($dir.'/'.$exportId.'.dump'), true, flags: JSON_THROW_ON_ERROR);

        expect($captured['argv'])->toBe([
            '--format=custom',
            '--no-owner',
            '--no-privileges',
            '--lock-wait-timeout=4500',
            '--compress=6',
            '--dbname',
            'archive_flex',
        ])
            ->and($captured['env']['PGCONNECT_TIMEOUT'] ?? null)->toBe('25')
            ->and($captured['env']['PGSSLMODE'] ?? null)->toBe('verify-full')
            ->and($captured['env']['PGSSLCERT'] ?? null)->toBe('/private/client.pem')
            ->and($captured['env']['PGSSLKEY'] ?? null)->toBe('/private/client.key')
            ->and($captured['env']['PGSSLROOTCERT'] ?? null)->toBe('/private/ca.pem')
            ->and($captured['env']['PGSSLCRL'] ?? null)->toBe('/private/ca.crl')
            ->and($captured['env']['PGSSLPASSWORD'] ?? null)->toBe('tls-key-pass')
            ->and($captured['env']['PGCHANNELBINDING'] ?? null)->toBe('require');
    } finally {
        foreach (glob($dir.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
});

it('implements ClusterRouteResolver on ClusterRouteCatalog and supports custom resolvers and connectors in PostgresFactory::bindings()', function (): void {
    $cluster = new ClusterRoute(
        'cluster-a',
        [
            'driver' => 'pgsql',
            'host' => 'mgmt.cluster-a.internal',
            'port' => 5432,
            'sslmode' => 'verify-full',
            'sslcrl' => '/tls/ca.crl',
            'sslpassword' => 'secret-pass',
            'channel_binding' => 'require',
        ],
        [
            'driver' => 'pgsql',
            'host' => 'pool.cluster-a.internal',
            'port' => 6432,
            'sslmode' => 'require',
        ],
    );
    $catalog = new ClusterRouteCatalog([$cluster]);
    expect($catalog)->toBeInstanceOf(ClusterRouteResolver::class)
        ->and($catalog->has('cluster-a'))->toBeTrue()
        ->and($catalog->has('cluster-b'))->toBeFalse()
        ->and($catalog->route('cluster-a'))->toBe($cluster);

    $dynamicResolver = new class($cluster) implements ClusterRouteResolver
    {
        public function __construct(private ClusterRoute $cluster) {}

        public function route(string $clusterId): ClusterRoute
        {
            if ($clusterId !== $this->cluster->clusterId) {
                throw new InvalidArgumentException('Unknown cluster');
            }

            return $this->cluster;
        }

        public function has(string $clusterId): bool
        {
            return $clusterId === $this->cluster->clusterId;
        }
    };

    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE tenant_pg_control (id INTEGER PRIMARY KEY, recovery_generation TEXT)');
    $pdo->exec("INSERT INTO tenant_pg_control (id, recovery_generation) VALUES (1, 'gen-1')");
    $pdo->exec('CREATE TABLE tenant_pg_resources (resource_ref TEXT, incarnation TEXT, route_revision TEXT, recovery_generation TEXT, status TEXT, deleted_at TEXT, cluster_id TEXT, database_name TEXT)');
    $pdo->exec("INSERT INTO tenant_pg_resources VALUES ('pg:1', 'inc:1', 'rev:1', 'gen-1', 'ready', NULL, 'cluster-a', 'tenant_db_1')");

    $conn = new Connection($pdo, 'catalog', '', ['driver' => 'pgsql', 'host' => 'catalog.internal', 'port' => 5432, 'database' => 'catalog']);

    $anchor = new class implements SnapshotRecoveryAnchor
    {
        public int $snapshotCalls = 0;

        public int $entriesCalls = 0;

        public function generation(): string
        {
            return 'gen-1';
        }

        public function entries(): array
        {
            $this->entriesCalls++;

            return [];
        }

        public function snapshot(): array
        {
            $this->snapshotCalls++;

            return ['generation' => 'gen-1', 'entries' => []];
        }

        public function remember(string $keyHash, array $original): void {}

        public function advance(string $expectedGeneration): string
        {
            return $expectedGeneration;
        }
    };

    $capturedConnectRoute = null;
    $bindings = PostgresFactory::bindings(
        $conn,
        static fn (object $row): array => [
            'driver' => 'pgsql',
            'host' => 'pool.cluster-a.internal',
            'port' => 6432,
            'database' => 'tenant_db_1',
            'sslmode' => 'require',
        ],
        $anchor,
        $dynamicResolver,
        static function (array $connectRoute) use (&$capturedConnectRoute): never {
            $capturedConnectRoute = $connectRoute;
            throw new RuntimeException('Connector invoked');
        },
    );

    expect(fn (): ResolvedBinding => $bindings->resolve('pg:1'))->toThrow(BindingMismatch::class);
    expect($capturedConnectRoute)->toBeArray()
        ->and($capturedConnectRoute['host'])->toBe('mgmt.cluster-a.internal')
        ->and($capturedConnectRoute['port'])->toBe(5432)
        ->and($capturedConnectRoute['sslmode'])->toBe('verify-full')
        ->and($capturedConnectRoute['sslcrl'])->toBe('/tls/ca.crl')
        ->and($capturedConnectRoute['sslpassword'])->toBe('secret-pass')
        ->and($capturedConnectRoute['channel_binding'])->toBe('require')
        ->and($anchor->snapshotCalls)->toBe(1)
        ->and($anchor->entriesCalls)->toBe(0);

    // Also verify PostgresBindingVerifier sets PDO::ATTR_TIMEOUT when connectTimeoutSeconds is set.
    $capturedTimeout = null;
    $verifierWithTimeout = new PostgresBindingVerifier(
        $conn,
        static fn (object $row): array => [
            'driver' => 'pgsql',
            'host' => 'pool.cluster-a.internal',
            'port' => 6432,
            'database' => 'tenant_db_1',
            'sslmode' => 'require',
        ],
        $anchor,
        clusters: $dynamicResolver,
        connector: static function (array $connectRoute) use (&$capturedTimeout): never {
            $capturedTimeout = $connectRoute['options'][PDO::ATTR_TIMEOUT] ?? null;
            throw new RuntimeException('Connector invoked');
        },
        connectTimeoutSeconds: 12,
    );
    expect(fn (): VerifiedBinding => $verifierWithTimeout->verify(new BindingVerificationInput(
        new BindingExpectation('pg:1', 'inc:1', 'rev:1'),
        new PhysicalAccess([
            'driver' => 'pgsql',
            'host' => 'pool.cluster-a.internal',
            'port' => 6432,
            'database' => 'tenant_db_1',
            'sslmode' => 'require',
        ]),
    )))->toThrow(BindingMismatch::class);
    expect($capturedTimeout)->toBe(12);
});

it('reads generation and entries atomically on FileRecoveryAnchor::snapshot() and uses it in AnchorHistory', function (): void {
    $dir = sys_get_temp_dir().'/tenant-anchor-snap-'.bin2hex(random_bytes(8));
    mkdir($dir, 0700);
    $path = $dir.'/anchor.json';

    try {
        $anchor = FileRecoveryAnchor::create($path);
        expect($anchor)->toBeInstanceOf(SnapshotRecoveryAnchor::class);

        $snapshot = $anchor->snapshot();
        expect($snapshot['generation'])->toBe($anchor->generation())
            ->and($snapshot['entries'])->toBe([]);

        $keyHash = hash('sha256', 'op-1');
        $entry = [
            'operationId' => 'op-id-1',
            'intentDigest' => hash('sha256', 'intent-1'),
            'resourceRef' => 'pg:1',
            'incarnation' => 'inc:1',
            'generation' => $snapshot['generation'],
            'table' => 'tenant_pg_lifecycle_operations',
        ];
        $anchor->remember($keyHash, $entry);

        $after = $anchor->snapshot();
        expect($after['generation'])->toBe($snapshot['generation'])
            ->and($after['entries'])->toBe([$keyHash => $entry]);

        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE tenant_pg_control (id INTEGER PRIMARY KEY, recovery_generation TEXT)');
        $pdo->exec(sprintf("INSERT INTO tenant_pg_control (id, recovery_generation) VALUES (1, '%s')", $snapshot['generation']));
        $pdo->exec('CREATE TABLE tenant_pg_lifecycle_operations (key_hash TEXT, id TEXT, intent_digest TEXT, resource_ref TEXT, incarnation TEXT)');
        $stmt = $pdo->prepare('INSERT INTO tenant_pg_lifecycle_operations VALUES (?, ?, ?, ?, ?)');
        $stmt->execute([$keyHash, $entry['operationId'], $entry['intentDigest'], $entry['resourceRef'], $entry['incarnation']]);

        $conn = new Connection($pdo, 'catalog');
        expect(AnchorHistory::assertCurrent($conn, $anchor))->toBe($snapshot['generation']);
    } finally {
        foreach (glob($dir.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
});
