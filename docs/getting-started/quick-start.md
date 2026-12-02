# Quick start

This page builds a runtime with the core package only, so you can see the whole cycle without a framework.
Add `require "vendor/autoload.php";` at the top to run it as a script.

## 1. Resolve selections

The host implements `Tenant\Contracts\Context\ContextResolver`. It receives a `Selection` (what the
caller asked for) and a `Purpose` (why), and returns a `ResolvedIsolation`: the context to publish plus
the facet bindings that facilities need. It throws to deny.

Every active context carries a `BindingExpectation`: a resource reference, its incarnation and its route
revision. Durable references keep these three values so that a stale reference can be detected later.

## 2. Compile a composition

`CompositionBuilder` takes the profiles the host supports and the services it exposes. A profile lists
the modes it accepts. This example registers no participants and no binding verifier, so the profile is
a trusted, I/O-free one.

## 3. Run work inside a frame

```php
<?php

declare(strict_types=1);

use Tenant\Composition\CompositionBuilder;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Context\FacetBindings;
use Tenant\Data\Context\IsolationContext;
use Tenant\Data\Context\IsolationIdentity;
use Tenant\Data\Context\ProfileRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\ResolvedIsolation;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Enums\IsolationMode;
use Tenant\Exceptions\Context\ContextDenied;
use Tenant\Runtime\SafeTenantRuntime;
use Tenant\Tenant;

final class OrganizationResolver implements ContextResolver
{
    /** @param array<string, string> $resources organization ID => resource reference */
    public function __construct(private array $resources) {}

    public function resolve(Selection $selection, Purpose $purpose): ResolvedIsolation
    {
        if ($selection->mode === IsolationMode::Central) {
            return new ResolvedIsolation(ContextState::central(), new FacetBindings([]));
        }

        $identity = $selection->identity;
        $resource = $identity !== null && $identity->namespace === 'org' ? ($this->resources[$identity->id] ?? null) : null;
        if ($resource === null) {
            throw new ContextDenied;
        }

        return new ResolvedIsolation(
            ContextState::active(new IsolationContext(
                $selection->mode,
                $identity,
                $selection->expectedProfile,
                new BindingExpectation($resource, '1', '1'),
                $selection->extensions,
            )),
            new FacetBindings([]),
        );
    }
}

$composition = (new CompositionBuilder([
    'php-scoped' => ['version' => 1, 'modes' => ['tenant', 'central']],
]))->compile();

$tenant = new Tenant(new SafeTenantRuntime(new OrganizationResolver(['acme' => 'db:acme', 'globex' => 'db:globex']), $composition));

$profile = new ProfileRef('php-scoped', 1);
$purpose = new Purpose('docs:quick-start');
$select = static fn (string $org): Selection => Selection::tenant(new IsolationIdentity('org', $org), $profile);

echo $tenant->current()->kind->value, PHP_EOL;                       // missing

$tenant->run($select('acme'), $purpose, static function (ContextState $state) use ($tenant, $select, $purpose): void {
    echo $state->context?->identity->id, PHP_EOL;                     // acme

    $tenant->run($select('globex'), $purpose, static function (ContextState $inner): void {
        echo $inner->context?->identity->id, PHP_EOL;                 // globex
    });

    echo $tenant->current()->context?->identity->id, PHP_EOL;         // acme again
});

try {
    $tenant->run($select('initech'), $purpose, static fn (): null => null);
} catch (ContextDenied $denied) {
    echo $denied->getMessage(), PHP_EOL;                              // denied
}

echo $tenant->current()->kind->value, PHP_EOL;                       // missing
```

The output is `missing`, `acme`, `globex`, `acme`, `denied`, `missing`:

- The inner `run()` restores `acme` when it returns.
- The resolver denies `initech` before anything is published; the callback never runs.
- After the outer `run()` the runtime publishes `missing` again.

## Next steps

- In Laravel, the provider builds the runtime for you: [Laravel host setup](../guides/laravel).
- Learn what a frame does on entry and exit: [Runtime and frames](../concepts/runtime).
- Add your own activation logic: [Writing participants](../guides/participants).
