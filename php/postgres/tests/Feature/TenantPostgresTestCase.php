<?php

declare(strict_types=1);

namespace Tenant\Postgres\Tests\Feature;

use Illuminate\Database\DatabaseManager;
use Override;
use Packman\PackmanServiceProvider;
use Packman\Schema\Laravel\SchemaServiceProvider;
use Packman\Schema\Testing\MigratesSchemaSets;
use Packman\Testkit\PackageTestCase;
use Tenant\Postgres\TenantPostgresServiceProvider;

abstract class TenantPostgresTestCase extends PackageTestCase
{
    use MigratesSchemaSets {
        migrateSchemaSets as public;
    }

    /**
     * Testbench flushes the container but leaves PDO handles reachable from static
     * resolvers, so every PostgreSQL test used to strand one backend until the
     * process exited and long runs hit max_connections.
     */
    #[Override]
    protected function tearDown(): void
    {
        if ($this->app !== null) {
            $db = $this->app->make(DatabaseManager::class);
            foreach (array_keys($db->getConnections()) as $name) {
                $db->disconnect($name);
            }
        }
        parent::tearDown();
    }

    /** @return list<class-string> */
    #[Override]
    protected function getPackageProviders($app): array
    {
        return [
            PackmanServiceProvider::class,
            SchemaServiceProvider::class,
            TenantPostgresServiceProvider::class,
        ];
    }
}
