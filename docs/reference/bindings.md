# Container bindings

## Bindings the host provides

| Abstract | Required | Purpose |
| --- | --- | --- |
| `Tenant\Contracts\Context\ContextResolver` | Always | Resolves selections; see [Selections and contexts](../concepts/contexts). |
| `Tenant\Contracts\Verification\RuntimeConnectionVerifier`, `RuntimeBindingVerifier` or `BindingVerifier` | `laravel-pg-database` | Verifies bindings. The first bound contract in this order is used. |
| `Tenant\Laravel\Queue\QueueRegistry` | To use queues | Handler registry and signing key; see [Queued jobs](../guides/queues). |
| `Tenant\Panels\Contracts\PanelScopeResolver` | With panels | Maps the context to a Packman scope. |

## Optional hooks

Bind these in a service provider's `register()` method. The runtime reads them once, when it is first
built; later changes are ignored or refused.

| Binding | Value | Effect |
| --- | --- | --- |
| `tenant.compose` | `Closure(CompositionBuilder $builder, Container $app): void` | Register extra participants and replacements before the composition is compiled. |
| `tenant.services` | list of `['id', 'slot', 'spiVersion', 'service', 'capabilities']` | Extra composition services, for example extension decoders. |
| `tenant.decorate` | `Closure(SafeTenantRuntime $runtime): TenantRuntime` | Wrap the runtime. The decorator must delegate to the given runtime. |
| `tenant.observers` | list of `ObservationSink` | Receive runtime observations. |
| `tenant.diagnostics` | `DiagnosticSink` | Receive reports about failing observers. |

## Bindings the package provides

| Abstract | Concrete |
| --- | --- |
| `Tenant\Runtime\SafeTenantRuntime` | The runtime built from the configuration and hooks (singleton). |
| `Tenant\Contracts\Runtime\TenantRuntime` | The runtime, or the `tenant.decorate` result. |
| `Tenant\Tenant` | Facade class over `TenantRuntime`. |
| `Tenant\Laravel\Configuration\TenantOptions` | The compiled configuration. |
| `tenant.composition` | The `CompiledComposition`. |
| `tenant.storage` | `ResourceStorage` for the active resource (scoped binding). |
| `Tenant\Laravel\Queue\ContextDispatcher` | The signed dispatcher (when `QueueRegistry` is bound). |
| `Tenant\Laravel\Diagnostics\TenantDoctorCheck` | The Packman doctor check. |
| `Tenant\Contracts\Verification\FacetAccessFactory` | `Tenant\Postgres\PhysicalAccessFactory` (from `tenant-postgres`, if not bound). |

Do not rebind runtime services after boot. The queue registry, for example, throws
`tenant.composition_frozen` when replaced.
