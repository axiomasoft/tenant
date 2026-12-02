# Laravel host setup

This guide sets up the `laravel-scoped` profile, where the application keeps its own Eloquent
connections and Tenant manages the context plus cache, session and storage. For a database per tenant, see
[Laravel profiles](../concepts/profiles) and [PostgreSQL owner](./postgres).

## 1. Configure

```php
// config/tenant.php
return [
    'runtime_profile' => 'laravel-scoped',
    'central_connection' => 'central',
    'cache_stores' => ['tenant'],
    'central_cache_stores' => ['central'],
    'facilities' => [
        'database' => false,   // the host owns its connections
        'cache' => true,
        'session' => true,
        'storage' => true,
    ],
    'shared' => [
        'database' => ['owner' => 'host:eloquent', 'purpose' => 'host:row-isolation'],
    ],
];
```

Every disabled facility needs a `shared` entry that names its owner and purpose. The entry records who is
responsible; it does not make sharing safe. The cache stores and the central connection must exist in the
host's `cache.stores` and `database.connections`. All keys are described in the
[configuration reference](../reference/configuration).

## 2. Bind the resolver

Bind `Tenant\Contracts\Context\ContextResolver` in a service provider's `register()` method. The resolver
authorizes the selection, maps the identity to a resource and returns the facets the enabled facilities
need. For `laravel-scoped`, cache, session and storage read a `ScopeDescriptor` from the
`tenant:resource` facet.

```php
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Data\Context\{ContextState, FacetBindings, IsolationContext, Purpose, ResolvedIsolation, Selection};
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Enums\IsolationMode;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Laravel\Data\ScopeDescriptor;

$this->app->singleton(ContextResolver::class, fn () => new class($this->app->make(Organizations::class)) implements ContextResolver {
    public function __construct(private Organizations $organizations) {}

    public function resolve(Selection $selection, Purpose $purpose): ResolvedIsolation
    {
        if ($selection->mode === IsolationMode::Central) {
            return new ResolvedIsolation(ContextState::central(), new FacetBindings([]));
        }

        $org = $this->organizations->find($selection->identity?->id) ?? throw new ContextDenied;
        // Authorize the current subject for $purpose here; throw ContextDenied to refuse.

        return new ResolvedIsolation(
            ContextState::active(new IsolationContext(
                $selection->mode,
                $selection->identity,
                $selection->expectedProfile,
                new BindingExpectation('org:'.$org->id, (string) $org->incarnation, '1'),
                $selection->extensions,
            )),
            new FacetBindings(['tenant:resource' => new ScopeDescriptor(
                prefix: 'org:'.$org->id.':',
                durableRoot: storage_path('tenants/'.$org->id.'/durable'),
                ephemeralRoot: storage_path('tenants/'.$org->id.'/ephemeral'),
                sessionRoot: storage_path('tenants/'.$org->id.'/session'),
            )]),
        );
    }
});
```

`ScopeDescriptor` requires a prefix that ends with `:` and is not just `:`, and absolute roots without
`..` segments. Prefixes of resources that share a cache backend must not overlap: use a fixed namespace,
a delimiter-free resource ID and a final colon, such as `org:42:`.

## 3. Run tenant work

Inject `Tenant\Contracts\Runtime\TenantRuntime` (or the `Tenant\Tenant` facade class) and run work in a
frame:

```php
$runtime->run(
    Selection::tenant(new IsolationIdentity('org', '42'), new ProfileRef('laravel-scoped', 1)),
    new Purpose('reports:monthly'),
    fn (ContextState $state) => Report::monthly(),
);
```

Inside the frame, the `tenant` cache stores, the session and the `tenant.storage` binding
(`Tenant\Laravel\Contracts\Storage\ResourceStorage`) are scoped to the resource. Handles obtained in one
frame throw `StaleHandle` if they are used after the frame changes.

For HTTP and queues, use the boundaries instead of calling `run()` yourself: [HTTP requests](./http),
[Queued jobs](./queues).

## 4. Check the setup

```sh
php artisan packman:doctor
```

The Tenant check reports configuration errors, a missing central connection, unsafe queue
`after_commit` settings and missing tenant cache stores.

## Extending the composition

Bindings such as `tenant.compose`, `tenant.services`, `tenant.decorate`, `tenant.observers` and
`tenant.diagnostics` let the host add participants, decorate the runtime or observe transitions. Register
them in `register()`; they are read once when the runtime is built. See
[Container bindings](../reference/bindings).
