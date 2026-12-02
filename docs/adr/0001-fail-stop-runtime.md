# ADR 0001: Fail-stop runtime

- Status: accepted
- Date: 2026-12-02

## Context

A PHP worker serves many requests and jobs for different resources. If switching back from one
resource's context fails part way, the process may hold connections, cache prefixes, sessions or files of
the wrong resource. Recovering in-process would require proving that every adapter returned to a clean
state, which cannot be done in general.

## Decision

- Activation failures roll back: every started participant is restored and the previous context stays
  published.
- Restore failures and frame leaks poison the runtime. A poisoned runtime refuses all further work.
- The HTTP and queue boundaries stop a poisoned process (`exit(70)`, or `SIGKILL` of the FPM worker)
  before any response termination, acknowledgement or failure callback. The supervisor replaces it.
- The PostgreSQL owner applies the same rule to physical effects: unproven outcomes stay `unknown` or
  `quarantined` until reconciled by proof.

## Consequences

- Hosts must run workers under a supervisor and treat exit status 70 as an intentional replacement.
- A rare restore failure costs one process restart instead of risking cross-tenant data exposure.
- Application code must not catch `RuntimePoisoned` to continue.
