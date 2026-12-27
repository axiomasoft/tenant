<?php

declare(strict_types=1);

use Illuminate\Database\SQLiteConnection;
use Tenant\Postgres\ArchiveManifest;
use Tenant\Postgres\Data\Binding\ClusterRoute;
use Tenant\Postgres\Data\Binding\ClusterRouteCatalog;
use Tenant\Postgres\Data\Binding\PhysicalAccess;
use Tenant\Postgres\Data\Binding\SignedRouteDescriptor;
use Tenant\Postgres\Exceptions\Provisioning\TemplateIntegrityException;
use Tenant\Postgres\Exceptions\RecoveryUnsupported;
use Tenant\Postgres\FileRecoveryAnchor;
use Tenant\Postgres\Internal\Crypto\Base64Url;
use Tenant\Postgres\Internal\Database\PostgresRoute;
use Tenant\Postgres\Internal\Database\SchemaCatalogueSerializer;
use Tenant\Postgres\Internal\Database\TemplateManifest;
use Tenant\Postgres\OperationRef;
use Tenant\Postgres\PgDumpArchiveStore;
use Tenant\Postgres\ProvisionIntent;

it('rejects DSN injection, startup SQL overrides, and ERRMODE overrides in PostgresRoute', function (array $override): void {
    $valid = [
        'driver' => 'pgsql',
        'host' => '127.0.0.1',
        'port' => 5432,
        'database' => 'acc_one',
        'username' => 'tenant_rt',
        'password' => 'secret',
    ];

    expect(PostgresRoute::isDirect($valid))->toBeTrue()
        ->and(PostgresRoute::isDirect([...$valid, ...$override]))->toBeFalse();
})->with([
    'server_options' => [['server_options' => ['search_path' => 'evil']]],
    'isolation_level' => [['isolation_level' => 'read committed']],
    'timezone' => [['timezone' => 'UTC']],
    'search_path' => [['search_path' => 'public']],
    'schema' => [['schema' => 'public']],
    'synchronous_commit' => [['synchronous_commit' => 'off']],
    'unix_socket' => [['unix_socket' => '/var/run/postgresql']],
    'sticky' => [['sticky' => true]],
    'dsn' => [['dsn' => 'pgsql:host=evil']],
    'direct' => [['direct' => ['host' => 'evil']]],
    'empty host' => [['host' => '']],
    'host semicolon' => [['host' => '127.0.0.1;dbname=evil']],
    'host whitespace' => [['host' => '127.0.0.1 evil']],
    'host quote' => [['host' => "127.0.0.1'"]],
    'host control' => [['host' => "127.0.0.1\n"]],
    'bad sslmode' => [['sslmode' => 'require;host=evil']],
    'bad sslcert' => [['sslcert' => '/a.crt;sslmode=disable']],
    'bad sslkey' => [['sslkey' => "/a.key\0"]],
    'bad sslrootcert' => [['sslrootcert' => '/ca.pem evil']],
    'bad charset' => [['charset' => "utf8';DROP"]],
    'bad keepalives' => [['keepalives' => '1;host=evil']],
    'bad keepalives_idle' => [['keepalives_idle' => -1]],
    'errmode silent' => [['options' => [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT]]],
    'errmode warning' => [['options' => [PDO::ATTR_ERRMODE => PDO::ERRMODE_WARNING]]],
]);

it('enforces PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION in PostgresRoute::enforceNonPersistent()', function (): void {
    $route = PostgresRoute::enforceNonPersistent(['driver' => 'pgsql', 'host' => '127.0.0.1']);
    expect($route['options'])->toBe([
        PDO::ATTR_PERSISTENT => false,
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);

    expect(fn (): array => PostgresRoute::enforceNonPersistent([
        'driver' => 'pgsql',
        'host' => '127.0.0.1',
        'options' => [PDO::ATTR_ERRMODE => PDO::ERRMODE_SILENT],
    ]))->toThrow(InvalidArgumentException::class, 'ERRMODE');
});

it('uses strict constant-time Base64Url and validates Ed25519 key/signature lengths in TemplateManifest', function (): void {
    expect(fn (): string => Base64Url::decode(''))->toThrow(TemplateIntegrityException::class)
        ->and(fn (): string => Base64Url::decode('YWJj='))->toThrow(TemplateIntegrityException::class)
        ->and(fn (): string => Base64Url::decode('ab+c'))->toThrow(TemplateIntegrityException::class)
        ->and(fn (): string => Base64Url::decode('ab/c'))->toThrow(TemplateIntegrityException::class);

    $serializer = new SchemaCatalogueSerializer;
    $shortSig = TemplateManifest::fromConfig([
        'payload' => ['template_id' => 't1', 'template_version' => 1, 'canonical_schema_sha256' => str_repeat('a', 64)],
        'signature' => Base64Url::encode('too-short'),
        'trusted_key_id' => 'k1',
    ]);
    $pair = sodium_crypto_sign_keypair();
    $pub = Base64Url::encode(sodium_crypto_sign_publickey($pair));

    expect(fn () => $shortSig->assertTrusted(['k1' => $pub], $serializer))
        ->toThrow(TemplateIntegrityException::class, 'malformed cryptographic bytes');

    $shortKey = TemplateManifest::fromConfig([
        'payload' => ['template_id' => 't1', 'template_version' => 1, 'canonical_schema_sha256' => str_repeat('a', 64)],
        'signature' => Base64Url::encode(str_repeat("\x01", SODIUM_CRYPTO_SIGN_BYTES)),
        'trusted_key_id' => 'k1',
    ]);
    expect(fn () => $shortKey->assertTrusted(['k1' => Base64Url::encode('short-key')], $serializer))
        ->toThrow(TemplateIntegrityException::class, 'malformed cryptographic bytes');

    $nonStringTemplateId = TemplateManifest::fromConfig([
        'payload' => ['template_id' => 123, 'template_version' => 1, 'canonical_schema_sha256' => str_repeat('a', 64)],
        'signature' => Base64Url::encode(str_repeat("\x01", SODIUM_CRYPTO_SIGN_BYTES)),
        'trusted_key_id' => 'k1',
    ]);
    expect(fn () => $nonStringTemplateId->assertMatches(
        (object) ['id' => '123', 'version' => 1, 'schema_hash' => str_repeat('a', 64)],
        str_repeat('a', 64),
    ))->toThrow(TemplateIntegrityException::class);
});

it('validates SignedRouteDescriptor::sign() inputs and redacts secrets in __debugInfo()', function (): void {
    // Bad secret key maps to InvalidArgumentException (not TemplateIntegrityException).
    expect(fn (): SignedRouteDescriptor => SignedRouteDescriptor::sign(
        'pg:1', 'inc:1', 'rev:1', 'gen:1', 'c1', '127.0.0.1', 5432, 'acc_one', 'k1', '***not-base64url***',
    ))->toThrow(InvalidArgumentException::class);

    // Invalid port rejected BEFORE key decode.
    expect(fn (): SignedRouteDescriptor => SignedRouteDescriptor::sign(
        'pg:1', 'inc:1', 'rev:1', 'gen:1', 'c1', '127.0.0.1', 0, 'acc_one', 'k1', '***not-base64url***',
    ))->toThrow(InvalidArgumentException::class, 'port');

    $route = [
        'driver' => 'pgsql',
        'host' => '127.0.0.1',
        'port' => 5432,
        'database' => 'acc_one',
        'username' => 'tenant_rt',
        'password' => 'SUPER_SECRET_PASSWORD',
        'sslkey' => '/private/secret.key',
        'sslpassword' => 'KEY_PASSPHRASE',
    ];
    $access = new PhysicalAccess($route);
    $cluster = new ClusterRoute('c1', $route, [...$route, 'port' => 6432]);
    $catalog = new ClusterRouteCatalog([$cluster]);
    $store = new PgDumpArchiveStore('/tmp', 'archive:1', static fn (): array => $route, '/usr/bin/pg_dump');

    foreach ([$access, $cluster, $catalog, $store] as $object) {
        $dumped = print_r($object, true);
        expect($dumped)->not->toContain('SUPER_SECRET_PASSWORD')
            ->and($dumped)->not->toContain('/private/secret.key')
            ->and($dumped)->not->toContain('KEY_PASSPHRASE')
            ->and($dumped)->toContain('[REDACTED]');
    }
});

it('cleans up partial archive files on failed pg_dump and rejects unsafe executable paths', function (): void {
    $dir = sys_get_temp_dir().'/tenant-pgdump-sec-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    $failingDump = $dir.'/fail-dump';
    file_put_contents($failingDump, "#!/bin/sh\necho partial-bytes\nfor i in 1 2 3 4 5; do echo stderr-noise >&2; done\nexit 1\n");
    chmod($failingDump, 0700);

    $route = [
        'driver' => 'pgsql',
        'host' => '127.0.0.1',
        'port' => 5432,
        'database' => 'acc_fail',
        'username' => 'mgmt',
        'password' => 'secret',
    ];
    $resource = (object) [
        'database_name' => 'acc_fail',
        'resource_ref' => 'pg:1',
        'incarnation' => 'inc:1',
        'route_revision' => 'rev:1',
        'recovery_generation' => 'gen:1',
    ];
    $exportId = '33333333-3333-4333-8333-333333333333';

    try {
        $store = new PgDumpArchiveStore($dir, 'archive:private', static fn (): array => $route, $failingDump);
        expect(fn (): ArchiveManifest => $store->write($resource, 'op:1', $exportId, 'archive:private'))
            ->toThrow(RuntimeException::class, 'Native pg_dump failed');

        // Zero leftover .partial.* or .dump files after failure.
        expect(glob($dir.'/'.$exportId.'*') ?: [])->toBe([]);

        // Reject traversal in pg_dump path and non-executable binary.
        $traversal = new PgDumpArchiveStore($dir, 'archive:private', static fn (): array => $route, '/usr/bin/../bin/pg_dump');
        expect(fn (): ArchiveManifest => $traversal->write($resource, 'op:1', $exportId, 'archive:private'))
            ->toThrow(RuntimeException::class, 'pg_dump must be an absolute path.');

        $missingBin = new PgDumpArchiveStore($dir, 'archive:private', static fn (): array => $route, $dir.'/nonexistent-pg-dump');
        expect(fn (): ArchiveManifest => $missingBin->write($resource, 'op:1', $exportId, 'archive:private'))
            ->toThrow(RuntimeException::class, 'unavailable');
    } finally {
        foreach (glob($dir.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
});

it('hardens FileRecoveryAnchor against symlinked lock files and corrupt JSON', function (): void {
    $dir = sys_get_temp_dir().'/tenant-anchor-sec-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700);
    $anchorPath = $dir.'/anchor.json';
    $victim = $dir.'/victim.txt';
    file_put_contents($victim, 'untouched');
    try {
        symlink($victim, $anchorPath.'.lock');
        $anchor = new FileRecoveryAnchor($anchorPath);
        expect(fn (): string => $anchor->generation())->toThrow(RecoveryUnsupported::class);
        unlink($anchorPath.'.lock');

        file_put_contents($anchorPath, '{not-valid-json');
        expect(fn (): string => $anchor->generation())->toThrow(RecoveryUnsupported::class);
    } finally {
        foreach (glob($dir.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($dir);
    }
});

it('qualifies all pg_catalog references and excludes temporary schemas in SchemaCatalogueSerializer', function (): void {
    $queries = [];
    $conn = new class(new PDO('sqlite::memory:'), $queries) extends SQLiteConnection
    {
        /** @param list<string> $queries */
        public function __construct(PDO $pdo, private array &$queries)
        {
            parent::__construct($pdo, ':memory:');
        }

        public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
        {
            $this->queries[] = $query;

            return [];
        }
    };

    new SchemaCatalogueSerializer()->catalogue($conn);

    expect($queries)->toHaveCount(2)
        ->and($queries[0])->toContain('FROM pg_catalog.pg_class')
        ->and($queries[0])->toContain("c.relpersistence <> 't'")
        ->and($queries[0])->toContain("n.nspname NOT LIKE 'pg_temp%'")
        ->and($queries[0])->toContain("n.nspname NOT LIKE 'pg_toast_temp%'")
        ->and($queries[1])->toContain('FROM pg_catalog.pg_extension');
});

it('rejects control characters in ProvisionIntent and OperationRef and caps OperationRef length', function (): void {
    $uuid = '11111111-1111-4111-8111-111111111111';
    $hash = str_repeat('a', 64);

    expect(fn (): ProvisionIntent => new ProvisionIntent("ref\n1", $uuid, $uuid, 1, $hash, []))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn (): ProvisionIntent => new ProvisionIntent("ref\x001", $uuid, $uuid, 1, $hash, []))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn (): OperationRef => new OperationRef("ns\n", 'op', 'res', 'inc'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn (): OperationRef => new OperationRef('ns', "op\x7f", 'res', 'inc'))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn (): OperationRef => new OperationRef('ns', str_repeat('a', 129), 'res', 'inc'))
        ->toThrow(InvalidArgumentException::class);
});
