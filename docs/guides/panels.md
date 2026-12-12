# Panels

`axiomasoft/tenant-panels` admits [Packman panel](https://github.com/axiomasoft/packman) entry inside the
host's Tenant runtime. It adds no resource owner, no second current-tenant store, no Filament dependency
and no authorization policy of its own.

## Set up

The provider registers `Tenant\Panels\PanelTenant` lazily. The host supplies:

- `TenantRuntime`, from the Laravel adapter or your own composition;
- Packman's `PanelRegistry` and `PanelAdmitter`, normally backed by a host `PanelAdmissionGate`;
- a `Tenant\Panels\Contracts\PanelScopeResolver` that maps the active context to Packman's `ScopeRef`.

The resolver maps the context that is already active. It must not switch tenants or read request input.
`global` and `system` are reserved for central contexts. No default resolver is installed, because each
host owns its authorization identity model.

Mark panels that need a tenant with Packman's `->tenantMode(TenantMode::Required)`. `TenantMode::None`
does not select central automatically; the caller still passes an explicit selection.

## Sharing the current scope

`Tenant\Runtime\RuntimeScopeResolver` reads `TenantRuntime::current()` on every call.
Applications can give Packman and other consumers the same view without opening a second frame.

```php
use Packman\Context\Contracts\ContextResolverInterface;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Panels\Contracts\PanelScopeResolver;
use Tenant\Panels\RuntimePanelScopeResolver;
use Tenant\Runtime\RuntimeScopeResolver;

$this->app->scoped(RuntimeScopeResolver::class, static fn ($app) =>
    new RuntimeScopeResolver($app->make(TenantRuntime::class), namespace: 'org')
);
$this->app->alias(RuntimeScopeResolver::class, ContextResolverInterface::class);
$this->app->scoped(PanelScopeResolver::class, RuntimePanelScopeResolver::class);
```

| Published state | Default scope | With `namespace: 'org'` |
| --- | --- | --- |
| Active `org`, ID `007` | `org:007` | `007` |
| Active `other`, ID `007` | `other:007` | Refused |
| Active `org`, ID `global` or `system` | Qualified ID | Refused |
| Explicit central | `global` | `global` |
| Missing | Refused | Refused |

Refused projections throw `ScopeUnavailableException`. Single installations use their active identity.
Choose the local form only when the receiving stores already use the same IDs in one namespace.
Changing the encoding changes authorization, queue and cache keys. Check each destination's length
and character limits before switching.

The optional `RuntimePanelScopeResolver` uses the same projection on the verified panel frame.
For panel-specific keys implement `PanelScopeResolver` instead. The bridge is scoped to the
request or job, so a resident worker can replace a host binding between executions.
With the corresponding consumer adapters installed, choose `AzGuard\Tenancy\PackmanTenantResolver`
for a host-owned panel tenant, `Vaulter\Tenancy\PackmanTenantResolver` for `vaulter.tenancy.resolver`
and `Chatom\Spaces\PackmanTenantContext` for `chatom.tenancy.context`. Each is opt-in.
Enter the trusted Tenant frame before request middleware or queue processing. The adapters
only read it. Membership, database isolation and job restoration remain host responsibilities.

## Run through a panel

```php
use Packman\Panels\Data\Admission\AdmissionResult;
use Tenant\Panels\PanelTenant;

$result = app(PanelTenant::class)->run(
    panelId: 'workspace',
    selection: $trustedSelection,
    subject: $user,
    purpose: new Purpose('host:panel'),
    callback: fn (ContextState $context, AdmissionResult $admission) => $context->context?->identity->id,
);
```

Before activation, an unknown panel, a central selection for a required-tenant panel, or an incomplete or
undeclared child scope (`scopeType`/`scopeId`) is refused with `ContextDenied`. After activation, Packman
admission checks membership, roles and entry permission, so tenant-local policy queries run against the
right resource. A denial or an exception restores the outer frame through the same runtime.

Admission is checked on every entry. It is not an authorization grant for the individual actions inside
the panel.

## Inside an HTTP request

When the request already runs inside `ContextRequestBoundary::send()`, admit against the active frame:

```php
$admission = app(PanelTenant::class)->admit('workspace', $user);
```

A missing context fails with `ScopeRequired`; a denial or a scope that does not match fails with
`ContextDenied`. Translate those to HTTP responses in your middleware.
