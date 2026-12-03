# Failure handling

Tenant follows one rule: **if the outcome is not proven, stop**. It never guesses, retries a physical
effect blindly, or continues tenant work in a process whose state it can no longer trust.

## Three kinds of failure

| Kind | Examples | What happens | What you do |
| --- | --- | --- | --- |
| Refused before any effect | `denied`, `scope_required`, `binding_mismatch`, `stale_route`, `unsupported_profile` | Nothing was entered. A typed `TenantFailure` is thrown. | Return the mapped HTTP problem or fail the job. Retry only codes marked retryable. |
| Failed transition | A participant's `prepare()`/`activate()` throws, or binding verification fails | Every started participant is restored in reverse order; observers get `activation_failed`; the previous context stays published. | Same as above. The process is still healthy. |
| Unprovable state | A restore step fails, a frame leaks, a guarded lease outlives its frame | The runtime poisons itself (`RuntimePoisoned`). | Nothing in-process. The boundary stops the worker and the supervisor starts a fresh one. |

## Process boundary

The HTTP boundary (`ContextRequestBoundary`) and the queue boundary check the runtime after each request or
job. If it is poisoned, or the context after the work differs from the context before it,
`ProcessBoundary::stop()`:

1. writes `tenant boundary stopped pid=…` to the error log;
2. under PHP-FPM, sends `SIGKILL` to its own worker so no shutdown handler can run more code;
3. otherwise exits with status `70`.

Run workers under a supervisor (systemd, Supervisor, Kubernetes, `php-fpm`'s own master) that restarts
them. Treat exit code `70` as "replaced on purpose", not as a crash to page on, but do alert on a rising
rate.

For queued jobs, the boundary checks for poison **before** Laravel acknowledges or fails the job, so a job
that ran in a poisoned process is neither deleted nor sent to its failure callback; the queue redelivers it
to a healthy worker once the driver's visibility timeout or retry policy releases it.

## PostgreSQL effects

The PostgreSQL owner applies the same rule to databases:

- Every effect is journalled before it starts (`accepted` → `running`). If the reply is lost, the row stays
  `unknown` and blocks other writers on that target.
- `reconcile()` settles an `unknown` operation only after the original backend (PID and start time) is
  gone and the physical result can be observed. If it cannot be proven, the operation stays `unknown`.
- A provisioned database that was never activated is compensated with `dropUnactivated()`, which records a
  `drop_unactivated` operation, verifies the database's OID and marker under both fences, and only then
  issues `DROP DATABASE`.
- Resources whose state cannot be proven become `quarantined`. Only the [recovery](./recovery) flow
  reopens them.

See [Processes](../development/processes) for the sequence diagrams.

## Keep your own handling simple

- Catch `TenantFailure` at the edge (controller, job handler) and map it with `TenantErrorCode`; do not
  catch it inside tenant work to carry on.
- Never catch `RuntimePoisoned`, `ContextRestoreFailed` or `FrameLeak` to continue.
- Log `reason()` and the observation correlation ID; exception messages are not part of the contract.
