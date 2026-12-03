# HTTP requests

`Tenant\Laravel\Http\ContextRequestBoundary` runs a whole request inside one tenant frame: selection,
activation, kernel handling, response delivery, kernel termination and restoration.

```php
// public/index.php
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Laravel\Http\ContextRequestBoundary;

$boundary = new ContextRequestBoundary(
    $app->make(TenantRuntime::class),
    $app,
    $selectTenant, // Closure(Request): Selection, your trusted routing and admission
);
$boundary->send(Request::capture(), $app->make(Kernel::class));
```

- `send()` keeps streamed responses, downloads and `terminate()` inside the frame. Do not send or
  terminate the response again outside the boundary.
- `handle()` returns a materialized response. It refuses `StreamedResponse` and `BinaryFileResponse`
  with `tenant.unsupported_capability`; use `send()` for those.
- The boundary clears resident authentication and session state before selection and again after
  success or failure, including failures before the frame was entered.
- If the runtime is poisoned after the request, the process stops: it logs
  `tenant boundary stopped pid=…` and exits with status 70 (under PHP-FPM it sends itself `SIGKILL`). Your
  process supervisor starts a clean worker; no exception handler can resume the poisoned one.

The selection closure decides which tenant the request belongs to, for example from the host name. It is
the only place that reads request input for that purpose; facilities never do.

## Resource-scoped sessions

When sessions belong to a tenant resource, add `Tenant\Laravel\Http\ScopeSessionToResource` to the
middleware stack after `StartSession` and before authentication and admission. On the first request it
invalidates the session, regenerates the CSRF token and stores the identity namespace, resource reference
and incarnation under the `tenant.resource` key. A session bound to another resource is invalidated and the
request fails with HTTP 403.
