# Composition

A composition is the frozen list of participants and services a runtime uses. Build it once with
`Tenant\Composition\CompositionBuilder`, then hand the `CompiledComposition` to `SafeTenantRuntime`.

```php
$builder = new CompositionBuilder(
    profiles: [
        'php-scoped' => ['version' => 1, 'modes' => ['tenant', 'central']],
    ],
    services: [[
        'id' => 'acme:city-decoder',
        'slot' => 'tenant:extension/acme:city/1',
        'spiVersion' => 1,
        'service' => $decoder,       // an ExtensionDecoder
        'capabilities' => [],
    ]],
);
$builder->register($declaration);    // a ParticipantDeclaration, any number of times
$composition = $builder->compile();  // freezes the builder
```

After `compile()`, `register()` throws `tenant.composition_frozen`.

## Profiles

A profile entry is keyed by its ID and has:

| Key | Meaning |
| --- | --- |
| `version` | Integer version that selections must request. |
| `modes` | Accepted `IsolationMode` values as strings: `tenant`, `single`, `central`. |
| `requiredCapabilities` | Optional. Capability IDs that some participant or service must provide. |
| `bindingCapability` | Optional. When set, tenant and single selections are verified by the `tenant:binding/default` service using the facet with this capability ID. |

## Services

Services fill named slots. Each slot has one owner and an expected type:

| Slot | Type |
| --- | --- |
| `tenant:binding/default` | `Tenant\Contracts\Verification\BindingVerifier` |
| `tenant:codec/default` | `Tenant\Contracts\Context\ContextCodec` |
| `tenant:resolver/default` | `Tenant\Contracts\Context\ContextResolver`; it must be the runtime's own resolver |
| `tenant:extension/<type>/<version>` | `Tenant\Contracts\Context\ExtensionDecoder` |

`tenant:runtime/default` is reserved; a composition that fills it is refused. Service IDs and slot names
follow `namespace:name`. The SPI version is `1`.

## Participants

A `ParticipantDeclaration` describes one participant:

```php
new ParticipantDeclaration(
    id: 'acme:projection',
    spiVersion: 1,
    stage: ParticipantStage::Product,          // Tenant\Enums\ParticipantStage
    provides: [new CapabilityId('acme:projection')],
    requires: [new CapabilityId('tenant:database')],
    exclusiveSlots: ['acme:projection/default'],
    before: [],
    after: [],
    replaces: null,
    factory: $factory,                         // ParticipantFactory: creates a fresh Facility per frame
);
```

The compiler checks, in this order:

- IDs are unique and well formed (`tenant.duplicate_implementation`), the SPI version is `1`
  (`tenant.incompatible_spi`).
- A replacement names an existing participant, keeps its stage, slots and provided capabilities, and is
  not itself replaced (`tenant.replacement_target_missing`, `tenant.replacement_incompatible`,
  `tenant.replacement_conflict`).
- Every exclusive slot has one owner (`tenant.exclusive_slot_conflict`).
- Every required capability has exactly one provider (`tenant.unsupported_capability`,
  `tenant.ambiguous_capability`), and every profile's required capabilities are provided.
- `before`/`after` targets exist (`tenant.missing_dependency`), the graph has no cycle
  (`tenant.dependency_cycle`), and no product participant is ordered before a resource participant
  (`tenant.invalid_stage_order`).

The order is a deterministic topological sort: providers before consumers, every resource participant
before every product participant, then the explicit `before`/`after` edges.

## Stages

| Stage | Used for |
| --- | --- |
| `Resource` | Infrastructure that must exist before the binding is verified: database, cache, session, scope generation. |
| `Product` | Product state that may rely on a verified binding. |

## Extending a Laravel composition

The Laravel provider builds the composition itself. Add participants and services through the
`tenant.compose` and `tenant.services` container bindings, see
[Container bindings](../reference/bindings) and [Writing participants](../guides/participants).
