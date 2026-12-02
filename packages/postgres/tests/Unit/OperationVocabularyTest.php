<?php

declare(strict_types=1);

use Tenant\Postgres\Enums\ObservedEffect;
use Tenant\Postgres\Enums\OperationStatus;
use Tenant\Postgres\PostgresSchema;

it('keeps the operation CHECK constraints in step with the receipt enums', function (string $table): void {
    $files = glob(PostgresSchema::migrationPath().'/*.php');
    expect($files)->not->toBeFalse();
    $source = implode("\n", array_map(static fn (string $file): string => (string) file_get_contents($file), $files === false ? [] : $files));

    $quoted = static fn (array $cases): string => implode(', ', array_map(static fn (BackedEnum $case): string => "'".$case->value."'", $cases));

    expect($source)
        ->toContain("ADD CONSTRAINT {$table}_status_check CHECK (status IN (".$quoted(OperationStatus::cases()).'))')
        ->toContain("ADD CONSTRAINT {$table}_observed_effect_check CHECK (observed_effect IN (".$quoted(ObservedEffect::cases()).'))');
})->with(['tenant_pg_operations', 'tenant_pg_provision_attempts', 'tenant_pg_lifecycle_operations']);
