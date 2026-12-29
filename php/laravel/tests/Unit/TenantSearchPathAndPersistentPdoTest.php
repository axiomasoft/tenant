<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Opis\JsonSchema\Validator;
use Packman\Config\Exceptions\InvalidConfiguration;
use Tenant\Contracts\Verification\BindingVerifier;
use Tenant\Contracts\Verification\FacetAccessFactory;
use Tenant\Contracts\Verification\ManagementBindingVerifier;
use Tenant\Contracts\Verification\RuntimeBindingVerifier;
use Tenant\Contracts\Verification\RuntimeConnectionVerifier;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Configuration\TenantOptions;
use Tenant\Laravel\Data\ResourceDescriptor;
use Tenant\Laravel\Enums\RuntimeProfile;
use Tenant\Laravel\Internal\Database\GuardedConnection;
use Tenant\Laravel\Internal\Runtime\LaravelRuntimeFactory;
use Tenant\Postgres\Data\Binding\PhysicalAccess;
use Tenant\Postgres\Internal\Database\PostgresRoute;
use Tenant\Postgres\PhysicalAccessFactory;
use Tenant\Runtime\GenerationGuard;

it('accepts multi-schema database_search_path in TenantOptions while keeping facilities.database strict bool and pg_temp last', function (): void {
    $default = TenantOptions::fromArray([]);
    expect($default->databaseSearchPath)->toBeNull()
        ->and($default->effectiveDatabaseSearchPath())->toBe(['public', 'pg_temp'])
        ->and($default->facilities->database)->toBeTrue();

    $fromList = TenantOptions::fromArray([
        'database_search_path' => ['org', 'crm', 'ext'],
    ]);
    expect($fromList->databaseSearchPath)->toBe(['org', 'crm', 'ext', 'pg_temp'])
        ->and($fromList->effectiveDatabaseSearchPath())->toBe(['org', 'crm', 'ext', 'pg_temp'])
        ->and($fromList->facilities->database)->toBeTrue();

    $fromString = TenantOptions::fromArray([
        'database_search_path' => 'org, crm, ext',
    ]);
    expect($fromString->databaseSearchPath)->toBe(['org', 'crm', 'ext', 'pg_temp'])
        ->and($fromString->effectiveDatabaseSearchPath())->toBe(['org', 'crm', 'ext', 'pg_temp']);
});

it('rejects invalid database_search_path inputs fail-closed in TenantOptions', function (mixed $invalid): void {
    expect(static fn (): TenantOptions => TenantOptions::fromArray(['database_search_path' => $invalid]))
        ->toThrow(InvalidConfiguration::class);
})->with([
    'pg_temp first' => [['pg_temp', 'org']],
    'pg_temp first string' => ['pg_temp, org'],
    'pg_temp alone' => [['pg_temp']],
    'crlf' => ["crm\r\n"],
    'lf' => ["crm\npublic"],
    'lf in list' => [["crm\npublic"]],
    'sql injection' => ['crm; DROP TABLE'],
    'duplicate schema' => [['org', 'crm', 'org']],
    'pg_catalog' => [['pg_catalog', 'org']],
    'information_schema' => [['information_schema']],
    'empty string' => [''],
    'empty array' => [[]],
    'non-string entry' => [[123]],
]);

it('validates facilities.database bool and top-level database_search_path against published config.schema.json', function (): void {
    $schemaPath = dirname(__DIR__, 2).'/resources/schemas/config.schema.json';
    $defaultConfig = require dirname(__DIR__, 2).'/config/tenant.php';

    $schemaJson = json_decode((string) file_get_contents($schemaPath), false, 512, JSON_THROW_ON_ERROR);
    $validator = new Validator;

    $validDefault = json_decode(json_encode(['tenant' => $defaultConfig], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
    expect($validator->validate($validDefault, $schemaJson)->isValid())->toBeTrue();

    $validMultiSchema = json_decode(json_encode([
        'tenant' => [
            ...$defaultConfig,
            'database_search_path' => ['org', 'crm', 'ext'],
            'facilities' => ['database' => true, 'cache' => true, 'session' => false, 'storage' => false],
        ],
    ], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
    expect($validator->validate($validMultiSchema, $schemaJson)->isValid())->toBeTrue();

    $validStringSearchPath = json_decode(json_encode([
        'tenant' => [
            ...$defaultConfig,
            'database_search_path' => 'org, crm, ext',
        ],
    ], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
    expect($validator->validate($validStringSearchPath, $schemaJson)->isValid())->toBeTrue();

    foreach ([
        'empty string' => '',
        'empty array' => [],
        'non-string array element' => [123],
        'empty array element' => [''],
        'integer' => 123,
        'object' => ['a' => 'b'],
    ] as $invalidSearchPath) {
        $invalidDoc = json_decode(json_encode([
            'tenant' => [
                ...$defaultConfig,
                'database_search_path' => $invalidSearchPath,
            ],
        ], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        expect($validator->validate($invalidDoc, $schemaJson)->isValid())->toBeFalse();
    }

    $invalidDatabaseObject = json_decode(json_encode([
        'tenant' => [
            ...$defaultConfig,
            'facilities' => ['database' => ['search_path' => ['org']], 'cache' => true, 'session' => true, 'storage' => true],
        ],
    ], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
    expect($validator->validate($invalidDatabaseObject, $schemaJson)->isValid())->toBeFalse()
        ->and(static fn (): TenantOptions => TenantOptions::fromArray([
            'facilities' => ['database' => ['search_path' => ['org']]],
        ]))->toThrow(InvalidConfiguration::class);

    $invalidUnknownKey = json_decode(json_encode([
        'tenant' => [
            ...$defaultConfig,
            'unknown_key' => true,
        ],
    ], JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
    expect($validator->validate($invalidUnknownKey, $schemaJson)->isValid())->toBeFalse()
        ->and(static fn (): TenantOptions => TenantOptions::fromArray(['unknown_key' => true]))
        ->toThrow(InvalidConfiguration::class);
});

it('enforces PDO::ATTR_PERSISTENT => false and rejects persistent PDO options fail-closed across route and descriptor factories', function (): void {
    $route = [
        'driver' => 'pgsql',
        'host' => '127.0.0.1',
        'port' => 6432,
        'database' => 'acc_test',
        'username' => 'tenant_role',
        'password' => 'secret',
    ];

    $enforced = PostgresRoute::enforceNonPersistent($route);
    expect($enforced['options'][PDO::ATTR_PERSISTENT] ?? null)->toBeFalse()
        ->and(PostgresRoute::isDirect($enforced))->toBeTrue();

    $factoryAccess = (new PhysicalAccessFactory)->fromRoute($route);
    expect($factoryAccess->route['options'][PDO::ATTR_PERSISTENT] ?? null)->toBeFalse();

    $persistentRoute = [...$route, 'options' => [PDO::ATTR_PERSISTENT => true]];
    expect(PostgresRoute::hasPersistentPdo($persistentRoute))->toBeTrue()
        ->and(PostgresRoute::isDirect($persistentRoute))->toBeFalse()
        ->and(static fn (): array => PostgresRoute::enforceNonPersistent($persistentRoute))
        ->toThrow(InvalidArgumentException::class, 'ATTR_PERSISTENT')
        ->and(static fn (): mixed => (new PhysicalAccessFactory)->fromRoute($persistentRoute))
        ->toThrow(InvalidArgumentException::class)
        ->and(static fn (): mixed => (new PhysicalAccessFactory)->fromRoute($route, ['options' => [PDO::ATTR_PERSISTENT => true]]))
        ->toThrow(InvalidArgumentException::class)
        ->and(static fn (): ResourceDescriptor => new ResourceDescriptor($persistentRoute, 'tenant:a:', '/tmp/d', '/tmp/e', '/tmp/s'))
        ->toThrow(InvalidArgumentException::class, 'facility_configuration')
        ->and(static fn (): ResourceDescriptor => new ResourceDescriptor($route, 'tenant:a:', '/tmp/d', '/tmp/e', '/tmp/s', ['options' => [PDO::ATTR_PERSISTENT => true]]))
        ->toThrow(InvalidArgumentException::class, 'facility_configuration');
});

it('does not connect lazy GuardedConnection PDO closures during disconnect', function (): void {
    $connected = false;
    $guard = new GenerationGuard(static function (): void {}, static function (int $change): void {});
    $connection = new GuardedConnection(static function () use (&$connected): PDO {
        $connected = true;

        return new PDO('sqlite::memory:');
    }, ':memory:', '', [], $guard);

    $connection->disconnect();

    expect($connected)->toBeFalse();
});

it('selects runtime verifier and FacetAccessFactory together, preserves ResourceDescriptor for legacy verifiers, and rejects ManagementBindingVerifier', function (): void {
    $route = [
        'driver' => 'pgsql',
        'host' => '127.0.0.1',
        'port' => 6432,
        'database' => 'acc_test',
        'username' => 'tenant_role',
        'password' => 'secret',
    ];
    $descriptor = new ResourceDescriptor($route, 'tenant:a:', '/tmp/d', '/tmp/e', '/tmp/s');
    $input = new BindingVerificationInput(new BindingExpectation('pg:1', 'inc:1', 'rev:1'), $descriptor);

    // 1. Legacy generic BindingVerifier receives ResourceDescriptor even when FacetAccessFactory is registered.
    $appLegacy = new Container;
    $appLegacy->singleton(FacetAccessFactory::class, PhysicalAccessFactory::class);
    $seenAccessLegacy = null;
    $appLegacy->instance(BindingVerifier::class, new class($seenAccessLegacy) implements BindingVerifier
    {
        public function __construct(private mixed &$seen) {}

        public function verify(BindingVerificationInput $input): VerifiedBinding
        {
            $this->seen = $input->access;

            return new VerifiedBinding($input->expected, 'legacy:owner', 'gen:1');
        }
    });
    $selectedLegacy = LaravelRuntimeFactory::runtimeVerifier($appLegacy);
    $selectedLegacy->verify($input);
    expect($seenAccessLegacy)->toBe($descriptor);
    expect(static fn (): RuntimeConnectionVerifier => LaravelRuntimeFactory::connectionVerifier($appLegacy))
        ->toThrow(TenantFailure::class, 'unsupported_capability');

    // 2. ManagementBindingVerifier bound to BindingVerifier::class is rejected fail-closed.
    $appMgmt = new Container;
    $appMgmt->singleton(FacetAccessFactory::class, PhysicalAccessFactory::class);
    $appMgmt->instance(BindingVerifier::class, new class implements ManagementBindingVerifier
    {
        public function verify(BindingVerificationInput $input): VerifiedBinding
        {
            return new VerifiedBinding($input->expected, 'mgmt', 'gen:1');
        }
    });
    expect(static fn (): BindingVerifier => LaravelRuntimeFactory::runtimeVerifier($appMgmt))
        ->toThrow(TenantFailure::class, 'unsupported_capability');

    // 3. RuntimeConnectionVerifier receives PhysicalAccess adapted by FacetAccessFactory for both verify and verifyConnection.
    $appRuntime = new Container;
    $appRuntime->singleton(FacetAccessFactory::class, PhysicalAccessFactory::class);
    $seenVerifyAccess = null;
    $seenConnAccess = null;
    $seenConn = null;
    $appRuntime->instance(RuntimeBindingVerifier::class, new class($seenVerifyAccess, $seenConnAccess, $seenConn) implements RuntimeConnectionVerifier
    {
        public function __construct(
            private mixed &$seenVerifyAccess,
            private mixed &$seenConnAccess,
            private mixed &$seenConn,
        ) {}

        public function verify(BindingVerificationInput $input): VerifiedBinding
        {
            $this->seenVerifyAccess = $input->access;

            return new VerifiedBinding($input->expected, 'tenant-postgres', 'gen:1');
        }

        public function verifyConnection(BindingVerificationInput $input, object $connection): VerifiedBinding
        {
            $this->seenConnAccess = $input->access;
            $this->seenConn = $connection;

            return new VerifiedBinding($input->expected, 'tenant-postgres', 'gen:1');
        }
    });
    $selectedRuntime = LaravelRuntimeFactory::runtimeVerifier($appRuntime);
    expect($selectedRuntime)->toBeInstanceOf(RuntimeConnectionVerifier::class);
    $pdo = new PDO('sqlite::memory:');
    $selectedRuntime->verify($input);
    $selectedRuntime->verifyConnection($input, $pdo);
    expect($seenVerifyAccess)->toBeInstanceOf(PhysicalAccess::class)
        ->and($seenConnAccess)->toBeInstanceOf(PhysicalAccess::class)
        ->and($seenConn)->toBe($pdo);

    $appLegacyConnection = new Container;
    $appLegacyConnection->instance(RuntimeConnectionVerifier::class, $appRuntime->make(RuntimeBindingVerifier::class));
    LaravelRuntimeFactory::connectionVerifier($appLegacyConnection)->verifyConnection($input, $pdo);
    expect($seenConnAccess)->toBe($descriptor)
        ->and($seenConn)->toBe($pdo);

    // 4. Neutrality gate check on LaravelRuntimeFactory.
    $factorySource = (string) file_get_contents(dirname(__DIR__, 2).'/src/Internal/Runtime/LaravelRuntimeFactory.php');
    expect(preg_match('/(flexcrm|edufy|school_id|educationapi|construction|smeta|402-fz)/i', $factorySource))->toBe(0);
});

it('keeps config.schema.json in step with the default config and RuntimeProfile', function (): void {
    $schema = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/resources/schemas/config.schema.json'), true, 512, JSON_THROW_ON_ERROR);
    $defaultConfig = require dirname(__DIR__, 2).'/config/tenant.php';
    $properties = $schema['properties']['tenant']['properties'];

    expect(array_keys($properties))->toEqualCanonicalizing(array_keys($defaultConfig))
        ->and($properties['runtime_profile']['enum'])->toBe(array_map(static fn (RuntimeProfile $profile): string => $profile->value, RuntimeProfile::cases()))
        ->and($properties['runtime_profile']['default'])->toBe($defaultConfig['runtime_profile'])
        ->and(array_keys($properties['facilities']['properties']))->toEqualCanonicalizing(array_keys($defaultConfig['facilities']));
});
