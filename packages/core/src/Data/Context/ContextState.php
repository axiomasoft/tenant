<?php

declare(strict_types=1);

namespace Tenant\Data\Context;

use Packman\Attributes\Api;
use Tenant\Enums\ContextKind;

#[Api(since: '1.0')]
final readonly class ContextState
{
    private function __construct(public ContextKind $kind, public ?IsolationContext $context = null) {}

    public static function missing(): self
    {
        return new self(ContextKind::Missing);
    }

    public static function central(): self
    {
        return new self(ContextKind::Central);
    }

    public static function active(IsolationContext $context): self
    {
        return new self(ContextKind::Active, $context);
    }
}
