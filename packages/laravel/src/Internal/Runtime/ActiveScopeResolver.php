<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Runtime;

use Illuminate\Contracts\Container\Container as ContainerContract;
use Packman\Attributes\Internal;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\Selection;
use Tenant\Enums\IsolationMode;
use Tenant\Exceptions\Context\ScopeRequired;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Laravel\Contracts\Facilities\ResourceScope;
use Tenant\Laravel\Internal\Configuration\FrameworkConfig;
use Tenant\Laravel\Internal\Facilities\ResourceScopeAccess;
use Tenant\Runtime\SafeTenantRuntime;

/** @internal Re-resolves and verifies the active ResourceScope against the current runtime state. */
#[Internal]
final class ActiveScopeResolver
{
    public static function resolve(ContainerContract $app): ResourceScope
    {
        $state = FrameworkConfig::service($app, SafeTenantRuntime::class, SafeTenantRuntime::class)->current();
        $context = $state->context ?? throw new ScopeRequired;
        $selection = $context->mode === IsolationMode::Single
            ? Selection::single($context->identity, $context->extensions, $context->binding)
            : Selection::tenant($context->identity, $context->profile, $context->extensions, $context->binding);

        $resolved = FrameworkConfig::service($app, ContextResolver::class, ContextResolver::class)
            ->resolve($selection, new Purpose('tenant:facilities'));

        if (! $resolved->context->equals($state)) {
            throw new BindingMismatch;
        }

        return ResourceScopeAccess::fromResolved($resolved);
    }
}
