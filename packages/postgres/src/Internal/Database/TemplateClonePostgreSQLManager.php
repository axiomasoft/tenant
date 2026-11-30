<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Database;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Packman\Attributes\Internal;
use RuntimeException;
use Tenant\Exceptions\OperationUnknown;
use Tenant\Postgres\Data\Provisioning\ResourceSnapshot;
use Tenant\Postgres\Internal\Recovery\PhysicalFence;
use Throwable;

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
        $lockKey = 'tenant-template-integrity:'.DbRow::str($template, 'id');
        // Hold the same upstream lock on the DDL session until verification completes.
        $this->connection->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$lockKey]);
        try {
            $template = $this->integrity->assertCurrent($snapshot->templateVersion, $snapshot->clusterId);
            if (DbRow::str($template, 'db_name') !== $templateDatabase) {
                throw new RuntimeException('Template binding changed.');
            }

            return $this->withTargetConnection(fn (Connection $target): bool => PhysicalFence::runTarget($target, $this->connection, $snapshot->databaseName, function (Closure $targetFence) use ($target, $snapshot, $templateDatabase, $lockKey): bool {
                $holdsTargetTemplateLock = $target !== $this->connection && ! PhysicalFence::sameServer($target, $this->connection);
                $targetPdo = $target->getPdo();
                if ($holdsTargetTemplateLock) {
                    $target->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [$lockKey]);
                }

                try {
                    $assertBothFences = function () use ($targetFence, $target, $lockKey, $holdsTargetTemplateLock): void {
                        $this->fence();
                        if (! PhysicalFence::isAdvisoryLockHeld($this->connection, $lockKey)) {
                            throw new OperationUnknown('Catalog template lock lost; outcome unknown.');
                        }
                        $targetFence();
                        if ($holdsTargetTemplateLock && ! PhysicalFence::isAdvisoryLockHeld($target, $lockKey)) {
                            throw new OperationUnknown('Target template lock lost; outcome unknown.');
                        }
                    };

                    $assertBothFences();

                    if ($this->databaseExists($target, $snapshot->databaseName)) {
                        $this->integrity->verifyAccount($snapshot);
                        ($this->verifyBinding)($snapshot);
                        $assertBothFences();

                        return false;
                    }

                    // No automatic CREATE retry: a lost connection may conceal a committed DDL.
                    $assertBothFences();
                    $targetPdo->exec('CREATE DATABASE '.PostgresIdentifier::quote($snapshot->databaseName).' TEMPLATE '.PostgresIdentifier::quote($templateDatabase).' STRATEGY WAL_LOG');
                    $assertBothFences();
                    ($this->stampNewBinding)($snapshot);
                    $assertBothFences();
                    $this->integrity->verifyAccount($snapshot);
                    ($this->verifyBinding)($snapshot);
                    $assertBothFences();

                    return true;
                } finally {
                    if ($holdsTargetTemplateLock) {
                        try {
                            if ($target->getPdo() === $targetPdo) {
                                $target->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$lockKey]);
                            }
                        } catch (Throwable) {
                        }
                    }
                }
            }));
        } finally {
            $this->connection->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$lockKey]);
        }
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
