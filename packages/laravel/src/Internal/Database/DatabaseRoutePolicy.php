<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Database;

use InvalidArgumentException;
use Packman\Attributes\Internal;
use PDO;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Data\ResourceDescriptor;

/** @internal Single source of truth for PostgreSQL route key policy and non-persistent PDO option enforcement. */
#[Internal]
final class DatabaseRoutePolicy
{
    /** @var list<string> */
    public const array REQUIRED_ROUTE_KEYS = ['host', 'database', 'username', 'password'];

    /** @var list<string> */
    public const array MATCHED_OPTIONAL_KEYS = ['port', 'sslmode', 'sslcert', 'sslkey', 'sslrootcert'];

    /** @var list<string> */
    public const array FORBIDDEN_CONNECTION_KEYS = ['connect_via_database', 'connect_via_port', 'search_path', 'schema', 'server_options'];

    /** @var list<string> */
    public const array STRIPPED_ROUTING_KEYS = ['url', 'read', 'write', ...self::FORBIDDEN_CONNECTION_KEYS];

    /** @var list<string> */
    public const array FORBIDDEN_OPTION_KEYS = [
        'driver',
        'url',
        ...self::REQUIRED_ROUTE_KEYS,
        'port',
        'read',
        'write',
        ...self::FORBIDDEN_CONNECTION_KEYS,
        'prefix',
        'sslmode',
        'sslcert',
        'sslkey',
        'sslrootcert',
    ];

    /** @var list<string> */
    public const array CENTRAL_DEFAULTS = [
        'application_name',
        'charset',
        'isolation_level',
        'prefix',
        'prefix_indexes',
        'synchronous_commit',
        'timezone',
    ];

    public static function hasNonPersistentPdoOptions(mixed $rawOptions): bool
    {
        if ($rawOptions === null) {
            return true;
        }

        return is_array($rawOptions)
            && (! array_key_exists(PDO::ATTR_PERSISTENT, $rawOptions) || $rawOptions[PDO::ATTR_PERSISTENT] === false);
    }

    /** @return array<int|string, mixed> */
    public static function nonPersistentPdoOptions(mixed $rawOptions): array
    {
        if ($rawOptions === null) {
            return [PDO::ATTR_PERSISTENT => false];
        }

        if (! self::hasNonPersistentPdoOptions($rawOptions)) {
            throw new TenantFailure('facility_configuration');
        }

        /** @var array<int|string, mixed> $options */
        $options = $rawOptions;
        $options[PDO::ATTR_PERSISTENT] = false;

        return $options;
    }

    /** @param array<string, mixed> $options */
    public static function assertNoForbiddenOptionKeys(array $options): void
    {
        foreach (self::FORBIDDEN_OPTION_KEYS as $key) {
            if (array_key_exists($key, $options)) {
                throw new InvalidArgumentException('routing keys in options');
            }
        }
    }

    /** @param array<string, mixed> $route */
    public static function assertRouteCredentials(array $route): void
    {
        foreach (self::REQUIRED_ROUTE_KEYS as $key) {
            $value = $route[$key] ?? null;
            if (! is_string($value) || $value === '') {
                throw new InvalidArgumentException('unsupported_capability');
            }
        }
    }

    /** @param array<string, mixed> $effectiveConfig */
    public static function assertNoForbiddenConnectionKeys(array $effectiveConfig): void
    {
        foreach (self::FORBIDDEN_CONNECTION_KEYS as $forbidden) {
            if (array_key_exists($forbidden, $effectiveConfig)) {
                throw new TenantFailure('facility_configuration');
            }
        }
    }

    /** @param array<string, mixed> $effectiveConfig */
    public static function assertConnectionMatchesDescriptor(array $effectiveConfig, ResourceDescriptor $descriptor): void
    {
        self::assertNoForbiddenConnectionKeys($effectiveConfig);

        self::nonPersistentPdoOptions($descriptor->route['options'] ?? null);
        self::nonPersistentPdoOptions($descriptor->options['options'] ?? null);

        foreach (self::REQUIRED_ROUTE_KEYS as $key) {
            if (! isset($effectiveConfig[$key], $descriptor->route[$key]) || $effectiveConfig[$key] !== $descriptor->route[$key]) {
                throw new TenantFailure('facility_configuration');
            }
        }
        foreach (self::MATCHED_OPTIONAL_KEYS as $key) {
            if (($effectiveConfig[$key] ?? null) !== ($descriptor->route[$key] ?? null)) {
                throw new TenantFailure('facility_configuration');
            }
        }
    }

    public static function validatePort(mixed $port): int
    {
        if ((! is_int($port) && (! is_string($port) || preg_match('/\A[0-9]+\z/D', $port) !== 1))
            || (int) $port < 1 || (int) $port > 65535) {
            throw new TenantFailure('facility_configuration');
        }

        return (int) $port;
    }
}
