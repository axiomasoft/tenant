<?php

declare(strict_types=1);

namespace Tenant\Postgres;

use Closure;
use Illuminate\Database\Connectors\PostgresConnector;
use Override;
use Packman\Attributes\Api;
use PDO;
use PDOException;
use RuntimeException;
use Tenant\Contracts\Verification\RuntimeBindingVerifier;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Data\Verification\VerifiedBinding;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Postgres\Data\Binding\PhysicalAccess;
use Tenant\Postgres\Data\Binding\SignedRouteDescriptor;
use Tenant\Postgres\Internal\Database\PostgresRoute;
use Throwable;

use function array_key_exists;
use function hash_equals;
use function time;

/**
 * Runtime HTTP/worker binding verifier operating on signed route descriptors and tenant-local
 * public.tenant_binding with zero central catalog PostgreSQL queries or session advisory locks.
 */
#[Api(since: '1.0')]
final readonly class RuntimePostgresBindingVerifier implements RuntimeBindingVerifier
{
    /**
     * @param  array<string, string>  $trustedKeys  Map of keyId => base64url Ed25519 public key.
     * @param  (Closure(array<string, mixed>): PDO)|null  $connector
     * @param  (Closure(): int)|null  $clock
     * @param  (Closure(): string)|string|null  $expectedRecoveryGeneration
     */
    public function __construct(
        private array $trustedKeys,
        private ?Closure $connector = null,
        private ?Closure $clock = null,
        private Closure|string|null $expectedRecoveryGeneration = null,
    ) {}

    #[Override]
    public function verify(BindingVerificationInput $input): VerifiedBinding
    {
        try {
            if (! $input->access instanceof PhysicalAccess) {
                throw new RuntimeException('Invalid physical access.');
            }

            $signedRoute = $input->access->signedRoute;
            if (! $signedRoute instanceof SignedRouteDescriptor) {
                throw new RuntimeException('Signed route descriptor is required for runtime verification.');
            }

            $now = $this->clock !== null ? ($this->clock)() : time();
            $signedRoute->assertTrusted($this->trustedKeys, $now);

            $rawRoute = $input->access->route;
            if (! PostgresRoute::isDirect($rawRoute) || array_key_exists('server_options', $rawRoute)) {
                throw new RuntimeException('Runtime route must be direct and non-persistent without server_options.');
            }

            if (! $signedRoute->matchesRoute($rawRoute)) {
                throw new RuntimeException('Signed route descriptor does not match runtime endpoint.');
            }

            $expected = $input->expected;
            if ($signedRoute->resourceRef !== $expected->resourceRef) {
                throw new RuntimeException('Signed route resource reference mismatch.');
            }
            if ($signedRoute->incarnation !== $expected->incarnation) {
                throw new RuntimeException('Stale incarnation in signed route descriptor.');
            }
            if ($signedRoute->routeRevision !== $expected->routeRevision) {
                throw new RuntimeException('Stale route revision in signed route descriptor.');
            }

            if ($this->expectedRecoveryGeneration !== null) {
                $expectedGeneration = $this->expectedRecoveryGeneration instanceof Closure
                    ? ($this->expectedRecoveryGeneration)()
                    : $this->expectedRecoveryGeneration;
                if ($expectedGeneration === '' || ! hash_equals($expectedGeneration, $signedRoute->recoveryGeneration)) {
                    throw new RuntimeException('Recovery generation mismatch.');
                }
            }

            $route = PostgresRoute::enforceNonPersistent($rawRoute);
            $pdo = $this->connector !== null
                ? ($this->connector)($route)
                : (new PostgresConnector)->connect($route);

            try {
                $stmt = $pdo->query('SELECT protocol,owner_id,resource_ref,incarnation,recovery_generation FROM public.tenant_binding');
                $markers = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : false;
            } finally {
                $pdo = null;
            }

            $expectedMarker = [
                'protocol' => 'tenant.binding/1',
                'owner_id' => 'tenant-postgres',
                'resource_ref' => $expected->resourceRef,
                'incarnation' => $expected->incarnation,
                'recovery_generation' => $signedRoute->recoveryGeneration,
            ];

            if ($markers !== [$expectedMarker]) {
                throw new RuntimeException('Instance marker mismatch.');
            }

            return new VerifiedBinding($expected, 'tenant-postgres', $signedRoute->recoveryGeneration);
        } catch (Throwable $failure) {
            if ($failure instanceof PDOException) {
                $failure = new RuntimeException('PostgreSQL runtime binding verification failed.');
            }

            throw new BindingMismatch([$failure]);
        }
    }
}
