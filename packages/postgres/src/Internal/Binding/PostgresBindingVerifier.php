<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Binding;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\PostgresConnector;
use Override;
use Packman\Attributes\Internal;
use PDO;
use PDOException;
use RuntimeException;
use Tenant\Contracts\Verification\ManagementBindingVerifier;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Postgres\Contracts\Lifecycle\RecoveryAnchor;
use Tenant\Postgres\Data\Binding\ClusterRouteCatalog;
use Tenant\Postgres\Data\Binding\PhysicalAccess;
use Tenant\Postgres\Internal\Database\DbRow;
use Tenant\Postgres\Internal\Database\PostgresRoute;
use Tenant\Postgres\Internal\Recovery\AnchorHistory;
use Tenant\Postgres\SchemaSearchPath;
use Throwable;

/** PG management/provisioning owner tenant.binding/1 verification against central tenant_pg_resources. */
#[Internal]
final readonly class PostgresBindingVerifier implements ManagementBindingVerifier
{
    /** @param Closure(object): array<string, mixed> $routeFor Current owner route, never caller-provided credentials.
     *  @param (Closure(array<string, mixed>): PDO)|null $connector */
    public function __construct(
        private Connection $catalog,
        private Closure $routeFor,
        private ?RecoveryAnchor $anchor = null,
        private bool $maintenance = false,
        private ?ClusterRouteCatalog $clusters = null,
        private ?Closure $connector = null,
    ) {}

    #[Override]
    public function verify(BindingVerificationInput $input): VerifiedBinding
    {
        try {
            if (! $input->access instanceof PhysicalAccess) {
                throw new RuntimeException('Invalid physical access.');
            }
            $expected = $input->expected;
            $row = $this->catalog->table('tenant_pg_resources')->where('resource_ref', $expected->resourceRef)->first();
            if ($row === null
                || DbRow::raw($row, 'deleted_at') !== null
                || DbRow::str($row, 'incarnation') !== $expected->incarnation
                || DbRow::str($row, 'route_revision') !== $expected->routeRevision) {
                throw new RuntimeException('Stale catalog binding.');
            }
            $recoveryGeneration = DbRow::str($row, 'recovery_generation');
            if (! $this->maintenance && ! in_array(DbRow::str($row, 'status'), ['ready', 'active'], true)) {
                throw new RuntimeException('Resource admission is closed.');
            }
            if ($this->anchor !== null && AnchorHistory::assertCurrent($this->catalog, $this->anchor) !== $recoveryGeneration) {
                throw new RuntimeException('Recovery anchor mismatch.');
            }
            $route = ($this->routeFor)($row);
            if (! PostgresRoute::isDirect($route)
                || ! PostgresRoute::isDirect($input->access->route)
                || PostgresRoute::enforceNonPersistent($route) !== PostgresRoute::enforceNonPersistent($input->access->route)
                || ($route['database'] ?? null) !== DbRow::str($row, 'database_name')) {
                throw new RuntimeException('Route mismatch.');
            }
            $connectRoute = PostgresRoute::enforceNonPersistent($route);
            if ($this->clusters !== null) {
                $this->assertMatchesClusterCatalog($row, $route);
                $mgmt = $this->clusters->managementRouteFor(DbRow::str($row, 'cluster_id'), DbRow::str($row, 'database_name'));
                $mgmtHost = $mgmt['host'] ?? null;
                if (! is_string($mgmtHost) || $mgmtHost === '') {
                    throw new RuntimeException('Management route host missing.');
                }
                $connectRoute['host'] = $mgmtHost;
                foreach (['sslmode', 'sslcert', 'sslkey', 'sslrootcert'] as $tlsKey) {
                    if (array_key_exists($tlsKey, $mgmt)) {
                        $connectRoute[$tlsKey] = $mgmt[$tlsKey];
                    } else {
                        unset($connectRoute[$tlsKey]);
                    }
                }
            } else {
                $mgmt = DbRow::configMap($this->catalog);
            }
            $connectRoute['port'] = PostgresRoute::normalizePort($mgmt['port'] ?? 5432)
                ?? throw new RuntimeException('Management route port invalid.');
            $pdo = $this->connector !== null
                ? ($this->connector)($connectRoute)
                : (new PostgresConnector)->connect($connectRoute);
            try {
                SchemaSearchPath::default()->apply($pdo);
                PostgresBindingChecks::verifyPdo($pdo, $expected->resourceRef, $expected->incarnation, $recoveryGeneration);
            } finally {
                try {
                    SchemaSearchPath::reset($pdo);
                } catch (Throwable) {
                }
                $pdo = null;
            }

            return new VerifiedBinding($expected, 'tenant-postgres', $recoveryGeneration);
        } catch (Throwable $failure) {
            if ($failure instanceof PDOException) {
                $failure = new RuntimeException('PostgreSQL binding verification failed.');
            }
            throw new BindingMismatch([$failure]);
        }
    }

    /** @param array<string, mixed> $route */
    private function assertMatchesClusterCatalog(object $row, array $route): void
    {
        if ($this->clusters === null) {
            return;
        }

        $cluster = $this->clusters->forCluster(DbRow::str($row, 'cluster_id'));
        $database = DbRow::str($row, 'database_name');
        $candidates = $this->maintenance
            ? [$cluster->runtimeRouteFor($database), $cluster->managementRouteFor($database)]
            : [$cluster->runtimeRouteFor($database)];

        $routeHost = $route['host'] ?? null;
        $routePort = PostgresRoute::normalizePort($route['port'] ?? 5432);
        if (! is_string($routeHost) || $routePort === null) {
            throw new RuntimeException('Route host or port invalid.');
        }

        foreach ($candidates as $candidate) {
            $candidatePort = PostgresRoute::normalizePort($candidate['port'] ?? 5432);
            if ($routeHost === ($candidate['host'] ?? null)
                && $routePort === $candidatePort
                && ($route['database'] ?? null) === ($candidate['database'] ?? null)) {
                return;
            }
        }

        throw new RuntimeException('Route does not match cluster catalog.');
    }
}
