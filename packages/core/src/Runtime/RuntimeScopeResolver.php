<?php

declare(strict_types=1);

namespace Tenant\Runtime;

use Packman\Attributes\Api;
use Packman\Context\Contracts\ContextResolverInterface;
use Packman\Context\Data\ScopeRef;
use Packman\Context\Exceptions\ScopeUnavailableException;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\ContextKind;

/** A read-only view of the published frame. Pin a namespace only for stores keyed by local IDs. */
#[Api(since: '1.0')]
final readonly class RuntimeScopeResolver implements ContextResolverInterface
{
    public function __construct(
        private TenantRuntime $runtime,
        private ?string $namespace = null,
    ) {}

    public function current(): ScopeRef
    {
        $state = $this->runtime->current();
        if ($state->kind === ContextKind::Central) {
            return new ScopeRef('global');
        }

        $identity = ($state->context ?? throw new ScopeUnavailableException)->identity;
        if ($this->namespace === null) {
            return new ScopeRef($identity->namespace.':'.$identity->id);
        }

        if ($identity->namespace !== $this->namespace || in_array($identity->id, ['global', 'system'], true)) {
            throw new ScopeUnavailableException('The active identity cannot be represented in this scope.');
        }

        return new ScopeRef($identity->id);
    }
}
