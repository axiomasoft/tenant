<?php

declare(strict_types=1);

namespace Tenant\Laravel\Configuration;

use InvalidArgumentException;
use Override;
use Packman\Attributes\Api;
use Packman\Config\Contracts\OptionsFactory;
use Packman\Config\Laravel\ConfigurationValidator;
use Tenant\Laravel\Enums\RuntimeProfile;

/**
 * Immutable compiled configuration snapshot for `axiomasoft/tenant-laravel`.
 */
#[Api(since: '1.0')]
final readonly class TenantOptions implements OptionsFactory
{
    private const string SEARCH_PATH_IDENTIFIER = '/\A[a-z_][a-z0-9_]{0,62}\z/D';

    /**
     * @param  list<string>  $cacheStores
     * @param  list<string>  $centralCacheStores
     * @param  array<string, array{owner: string, purpose: string}>  $shared
     * @param  string|list<string>|null  $databaseSearchPath
     */
    public function __construct(
        public string $centralConnection = 'central',
        public array $cacheStores = ['tenant'],
        public array $centralCacheStores = ['central'],
        public TenantFacilitiesOptions $facilities = new TenantFacilitiesOptions,
        public string $storageDriver = 'local',
        public array $shared = [],
        public RuntimeProfile $runtimeProfile = RuntimeProfile::PgDatabase,
        public string|array|null $databaseSearchPath = null,
    ) {}

    /** @param array<array-key, mixed> $config */
    #[Override]
    public static function fromArray(array $config, string $path = 'tenant'): self
    {
        $validator = new ConfigurationValidator;
        $validator->rejectUnknownKeys(
            $config,
            ['central_connection', 'cache_stores', 'central_cache_stores', 'facilities', 'storage_driver', 'shared', 'runtime_profile', 'database_search_path'],
            $path,
        );
        $config = array_replace([
            'central_connection' => 'central',
            'cache_stores' => ['tenant'],
            'central_cache_stores' => ['central'],
            'facilities' => [],
            'storage_driver' => 'local',
            'shared' => [],
            'runtime_profile' => RuntimeProfile::PgDatabase->value,
            'database_search_path' => null,
        ], $config);

        $centralConnection = $config['central_connection'];

        if (! is_string($centralConnection) || $centralConnection === '' || $centralConnection === 'tenant') {
            $validator->add(path: $path.'.central_connection', message: 'must be a non-empty string distinct from "tenant"');
            $centralConnection = 'central';
        }

        $cacheStores = self::stringList($validator, $path.'.cache_stores', $config['cache_stores'], ['tenant']);
        $centralCacheStores = self::stringList($validator, $path.'.central_cache_stores', $config['central_cache_stores'], ['central']);

        $rawFacilities = $config['facilities'];

        if (! is_array($rawFacilities)) {
            $validator->add(path: $path.'.facilities', message: 'must be an array');
            $rawFacilities = [];
        }

        $storageDriver = $config['storage_driver'];

        if (! is_string($storageDriver) || $storageDriver === '') {
            $validator->add(path: $path.'.storage_driver', message: 'must be a non-empty string');
            $storageDriver = 'local';
        }

        $shared = self::sharedMap($validator, $path.'.shared', $config['shared']);
        $runtimeProfile = is_string($config['runtime_profile']) ? RuntimeProfile::tryFrom($config['runtime_profile']) : null;

        if ($runtimeProfile === null) {
            $validator->add(path: $path.'.runtime_profile', message: 'must be "'.implode('" or "', array_column(RuntimeProfile::cases(), 'value')).'"');
            $runtimeProfile = RuntimeProfile::PgDatabase;
        }

        $databaseSearchPath = null;
        if ($config['database_search_path'] !== null) {
            try {
                $databaseSearchPath = self::parseSearchPath($config['database_search_path']);
            } catch (InvalidArgumentException $exception) {
                $validator->add(path: $path.'.database_search_path', message: $exception->getMessage());
            }
        }

        $validator->failIfAny();

        $facilities = TenantFacilitiesOptions::fromArray($rawFacilities, $path.'.facilities');

        if ($runtimeProfile === RuntimeProfile::Scoped) {
            if ($facilities->database) {
                $validator->add(path: $path.'.facilities.database', message: 'must be false for the laravel-scoped runtime profile');
            }
            if (! isset($shared['database'])) {
                $validator->add(path: $path.'.shared.database', message: 'must declare the host database owner and purpose for the laravel-scoped runtime profile');
            }
            $validator->failIfAny();
        }

        return new self(
            centralConnection: $centralConnection,
            cacheStores: $cacheStores,
            centralCacheStores: $centralCacheStores,
            facilities: $facilities,
            storageDriver: $storageDriver,
            shared: $shared,
            runtimeProfile: $runtimeProfile,
            databaseSearchPath: $databaseSearchPath,
        );
    }

    /** @return non-empty-list<string> */
    public function effectiveDatabaseSearchPath(): array
    {
        if ($this->databaseSearchPath === null) {
            return ['public', 'pg_temp'];
        }

        return self::parseSearchPath($this->databaseSearchPath);
    }

    /** @return non-empty-list<string> */
    private static function parseSearchPath(mixed $value): array
    {
        if (is_string($value)) {
            if (preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                throw new InvalidArgumentException('must not contain control characters');
            }
            $segments = array_map(static fn (string $segment): string => trim($segment, ' '), explode(',', $value));
        } elseif (is_array($value) && array_is_list($value) && $value !== []) {
            $segments = [];
            foreach ($value as $item) {
                if (! is_string($item)) {
                    throw new InvalidArgumentException('must contain only string schema identifiers');
                }
                if (preg_match('/[\x00-\x1f\x7f]/', $item) === 1) {
                    throw new InvalidArgumentException('must not contain control characters');
                }
                $segments[] = $item;
            }
        } else {
            throw new InvalidArgumentException('must be null, a comma-separated string, or a non-empty list of schema identifiers');
        }

        $seen = [];
        $lastIndex = count($segments) - 1;
        foreach ($segments as $index => $segment) {
            if (preg_match(self::SEARCH_PATH_IDENTIFIER, $segment) !== 1) {
                throw new InvalidArgumentException(sprintf('contains invalid PostgreSQL schema identifier "%s"', $segment));
            }
            if (isset($seen[$segment])) {
                throw new InvalidArgumentException(sprintf('must not contain duplicate schema "%s"', $segment));
            }
            if ($segment === 'information_schema' || (str_starts_with($segment, 'pg_') && $segment !== 'pg_temp')) {
                throw new InvalidArgumentException(sprintf('must not reference system schema "%s"', $segment));
            }
            if ($segment === 'pg_temp' && $index !== $lastIndex) {
                throw new InvalidArgumentException('must place pg_temp strictly last');
            }
            $seen[$segment] = true;
        }

        if ($segments === ['pg_temp']) {
            throw new InvalidArgumentException('must include at least one non-temporary schema');
        }

        if ($segments[$lastIndex] !== 'pg_temp') {
            $segments[] = 'pg_temp';
        }

        return $segments;
    }

    /**
     * @param  list<string>  $fallback
     * @return list<string>
     */
    private static function stringList(ConfigurationValidator $validator, string $path, mixed $value, array $fallback): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            $validator->add(path: $path, message: 'must be a list of non-empty strings');

            return $fallback;
        }

        $result = [];

        foreach ($value as $item) {
            if (! is_string($item) || $item === '') {
                $validator->add(path: $path, message: 'must contain only non-empty strings');

                return $fallback;
            }
            if (in_array($item, $result, true)) {
                $validator->add(path: $path, message: 'must not contain duplicate store names');

                return $fallback;
            }

            $result[] = $item;
        }

        return $result;
    }

    /**
     * @return array<string, array{owner: string, purpose: string}>
     */
    private static function sharedMap(ConfigurationValidator $validator, string $path, mixed $value): array
    {
        if (! is_array($value)) {
            $validator->add(path: $path, message: 'must be an associative array');

            return [];
        }

        $validator->rejectUnknownKeys($value, ['database', 'cache', 'session', 'storage'], $path);
        $result = [];

        foreach ($value as $facility => $entry) {
            if (! is_string($facility) || $facility === '') {
                $validator->add(path: $path, message: 'facility keys must be non-empty strings');

                continue;
            }

            if (! is_array($entry)) {
                $validator->add(path: $path.'.'.$facility, message: 'must define non-empty owner and purpose strings');

                continue;
            }

            $validator->rejectUnknownKeys($entry, ['owner', 'purpose'], $path.'.'.$facility);

            if (! is_string($entry['owner'] ?? null) || $entry['owner'] === ''
                || ! is_string($entry['purpose'] ?? null) || $entry['purpose'] === '') {
                $validator->add(path: $path.'.'.$facility, message: 'must define non-empty owner and purpose strings');

                continue;
            }

            $result[$facility] = [
                'owner' => $entry['owner'],
                'purpose' => $entry['purpose'],
            ];
        }

        return $result;
    }
}
