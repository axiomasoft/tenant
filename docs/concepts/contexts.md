# Selections and contexts

Tenant keeps four ideas apart: **who** the work is for (identity), **how** it is isolated (profile and
mode), **where** the data lives (binding) and **why** the work runs (purpose).

## Identity

`Tenant\Data\Context\IsolationIdentity` is a namespace plus an ID, for example `org` / `acme`. Keep the
namespace: two systems can use the same ID for different tenants. Do not concatenate namespace and ID into
one key for consumers with shorter key limits; map explicitly and refuse what does not fit.

## Selection

A `Selection` is what a caller asks for. It is a request to resolve, not proof of access. Create it with a
named constructor:

| Constructor | Mode (`Tenant\Enums\IsolationMode`) | Notes |
| --- | --- | --- |
| `Selection::tenant($identity, $profile, $extensions = [], $binding = null)` | `Tenant` | One tenant out of many. |
| `Selection::single($identity, $extensions = [], $binding = null)` | `Single` | A host-enforced single installation. The profile is always `single`, version 1. |
| `Selection::central($profile)` | `Central` | An explicit control-plane context. It has no identity. |

The optional `BindingExpectation` pins the selection to a known resource. Durable references always pass
one, so a worker refuses a job whose resource has since been recreated or rerouted.

`ExtensionRef` values carry product-specific scalar references (for example a selected city inside an
organization). An extension of type `T` and version `V` is validated by the `ExtensionDecoder` registered
in the composition under the service slot `tenant:extension/T/V`. A required extension without a decoder
is refused with `tenant.unsupported_extension`.

## Purpose

`Purpose` names the operation, such as `billing:invoice`. The resolver uses it for authorization, the
queue registry checks it against each job handler, and observations report it.

## Resolved context

The resolver returns a `ResolvedIsolation`:

- `context`, a `ContextState`, which is what the runtime will publish;
- `facets`, a `FacetBindings` map from capability ID to `FacetAccess`. Facilities read trusted metadata,
  such as a database route or a cache prefix, from here and never from request input.

`ResolvedIsolation` cannot hold `missing`; its constructor throws. For a tenant or single selection the
resolved context must have the same mode, namespace, ID, profile and extensions as the selection.

## Context kinds

`ContextState::$kind` is a `Tenant\Enums\ContextKind`:

| Kind | Meaning |
| --- | --- |
| `Missing` | Nothing is selected. Tenant operations fail with `tenant.missing` (`ScopeRequired`). It never implies central access. |
| `Central` | An explicit central selection for named control-plane facilities. |
| `Active` | A resolved `IsolationContext`: mode, identity, profile, binding and extensions. |

`IsolationContext::$mode` is `Tenant` or `Single`; an active context cannot be central.

## Binding

`BindingExpectation` holds three strings:

| Field | Changes when |
| --- | --- |
| `resourceRef` | Never for a resource; it names the physical resource (for example a database). |
| `incarnation` | The resource is recreated or restored as a new instance. |
| `routeRevision` | The route to the resource changes, for example after a move. |

Profiles that need physical proof name a binding capability. The runtime then asks the
`BindingVerifier` registered under `tenant:binding/default` to verify the expectation against the facet,
before any product-stage participant activates. See [Runtime and frames](./runtime).
