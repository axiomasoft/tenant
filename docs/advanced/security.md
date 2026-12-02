# Security model

Tenant isolates **runtime state** between resources. It does not decide who may use a resource; your
`ContextResolver` and `Admission` callbacks do.

## Trust boundaries

| Input | Trusted? | Protection |
| --- | --- | --- |
| Request data (host name, header, route) | No | Only your resolver turns it into a `Selection`; Tenant re-checks that the resolved context matches the selection. |
| Queue payloads | No | Signed with HMAC-SHA256 using the `QueueRegistry` key (at least 32 bytes). The worker verifies the signature, the producer, handler and purpose before entering a frame. |
| Route descriptors for the runtime verifier | No | Ed25519 signatures checked against `trustedKeys`. |
| Template manifests | No | Ed25519 signatures checked against the template trust keys. |
| Wire contexts | No | Strict JSON with size, depth and duplicate-key limits; see [Wire format](../reference/wire-format). |

## What the runtime guarantees

- **One context at a time per process.** Frames nest in LIFO order and are bound to the fiber that created
  the runtime. Concurrent entry fails with `tenant.concurrent_entry`.
- **No handle crosses a frame.** Database connections, cache stores, file handles and streams are guarded by
  a generation check; a handle from an earlier frame throws `tenant.stale_handle`, and an open lease blocks
  the next transition.
- **No partial state.** A failed activation is rolled back; a failed restore poisons the runtime and the
  process is stopped (see [Failure handling](./failure-handling)).
- **No resident request state.** The HTTP boundary flushes session stores after each request.
- **Storage stays inside the resource.** The guarded filesystem refuses `path()` (`tenant.unsupported_capability`)
  so code cannot obtain an absolute path to escape the resource directory.

## PostgreSQL

- The runtime role must not be a superuser or have `CREATEDB`, `CREATEROLE`, `REPLICATION` or `BYPASSRLS`,
  directly or through any role it can reach. It must not be able to create objects in the database or the
  `public` schema, or modify `public.tenant_binding`. The verifier checks this on every verification and
  refuses the binding otherwise.
- The marker binds each database to its resource, incarnation and recovery generation, so a stale route or
  a database restored from an old backup is refused.
- Persistent PDO connections are refused; every guarded connection pins its own `search_path`, with
  `pg_temp` last.
- Resource references and binding values are opaque identifiers; DSNs are rejected, and receipts never
  contain paths, credentials or signed URLs.

## Your responsibilities

- Authorize the selection in your resolver (membership, plan, suspension). Tenant only checks consistency.
- Keep the queue signing key, route signing key and template keys out of the repository and rotate them
  through configuration.
- Run workers under a supervisor so a stopped process is replaced.
- Give the runtime role only `CONNECT` and the data privileges your application needs.

## Reporting vulnerabilities

See [`SECURITY.md`](https://github.com/axiomasoft/tenant/blob/main/SECURITY.md).
