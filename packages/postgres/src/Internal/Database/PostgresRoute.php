<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Database;

use InvalidArgumentException;
use Packman\Attributes\Internal;
use PDO;

/** The owner profile pins one database and server without connector overrides or persistent PDO. */
#[Internal]
final class PostgresRoute
{
    public static function normalizePort(mixed $port): ?int
    {
        if (! is_int($port) && (! is_string($port) || preg_match('/\A[0-9]+\z/D', $port) !== 1)) {
            return null;
        }

        $port = (int) $port;

        return $port >= 1 && $port <= 65535 ? $port : null;
    }

    /**
     * @param  array<string, mixed>  $left
     * @param  array<string, mixed>  $right
     */
    public static function sameEndpoint(
        array $left,
        array $right,
        bool $matchDatabase = false,
        bool $matchUsername = false,
    ): bool {
        $leftPort = self::normalizePort($left['port'] ?? 5432);
        $rightPort = self::normalizePort($right['port'] ?? 5432);

        if ($leftPort === null || $rightPort === null || $leftPort !== $rightPort) {
            return false;
        }

        if (($left['host'] ?? null) !== ($right['host'] ?? null)) {
            return false;
        }

        if ($matchDatabase && ($left['database'] ?? null) !== ($right['database'] ?? null)) {
            return false;
        }

        if ($matchUsername && ($left['username'] ?? null) !== ($right['username'] ?? null)) {
            return false;
        }

        return true;
    }

    /** @param array<string, mixed> $route */
    public static function isDirect(array $route): bool
    {
        if (($route['driver'] ?? null) !== 'pgsql') {
            return false;
        }

        if (self::hasPersistentPdo($route)) {
            return false;
        }

        return array_all(['url', 'read', 'write', 'connect_via_database', 'connect_via_port'], fn (string $override): bool => ! isset($route[$override]));
    }

    /** @param array<string, mixed> $route */
    public static function hasPersistentPdo(array $route): bool
    {
        if (! array_key_exists('options', $route) || $route['options'] === null) {
            return false;
        }

        $options = $route['options'];
        if (! is_array($options)) {
            return true;
        }

        return array_key_exists(PDO::ATTR_PERSISTENT, $options) && $options[PDO::ATTR_PERSISTENT] !== false;
    }

    /**
     * @param  array<string, mixed>  $route
     * @return array<string, mixed>
     */
    public static function enforceNonPersistent(array $route): array
    {
        if (self::hasPersistentPdo($route)) {
            throw new InvalidArgumentException('Persistent PDO connections (PDO::ATTR_PERSISTENT) are forbidden.');
        }

        $options = is_array($route['options'] ?? null) ? $route['options'] : [];
        $options[PDO::ATTR_PERSISTENT] = false;
        $route['options'] = $options;

        return $route;
    }

    /**
     * Normalize direct route defaults before passing a cluster endpoint to Laravel ConnectionFactory.
     *
     * @param  array<string, mixed>  $route
     * @param  array<string, mixed>|null  $fallbackRoute
     * @return array<string, mixed>
     */
    public static function withConnectionDefaults(array $route, ?array $fallbackRoute = null): array
    {
        $route = self::enforceNonPersistent($route);
        if (! is_string($route['database'] ?? null) || $route['database'] === '') {
            $sameEndpoint = $fallbackRoute !== null && self::sameEndpoint($route, $fallbackRoute);
            $fallbackDb = $sameEndpoint && is_string($fallbackRoute['database'] ?? null) && $fallbackRoute['database'] !== ''
                ? $fallbackRoute['database']
                : 'postgres';
            $route['database'] = $fallbackDb;
        }
        if (! is_string($route['prefix'] ?? null)) {
            $route['prefix'] = '';
        }

        return $route;
    }
}
