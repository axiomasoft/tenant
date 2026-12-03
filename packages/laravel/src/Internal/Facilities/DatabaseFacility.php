<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Facilities;

use Illuminate\Database\DatabaseManager;
use Illuminate\Support\ConfigurationUrlParser;
use InvalidArgumentException;
use LogicException;
use Packman\Attributes\Internal;
use PDO;
use RuntimeException;
use Tenant\Contracts\Runtime\Facility;
use Tenant\Contracts\Runtime\FrameState;
use Tenant\Contracts\Runtime\PhaseContext;
use Tenant\Contracts\Runtime\RestoreContext;
use Tenant\Data\Composition\CapabilityId;
use Tenant\Enums\ContextKind;
use Tenant\Exceptions\Context\UnsupportedProfile;
use Tenant\Laravel\Data\ResourceDescriptor;
use Tenant\Laravel\Enums\RuntimeProfile;
use Tenant\Laravel\Internal\Configuration\FrameworkConfig;

/** @internal URL/replica stripping and exact restoration, with frame-local state. */
#[Internal]
final readonly class DatabaseFacility implements Facility
{
    /** @var list<string> */
    private const array STRIPPED_ROUTING = ['url', 'read', 'write', 'connect_via_database', 'connect_via_port', 'search_path', 'schema', 'server_options'];

    /** @var list<string> */
    private const array CENTRAL_DEFAULTS = ['application_name', 'charset', 'isolation_level', 'prefix', 'prefix_indexes', 'synchronous_commit', 'timezone'];

    public function __construct(private DatabaseManager $databases, private FrameworkConfig $config, private string $central) {}

    public function prepare(PhaseContext $context, FrameState $state): void
    {
        $state->put('default', $this->databases->getDefaultConnection());
        $state->put('config', $this->config->get('database.connections.tenant'));
        $state->put('captured', true);
    }

    public function activate(PhaseContext $context, FrameState $state): void
    {
        if ($context->candidate()->kind !== ContextKind::Active) {
            $this->config->set('database.connections.tenant', ['driver' => 'tenant-guarded-pgsql']);
        } else {
            if ($context->candidate()->context?->profile->id !== RuntimeProfile::PgDatabase->value) {
                throw new UnsupportedProfile;
            }
            $facet = $context->require(new CapabilityId('tenant:database'));
            if (! $facet instanceof ResourceDescriptor) {
                throw new InvalidArgumentException('unsupported_capability');
            }
            $base = (new ConfigurationUrlParser)->parseConfiguration($this->config->map('database.connections.'.$this->central));
            $this->config->set('database.connections.tenant', $this->tenantRoute($facet, $base));
        }
        $this->databases->purge('tenant');
        // Default tenant IO must refuse even in Missing/Central; central callers name their port.
        $this->databases->setDefaultConnection('tenant');
    }

    public function restore(RestoreContext $context, FrameState $state): void
    {
        if ($state->get('captured') !== true) {
            return;
        }
        $this->databases->purge('tenant');
        $this->config->set('database.connections.tenant', $state->get('config'));
        $default = $state->get('default');
        if (! is_string($default)) {
            throw new LogicException('Invalid database snapshot');
        }
        $this->databases->setDefaultConnection($default);
    }

    public function verify(RestoreContext $context, FrameState $state): void
    {
        if ($state->get('captured') === true && ($this->config->get('database.connections.tenant') !== $state->get('config') || $this->databases->getDefaultConnection() !== $state->get('default'))) {
            throw new RuntimeException('database restore mismatch');
        }
    }

    /**
     * @param  array<string, mixed>  $base
     * @return array<string, mixed>
     */
    private function tenantRoute(ResourceDescriptor $facet, array $base): array
    {
        foreach (['host', 'database', 'username', 'password'] as $key) {
            $value = $facet->route[$key] ?? null;
            if (! is_string($value) || $value === '') {
                throw new InvalidArgumentException('unsupported_capability');
            }
        }
        $defaults = array_intersect_key($base, array_flip(self::CENTRAL_DEFAULTS));
        $route = array_diff_key(array_replace($defaults, $facet->route, $facet->options), array_flip(self::STRIPPED_ROUTING));
        if (array_key_exists('options', $route)) {
            $pdoOptions = $route['options'];
            if (! is_array($pdoOptions)
                || (array_key_exists(PDO::ATTR_PERSISTENT, $pdoOptions) && $pdoOptions[PDO::ATTR_PERSISTENT] !== false)) {
                throw new InvalidArgumentException('facility_configuration');
            }
        }
        $route['driver'] = 'tenant-guarded-pgsql';

        return $route;
    }
}
