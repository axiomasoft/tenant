<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Database;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Packman\Attributes\Internal;
use RuntimeException;
use Tenant\Postgres\Data\Provisioning\ResourceSnapshot;
use Tenant\Postgres\Internal\Recovery\PhysicalFence;

/**
 * Golden-template clone mechanics on the caller's management connection.
 * The caller must hold the operation/target fence and persist unknown outcomes.
 * Replay verification is deliberately separate from the stamp for a new clone.
 *
 * @internal
 */
#[Internal]
final readonly class TemplateClonePostgreSQLManager
{
    /** @param Closure(ResourceSnapshot): void $verifyBinding
     *  @param Closure(ResourceSnapshot): void $stampNewBinding
     *  @param (Closure(): void)|null $assertFence
     *  @param array<string, mixed>|null $managementRoute
     *  @param (Closure(array<string, mixed>, string): Connection)|null $targetConnectionFactory */
    public function __construct(
        private Connection $connection,
        private TemplateIntegrityVerifier $integrity,
        private Closure $verifyBinding,
        private Closure $stampNewBinding,
        private ?Closure $assertFence = null,
        private ?array $managementRoute = null,
        private ?Closure $targetConnectionFactory = null,
    ) {}

    public function createOrVerify(ResourceSnapshot $snapshot, string $templateDatabase): bool
    {
        PostgresIdentifier::assert($snapshot->databaseName);
        PostgresIdentifier::assert($templateDatabase);
        if ($snapshot->databaseName === $templateDatabase) {
            throw new RuntimeException('Template and target must differ.');
        }
        if ($this->connection->transactionLevel() !== 0) {
            throw new RuntimeException('Clone must run outside a transaction.');
        }

        $this->fence();
        $template = $this->integrity->assertCurrent($snapshot->templateVersion, $snapshot->clusterId);
        $templateId = DbRow::str($template, 'id');
        $targetKey = TemplateIntegrityLock::targetKey($templateId);

        return new PhysicalFence($this->connection)->runKey(TemplateIntegrityLock::catalogKey($templateId), function (Closure $catalogFence) use ($snapshot, $templateDatabase, $templateId, $targetKey): bool {
            TemplateIntegrityLock::assertTargetIdle($this->connection, $targetKey);
            $template = $this->integrity->assertCurrent($snapshot->templateVersion, $snapshot->clusterId);
            if (DbRow::str($template, 'id') !== $templateId || DbRow::str($template, 'db_name') !== $templateDatabase) {
                throw new RuntimeException('Template binding changed.');
            }

            return $this->withTargetConnection(fn (Connection $target): bool => PhysicalFence::runTarget($target, $this->connection, $snapshot->databaseName, function (Closure $targetFence) use ($catalogFence, $target, $snapshot, $templateDatabase, $targetKey): bool {
                $clone = function (Closure $templateFence) use ($catalogFence, $targetFence, $target, $snapshot, $templateDatabase, $targetKey): bool {
                    TemplateIntegrityLock::assertTargetIdle($target, $targetKey);
                    $assertFences = function () use ($catalogFence, $targetFence, $templateFence): void {
                        $this->fence();
                        $catalogFence();
                        $targetFence();
                        $templateFence();
                    };
                    $targetPdo = $target->getPdo();

                    $assertFences();

                    if ($this->databaseExists($target, $snapshot->databaseName)) {
                        $this->integrity->verifyAccount($snapshot);
                        ($this->verifyBinding)($snapshot);
                        $assertFences();

                        return false;
                    }

                    // No automatic CREATE retry: a lost connection may conceal a committed DDL.
                    $assertFences();
                    $targetPdo->exec('CREATE DATABASE '.PostgresIdentifier::quote($snapshot->databaseName).' TEMPLATE '.PostgresIdentifier::quote($templateDatabase).' STRATEGY WAL_LOG');
                    $assertFences();
                    ($this->stampNewBinding)($snapshot);
                    $assertFences();
                    $this->integrity->verifyAccount($snapshot);
                    ($this->verifyBinding)($snapshot);
                    $assertFences();

                    return true;
                };

                return $target === $this->connection
                    ? $clone(static function (): void {})
                    : new PhysicalFence($target)->runKey($targetKey, $clone);
            }));
        });
    }

    /** @param Closure(): void $fence */
    public function usesFence(Closure $fence): bool
    {
        return $this->assertFence === $fence;
    }

    public function usesConnection(Connection $connection): bool
    {
        return $this->connection === $connection;
    }

    private function fence(): void
    {
        if ($this->assertFence !== null) {
            ($this->assertFence)();
        }
    }

    /**
     * @template T
     *
     * @param  Closure(Connection): T  $work
     * @return T
     */
    private function withTargetConnection(Closure $work): mixed
    {
        if ($this->managementRoute === null) {
            return $work($this->connection);
        }

        $catalogConfig = DbRow::configMap($this->connection);
        $route = PostgresRoute::withConnectionDefaults($this->managementRoute, $catalogConfig);
        if (! PostgresRoute::isDirect($route)) {
            throw new RuntimeException('Cluster clone management route must be direct.');
        }

        $routePort = $route['port'] ?? 5432;
        $catalogPort = $catalogConfig['port'] ?? 5432;
        if (($route['host'] ?? null) === ($catalogConfig['host'] ?? null)
            && (is_int($routePort) || is_string($routePort))
            && (is_int($catalogPort) || is_string($catalogPort))
            && (int) $routePort === (int) $catalogPort
            && ($route['database'] ?? null) === ($catalogConfig['database'] ?? null)
            && ($route['username'] ?? null) === ($catalogConfig['username'] ?? null)) {
            return $work($this->connection);
        }

        $target = $this->targetConnectionFactory !== null
            ? ($this->targetConnectionFactory)($route, 'tenant-pg-cluster-clone')
            : new ConnectionFactory(new Container)->make($route, 'tenant-pg-cluster-clone');
        try {
            if ($target->transactionLevel() !== 0) {
                throw new RuntimeException('Cluster clone must run outside a transaction.');
            }

            return $work($target);
        } finally {
            $target->disconnect();
        }
    }

    private function databaseExists(Connection $target, string $name): bool
    {
        return $target->selectOne('SELECT datname FROM pg_database WHERE datname = ?', [$name]) !== null;
    }
}
