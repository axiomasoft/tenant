# Writing participants

A participant is how a package takes part in a tenant switch: it captures state when a frame is entered,
applies the new tenant, and puts everything back on exit. Facilities such as the Laravel cache and session
are participants; your package can add its own.

## The contracts

```php
interface ParticipantFactory
{
    public function create(): Facility;   // called once per frame
}

interface Facility
{
    public function prepare(PhaseContext $context, FrameState $state): void;   // capture
    public function activate(PhaseContext $context, FrameState $state): void;  // apply
    public function restore(RestoreContext $context, FrameState $state): void; // compensate
    public function verify(RestoreContext $context, FrameState $state): void;  // confirm the baseline
}
```

- `PhaseContext::candidate()` is the context being entered; `require(CapabilityId)` returns a trusted
  facet from the resolver.
- `RestoreContext::previous()` is the context being restored.
- `FrameState` is per-frame storage (`put`/`get`). Keep the previous value there, not in a property: the
  same factory serves nested frames.
- Contexts expire at the end of their phase and are confined to the runtime's fiber. Do not keep them.

`create()` must return a new instance every time. Reusing one instance across frames is refused with
`tenant.replacement_incompatible`.

## Example: a read-only product projection

Many packages only need to know the current tenant. Project `TenantRuntime::current()` into your own type
on every call instead of caching it; nested frames and reused workers then always see the right value.

```php
final readonly class CurrentWorkspace
{
    public function __construct(private TenantRuntime $runtime) {}

    public function id(): ?string
    {
        $state = $this->runtime->current();

        return match ($state->kind) {
            ContextKind::Active => $state->context->identity->namespace === 'org' ? $state->context->identity->id : throw new ContextDenied,
            ContextKind::Central, ContextKind::Missing => null,
        };
    }
}
```

Refuse values your package cannot represent; truncating or casting identities can merge tenants.

## Example: state that changes on activation

When your package keeps process state that must follow the tenant, register a `product`-stage
participant. It runs after the binding is verified. In this example the host binds a
`LocaleSettings` service whose `localeFor(ContextState $state): string` returns the locale for a context.

```php
final readonly class LocaleFacility implements Facility
{
    public function __construct(private LocaleSettings $settings) {}

    public function prepare(PhaseContext $context, FrameState $state): void
    {
        $state->put('previous', \Locale::getDefault());
    }

    public function activate(PhaseContext $context, FrameState $state): void
    {
        \Locale::setDefault($this->settings->localeFor($context->candidate()));
    }

    public function restore(RestoreContext $context, FrameState $state): void
    {
        $previous = $state->get('previous');
        if (! is_string($previous)) {
            throw new RuntimeException('Missing locale snapshot.');
        }
        \Locale::setDefault($previous);
    }

    public function verify(RestoreContext $context, FrameState $state): void
    {
        if (\Locale::getDefault() !== $state->get('previous')) {
            throw new RuntimeException('Locale was not restored.');
        }
    }
}
```

Register it in Laravel through the `tenant.compose` binding:

```php
$this->app->instance('tenant.compose', function (CompositionBuilder $builder, Container $app): void {
    $builder->register(new ParticipantDeclaration(
        id: 'acme:locale',
        spiVersion: 1,
        stage: ParticipantStage::Product,
        provides: [new CapabilityId('acme:locale')],
        requires: [],
        exclusiveSlots: ['acme:locale/default'],
        before: [],
        after: [],
        replaces: null,
        factory: new class($app) implements ParticipantFactory {
            public function __construct(private Container $app) {}
            public function create(): Facility { return $this->app->make(LocaleFacility::class); }
        },
    ));
});
```

If `restore()` or `verify()` throws, the runtime poisons itself. That is intended: a process whose locale,
connection or cache might still belong to another tenant must not continue.

## Replacing a facility

A declaration with `replaces: 'tenant:cache'` substitutes the built-in cache participant. The replacement
must keep the same stage, exclusive slots and provided capabilities; see
[Composition](../concepts/composition).
