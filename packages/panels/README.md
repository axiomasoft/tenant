# Tenant panels (`axiomasoft/tenant-panels`)

Runs Packman panel entry inside the host's Tenant runtime. It adds no resource owner, no current-tenant
store, no Filament dependency and no authorization policy of its own.

```bash
composer require axiomasoft/tenant-panels
```

Bind a `Tenant\Panels\Contracts\PanelScopeResolver` that maps the active context to a Packman scope,
then call `PanelTenant::run()` (enter a context and admit the panel) or `PanelTenant::admit()` (inside an
HTTP request already wrapped by `ContextRequestBoundary`). Guide: [Panels](https://github.com/axiomasoft/tenant/blob/main/docs/guides/panels.md).

MIT licensed.
