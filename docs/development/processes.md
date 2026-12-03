# Processes

The diagrams describe the code paths as implemented. Names in `code` are the classes involved.

## Entering and restoring a frame

```mermaid
sequenceDiagram
  autonumber
  participant App as Application
  participant RT as SafeTenantRuntime
  participant Res as ContextResolver
  participant P as Participants
  participant V as BindingVerifier
  participant O as Observers

  App->>RT: run(selection, purpose, callback)
  RT->>RT: refuse if poisoned, in transition, other fiber or open lease
  RT->>Res: resolve(selection, purpose)
  Res-->>RT: ResolvedContext
  RT->>RT: compare mode, identity, profile, extensions, binding
  loop participants in compiled order
    RT->>P: prepare() then activate()
  end
  RT->>V: verify binding (before first product participant)
  RT->>RT: publish context, advance generation
  RT->>O: entered
  RT->>App: callback(state)
  App-->>RT: result or exception
  loop started participants in reverse order
    RT->>P: restore() then verify()
  end
  RT->>RT: re-verify previous binding, publish previous context
  RT->>O: restored
  RT-->>App: result
```

If an activation step fails, the started participants are restored in reverse order and
`activation_failed` is reported. If a restore step fails, the runtime is poisoned:

```mermaid
stateDiagram-v2
  [*] --> Idle
  Idle --> Transition: enter
  Transition --> Active: activation verified
  Transition --> Idle: activation failed (rolled back)
  Active --> Transition: restore
  Transition --> Idle: restore verified
  Transition --> Poisoned: restore failed / frame leak
  Poisoned --> [*]: ProcessBoundary stops the process
```

## HTTP request

```mermaid
sequenceDiagram
  participant FC as Front controller
  participant B as ContextRequestBoundary
  participant RT as TenantRuntime
  participant K as HTTP kernel
  participant PB as ProcessBoundary

  FC->>B: handle(request) / send(request)
  B->>RT: run(selection from resolver)
  RT->>K: handle(request)
  K-->>RT: response
  B->>K: terminate (only if the context is unchanged)
  B->>B: flush session stores
  B->>PB: check()
  alt poisoned or context changed
    PB->>PB: log, SIGKILL under FPM, else exit(70)
  end
  B-->>FC: response
```

## Queued job

```mermaid
sequenceDiagram
  participant D as ContextDispatcher
  participant Q as Queue
  participant W as Worker (QueueContextBoundary)
  participant R as QueueRegistry
  participant RT as TenantRuntime

  D->>RT: freezeTenant(reference, purpose): verify by entering once
  D->>R: enqueue: authorize producer, handler, purpose
  D->>R: admit, inside runtime.run() for the job's context
  D->>Q: push ScalarHandler@fire {wire context, data, HMAC}
  Q->>W: deliver
  W->>R: verify signature and authorize
  W->>RT: enter central frame (worker baseline), then the job's frame
  W->>R: admit (after verified activation, before hydration)
  W->>RT: run(handler)
  W->>W: finished(): check poison, restore frame
  alt restore failed or poisoned
    W->>W: ProcessBoundary::stop() before ACK
  else success
    W->>Q: delete job
  end
```

## PostgreSQL claim

`ProvisioningOwner::claim()` binds a sign-up key to one verified database. It prefers a pooled database
and fills the pool synchronously once when it is empty.

```mermaid
sequenceDiagram
  participant H as Host
  participant C as ClaimWithPool
  participant S as ClaimReceiptStore
  participant P as PendingPool
  participant J as ProvisionJournal
  participant PG as PostgreSQL

  H->>C: claim(intent, key, admission)
  C->>S: claim
  S->>PG: lock key, reserve a pending resource (FOR UPDATE SKIP LOCKED)
  alt pool empty
    S-->>C: PoolExhausted
    C->>P: allocate(intent, key)
    P->>PG: insert resource (provisioning) and attempt (accepted)
    P->>J: execute
    J->>PG: accepted → running
    J->>PG: CREATE DATABASE … TEMPLATE, stamp marker (under fence)
    J->>PG: verify marker → succeeded
    Note over J,PG: lost reply → running stays / becomes unknown
    C->>S: claim again
  end
  S->>PG: verify binding, resource → ready, receipt succeeded
  S-->>H: OperationReceipt
```

## Compensation: dropping an unactivated database

```mermaid
sequenceDiagram
  participant H as Host
  participant U as UnactivatedDrop
  participant Cat as Catalog
  participant T as Target database

  H->>U: dropUnactivated(ref, incarnation, claimKey, admission, oid?)
  U->>Cat: catalog fence, insert drop_unactivated operation (accepted)
  U->>T: target fence, verify OID and marker, check it is still droppable
  U->>Cat: reserve submission (running) unless cancellation requested
  U->>T: DROP DATABASE
  alt observed
    U->>Cat: publish receipt (succeeded / cancelled, effect dropped), release capacity
  else reply lost
    U->>Cat: mark unknown — reconcile later
  end
  U-->>H: OperationReceipt
```

## CI

See [CI](./ci) for the job graph.
