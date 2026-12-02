<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Packman\Schema\Laravel\PackmanMigration;

/**
 * Status changes are validated where the data lives: one trigger per vocabulary rejects any change
 * that is not in the table below. The tables mirror ResourceStatus::next() and OperationStatus::next()
 * and a unit test keeps them identical. Re-writing the same value is allowed.
 */
return new class extends PackmanMigration
{
    /** @var array<string, list<string>> */
    public const array RESOURCE = [
        'provisioning' => ['pending', 'ready', 'deleting', 'quarantined'],
        'pending' => ['provisioning', 'quarantined'],
        'ready' => ['exporting', 'deleting', 'quarantined'],
        'exporting' => ['exported', 'deleting', 'quarantined'],
        'exported' => ['exporting', 'deleting', 'quarantined'],
        'deleting' => ['deleted', 'quarantined'],
        'deleted' => ['recovering', 'quarantined'],
        'quarantined' => ['ready', 'recovering'],
        'recovering' => ['quarantined'],
    ];

    /** @var array<string, list<string>> */
    public const array OPERATION = [
        'accepted' => ['running', 'cancelled'],
        'running' => ['succeeded', 'cancelled', 'unknown'],
        'succeeded' => [],
        'cancelled' => [],
        'unknown' => ['running', 'succeeded', 'cancelled'],
    ];

    private const array OPERATION_TABLES = ['tenant_pg_operations', 'tenant_pg_provision_attempts', 'tenant_pg_lifecycle_operations'];

    public function up(): void
    {
        $this->guard('tenant_pg_enforce_resource_transition', self::RESOURCE, 'tenant_pg_resources', 'tenant_pg_resources_status_transition');

        foreach (self::OPERATION_TABLES as $table) {
            if ($table === self::OPERATION_TABLES[0]) {
                $this->function('tenant_pg_enforce_operation_transition', self::OPERATION);
            }
            DB::statement("CREATE TRIGGER {$table}_status_transition BEFORE UPDATE OF status ON {$table}
                FOR EACH ROW WHEN (OLD.status IS DISTINCT FROM NEW.status)
                EXECUTE FUNCTION tenant_pg_enforce_operation_transition()");
        }
    }

    public function down(): void
    {
        foreach (self::OPERATION_TABLES as $table) {
            DB::statement("DROP TRIGGER IF EXISTS {$table}_status_transition ON {$table}");
        }
        DB::statement('DROP FUNCTION IF EXISTS tenant_pg_enforce_operation_transition()');
        DB::statement('DROP TRIGGER IF EXISTS tenant_pg_resources_status_transition ON tenant_pg_resources');
        DB::statement('DROP FUNCTION IF EXISTS tenant_pg_enforce_resource_transition()');
    }

    /** @param array<string, list<string>> $table */
    private function guard(string $function, array $table, string $on, string $trigger): void
    {
        $this->function($function, $table);
        DB::statement("CREATE TRIGGER {$trigger} BEFORE UPDATE OF status ON {$on}
            FOR EACH ROW WHEN (OLD.status IS DISTINCT FROM NEW.status)
            EXECUTE FUNCTION {$function}()");
    }

    /** @param array<string, list<string>> $table */
    private function function(string $name, array $table): void
    {
        $pairs = [];
        foreach ($table as $from => $targets) {
            foreach ($targets as $to) {
                $pairs[] = "('{$from}', '{$to}')";
            }
        }
        $values = implode(', ', $pairs);

        DB::statement("CREATE FUNCTION {$name}() RETURNS trigger LANGUAGE plpgsql AS \$body\$
            BEGIN
                IF NOT EXISTS (SELECT 1 FROM (VALUES {$values}) AS allowed(from_status, to_status)
                    WHERE from_status = OLD.status AND to_status = NEW.status) THEN
                    RAISE EXCEPTION 'Illegal status transition % -> % on %', OLD.status, NEW.status, TG_TABLE_NAME
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NEW;
            END
            \$body\$");
    }
};
