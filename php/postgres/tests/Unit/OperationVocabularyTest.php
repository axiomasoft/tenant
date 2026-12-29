<?php

declare(strict_types=1);

use Tenant\Postgres\Enums\ObservedEffect;
use Tenant\Postgres\Enums\OperationStatus;
use Tenant\Postgres\Internal\Database\ResourceStatus;
use Tenant\Postgres\PostgresSchema;

it('admits ordinary bindings only for ready resources and lifecycle work only from settled states', function (): void {
    $admitted = array_values(array_filter(ResourceStatus::cases(), static fn (ResourceStatus $s): bool => $s->admitsBinding()));
    $lifecycle = array_values(array_filter(ResourceStatus::cases(), static fn (ResourceStatus $s): bool => $s->admitsLifecycle()));

    expect($admitted)->toBe([ResourceStatus::Ready])
        ->and($lifecycle)->toBe([ResourceStatus::Ready, ResourceStatus::Exporting, ResourceStatus::Exported])
        ->and(ResourceStatus::ofRow((object) ['status' => 'active']))->toBeNull();
});

it('keeps the trigger transition tables in step with the status enums', function (): void {
    $migration = require PostgresSchema::migrationPath().'/2026_10_29_000008_enforce_status_transitions.php';
    $table = static fn (string $enum): array => array_combine(
        array_map(static fn (BackedEnum $from): string => $from->value, $enum::cases()),
        array_map(static fn (BackedEnum $from): array => array_map(static fn (BackedEnum $to): string => $to->value, $from->next()), $enum::cases()),
    );

    expect($migration::RESOURCE)->toBe($table(ResourceStatus::class))
        ->and($migration::OPERATION)->toBe($table(OperationStatus::class))
        ->and($migration::EFFECTS)->toBe(array_column(ObservedEffect::cases(), 'value'));
});

it('treats settled receipts as terminal and every other status as reachable', function (): void {
    foreach (OperationStatus::cases() as $status) {
        expect($status->next() === [])->toBe($status->isSettled());
    }

    $reachable = static fn (array $cases, BackedEnum $start): array => (static function () use ($start): array {
        $seen = [$start->value => true];
        $queue = [$start];
        while ($queue !== []) {
            foreach (array_shift($queue)->next() as $to) {
                if (! isset($seen[$to->value])) {
                    $seen[$to->value] = true;
                    $queue[] = $to;
                }
            }
        }

        return array_keys($seen);
    })();

    expect($reachable(ResourceStatus::cases(), ResourceStatus::Provisioning))->toHaveCount(count(ResourceStatus::cases()))
        ->and($reachable(OperationStatus::cases(), OperationStatus::Accepted))->toHaveCount(count(OperationStatus::cases()))
        ->and(ResourceStatus::Deleted->canMoveTo(ResourceStatus::Ready))->toBeFalse()
        ->and(ResourceStatus::Ready->canMoveTo(ResourceStatus::Ready))->toBeTrue();
});
