<?php

declare(strict_types=1);

use Opis\JsonSchema\Validator;
use Packman\Config\Exceptions\InvalidConfiguration;
use Tenant\Laravel\Configuration\TenantOptions;
use Tenant\Laravel\Data\ResourceDescriptor;
use Tenant\Laravel\Internal\Database\GuardedConnection;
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
