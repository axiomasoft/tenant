# Tenant core (`axiomasoft/tenant`)

The framework-free core of Tenant: identities, selections, composition and the isolation runtime. It
depends only on PHP 8.4+ (`intl`) and `axiomasoft/packman`.

- Value objects: `Selection`, `IsolationIdentity`, `ProfileRef`, `BindingExpectation`, `Purpose`,
  `ContextReference`; enums `IsolationMode`, `ContextKind`, `ParticipantStage`.
- `CompositionBuilder` compiles profiles, participants, services and replacements into a frozen
  `CompiledComposition`.
- `SafeTenantRuntime` (and the `Tenant` facade) runs code in LIFO frames, restores participants in reverse
  order and poisons itself when a restore cannot be proven.
- `RuntimeScopeResolver` exposes the active frame to Packman's `ContextResolverInterface`.
  See [connecting consumers](https://github.com/axiomasoft/tenant/blob/main/docs/guides/panels.md#sharing-the-current-scope).
- `TenantFailure` and `TenantErrorCode` give every failure a stable code, HTTP status and retry flag.

```bash
composer require axiomasoft/tenant
```

Start with the [quick start](https://github.com/axiomasoft/tenant/blob/main/docs/getting-started/quick-start.md), then read
[selections and contexts](https://github.com/axiomasoft/tenant/blob/main/docs/concepts/contexts.md) and [runtime and frames](https://github.com/axiomasoft/tenant/blob/main/docs/concepts/runtime.md).

MIT licensed.
