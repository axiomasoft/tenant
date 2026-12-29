<?php

declare(strict_types=1);

use Packman\Errors\Contracts\DescribesError;
use Packman\Errors\Data\ErrorDescriptor;
use Packman\Errors\Enums\ErrorCategory;
use Packman\Errors\Exceptions\CodedException;
use Tenant\Errors\Enums\TenantErrorCode;
use Tenant\Errors\TenantProblemDefinitions;
use Tenant\Exceptions\Context\ScopeRequired;
use Tenant\Exceptions\TenantFailure;
use Tenant\Runtime\GenerationGuard;

it('maps every TenantErrorCode to exactly one problem definition', function (): void {
    $definitions = [];
    foreach ((new TenantProblemDefinitions)->definitions() as $definition) {
        $definitions[$definition->code->value()] = $definition;
    }

    expect($definitions)->toHaveCount(count(TenantErrorCode::cases()));

    foreach (TenantErrorCode::cases() as $code) {
        $reason = substr($code->value(), strlen('tenant.'));
        expect(TenantErrorCode::fromReason($reason))->toBe($code)
            ->and($definitions)->toHaveKey($code->value());

        $definition = $definitions[$code->value()];
        expect($definition->type)->toBe('urn:packman:problem:tenant.'.$reason)
            ->and($definition->defaultStatus)->toBeGreaterThanOrEqual(400)
            ->and($definition->defaultStatus)->toBeLessThan(600);
    }
});

it('exposes DescribesError and ErrorDescriptor from TenantFailure while preserving reason and causes', function (): void {
    $cause = new RuntimeException('inner');
    $failure = new ScopeRequired([$cause]);

    expect($failure)->toBeInstanceOf(CodedException::class)
        ->and($failure)->toBeInstanceOf(DescribesError::class)
        ->and($failure->reason())->toBe('missing')
        ->and($failure->causes())->toBe([$cause]);

    $descriptor = $failure->errorDescriptor();
    expect($descriptor)->toBeInstanceOf(ErrorDescriptor::class)
        ->and($descriptor->code)->toBe('tenant.missing')
        ->and($descriptor->errorCode)->toBe(TenantErrorCode::Missing)
        ->and($descriptor->category)->toBe(ErrorCategory::Authorization);

    $generic = new TenantFailure('facility_configuration');
    expect($generic->errorDescriptor()->code)->toBe('tenant.facility_configuration')
        ->and($generic->errorDescriptor()->category)->toBe(ErrorCategory::Internal);
});

it('releases a generation lease exactly once', function (): void {
    $leases = 0;
    $guard = new GenerationGuard(
        static function (): void {},
        static function (int $delta) use (&$leases): void {
            $leases += $delta;
        },
    );

    $release = $guard->acquire();
    expect($leases)->toBe(1);
    $release();
    $release();
    expect($leases)->toBe(0);
});
