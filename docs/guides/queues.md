# Queued jobs

Tenant queues **scalar jobs** with a signed `tenant.context/1` reference. Application objects, models and
live connections never enter the payload. The worker re-resolves and re-verifies the reference, and admits
the job again, before the handler runs.

## 1. Register handlers

Bind a `Tenant\Laravel\Queue\QueueRegistry`. Binding it switches the queue integration on.

```php
use Tenant\Data\Context\ProfileRef;
use Tenant\Laravel\Queue\QueueRegistry;

$this->app->singleton(QueueRegistry::class, fn () => new QueueRegistry(
    namespaces: ['org'],                                       // identity namespaces workers accept
    profiles: ['laravel-scoped' => ['version' => 1, 'modes' => ['tenant', 'central']]],
    extensions: [],                                            // type => ['version' => 1, 'refs' => [...]]
    handlers: [
        'invoices:send' => [
            'producer' => 'billing',
            'purposes' => ['billing:invoice'],
            'extensions' => [],                                // "type/version" entries this handler accepts
            'admit' => function (array $data, Purpose $purpose): void { /* re-check the subject and data */ },
            'handle' => function (array $data, Job $job): void { /* do the work */ },
            'failed' => function (array $data, Throwable $error): void { /* optional */ },
        ],
    ],
    key: config('tenant-queue.key'),                           // at least 32 bytes; signs every payload
    centralProfile: new ProfileRef('laravel-scoped', 1),
    centralJobs: [],                                           // exact "Class@method" framework jobs allowed in central
));
```

The registry is frozen: replacing the binding after boot throws `tenant.composition_frozen`.

## 2. Dispatch

```php
use Tenant\Laravel\Queue\{ContextDispatcher, ScalarJob};

$dispatcher = app(ContextDispatcher::class);
$intent = $dispatcher->freezeTenant($reference, new Purpose('billing:invoice'));
$dispatcher->enqueue($intent, new ScalarJob(
    producer: 'billing',
    handler: 'invoices:send',
    data: ['invoice' => 1042],   // scalars and null only
    connection: 'database',      // 'database' or 'sync'
));
```

`$reference` is a `Tenant\Data\Context\ContextReference` built from the active context (see the
[wire format](../reference/wire-format)). `freezeTenant()` validates it and enters it once, so a reference the
producer cannot resolve is refused at dispatch time. `enqueue()` checks the producer, handler and purpose,
runs the handler's `admit` callback inside the target frame, and pushes a signed payload. Use
`freezeCentral()` for work that belongs to the central context.

## 3. Work

The package hooks into Laravel's queue events. For every job, the worker:

1. verifies the signature and the handler registration (`tenant.denied` otherwise);
2. decodes the reference and builds a selection. Unknown profiles are `tenant.unsupported_profile`, unknown
   namespaces `tenant.denied`, unregistered required extensions `tenant.unsupported_extension`;
3. enters the frame, which re-verifies the resource, incarnation and route. A recreated or moved
   resource fails with `tenant.stale_incarnation` or `tenant.stale_route`, and the job is never run
   against the current tenant;
4. calls `admit` again, then `handle`, inside the frame;
5. restores the frame. A poisoned runtime stops the worker before the job is acknowledged.

Framework jobs that are not scalar Tenant jobs run only if they are listed in `centralJobs`, and then in
the central context.

## Required queue configuration

The boot check refuses to start (`tenant.facility_configuration`) unless:

| Key | Value |
| --- | --- |
| `queue.connections.database.driver` | `database` |
| `queue.connections.database.connection` | the `tenant.central_connection` |
| `queue.connections.database.after_commit` | `false` |
| `queue.connections.sync.after_commit` | `false` |
| `queue.failed.database` | the `tenant.central_connection` |

`tenant.central_cache_stores` must name exactly one store; it holds the worker restart signal and other
control state.
