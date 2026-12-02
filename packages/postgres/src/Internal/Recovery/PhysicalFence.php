<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Recovery;

use Closure;
use Illuminate\Database\Connection;
use Packman\Attributes\Internal;
use Tenant\Postgres\Exceptions\OperationUnknown;
use Tenant\Postgres\Exceptions\ResourceQuarantined;
use Tenant\Postgres\Internal\Database\DbRow;
use Throwable;

/** Runs a physical operation under a session advisory lock keyed by the target database; the work can re-check that the same backend still holds it. */
#[Internal]
final readonly class PhysicalFence
{
    public function __construct(private Connection $connection) {}

    /**
     * @template T
     *
     * @param  Closure(Closure(): void): T  $work
     * @return T
     */
    public function run(string $database, Closure $work): mixed
    {
        return $this->runKey('tenant:physical:'.$database, $work);
    }

    /**
     * Fence a secondary target session using the physical lock on distinct servers or a target-session lock on the same server.
     *
     * @template T
     *
     * @param  Closure(Closure(): void): T  $work
     * @return T
     */
    public static function runTarget(Connection $target, Connection $catalog, string $database, Closure $work): mixed
    {
        if ($target === $catalog) {
            return $work(static function (): void {});
        }

        if (self::sameServer($target, $catalog)) {
            return new self($target)->runKey('tenant:physical-target:'.$database, $work);
        }

        return new self($target)->run($database, $work);
    }

    public static function sameServer(Connection $left, Connection $right): bool
    {
        $leftConfig = DbRow::configMap($left);
        $rightConfig = DbRow::configMap($right);
        $leftPort = $leftConfig['port'] ?? 5432;
        $rightPort = $rightConfig['port'] ?? 5432;

        return ($leftConfig['host'] ?? null) === ($rightConfig['host'] ?? null)
            && (is_int($leftPort) || is_string($leftPort))
            && (is_int($rightPort) || is_string($rightPort))
            && (int) $leftPort === (int) $rightPort;
    }

    /**
     * Verify that the given advisory lock key is currently held by the active backend on the connection.
     */
    public static function isAdvisoryLockHeld(Connection $connection, string $key): bool
    {
        $held = DbRow::raw(DbRow::expect($connection->selectOne("SELECT EXISTS (SELECT 1 FROM pg_locks WHERE locktype='advisory' AND pid=pg_backend_pid() AND granted AND objsubid=1 AND classid=((hashtextextended(?,0) >> 32) & 4294967295)::oid AND objid=(hashtextextended(?,0) & 4294967295)::oid) AS held", [$key, $key])), 'held');

        return in_array($held, [true, 't', 1], true);
    }

    /**
     * @template T
     *
     * @param  Closure(Closure(): void): T  $work
     * @return T
     */
    public function runKey(string $key, Closure $work): mixed
    {
        if ($this->connection->transactionLevel() !== 0) {
            throw new OperationUnknown('Physical operation requires a nontransactional session.');
        }
        $pdo = $this->connection->getPdo();
        $pid = DbRow::raw(DbRow::expect($this->connection->selectOne('SELECT pg_backend_pid() AS pid')), 'pid');
        $acquired = DbRow::raw(DbRow::expect($this->connection->selectOne('SELECT pg_try_advisory_lock(hashtextextended(?,0)) AS locked', [$key])), 'locked');
        if (! in_array($acquired, [true, 't', 1], true)) {
            throw new ResourceQuarantined('Physical target is fenced by another backend.');
        }
        $fence = function () use ($pdo, $pid, $key): void {
            if ($this->connection->getPdo() !== $pdo || DbRow::raw(DbRow::expect($this->connection->selectOne('SELECT pg_backend_pid() AS pid')), 'pid') !== $pid) {
                throw new OperationUnknown('Physical session lost; outcome unknown.');
            }
            if (! self::isAdvisoryLockHeld($this->connection, $key)) {
                throw new OperationUnknown('Physical fence lost; outcome unknown.');
            }
        };
        try {
            $fence();

            return $work($fence);
        } finally {
            try {
                if ($this->connection->getPdo() === $pdo) {
                    $this->connection->select('SELECT pg_advisory_unlock(hashtextextended(?,0))', [$key]);
                }
            } catch (Throwable) {
            }
        }
    }
}
