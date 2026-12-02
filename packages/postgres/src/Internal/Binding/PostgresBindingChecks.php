<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Binding;

use Packman\Attributes\Internal;
use PDO;
use RuntimeException;

/**
 * Shared PostgreSQL runtime-role privilege and public.tenant_binding marker verification.
 */
#[Internal]
final class PostgresBindingChecks
{
    public static function verifyPdo(PDO $pdo, string $resourceRef, string $incarnation, string $recoveryGeneration): void
    {
        self::assertRuntimeRoleRestricted($pdo);
        self::assertMarkerMatches($pdo, $resourceRef, $incarnation, $recoveryGeneration);
    }

    public static function assertPgTempNotFirst(PDO $pdo): void
    {
        $stmt = $pdo->query('SELECT (pg_catalog.current_schemas(true))[1] AS first_schema');
        $row = $stmt !== false ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        $first = is_array($row) ? ($row['first_schema'] ?? null) : null;
        if (! is_string($first) || $first === '' || str_starts_with($first, 'pg_temp')) {
            throw new RuntimeException('PostgreSQL search_path places pg_temp first or is invalid.');
        }
    }

    private static function assertRuntimeRoleRestricted(PDO $pdo): void
    {
        $roleStmt = $pdo->query(<<<'SQL'
            SELECT EXISTS (
                SELECT 1 FROM pg_catalog.pg_roles
                WHERE (rolsuper OR rolcreatedb OR rolcreaterole OR rolreplication OR rolbypassrls)
                    AND (pg_catalog.pg_has_role(current_user, oid, 'MEMBER')
                        OR pg_catalog.pg_has_role(session_user, oid, 'MEMBER'))
            ) AS privileged
            SQL);
        $role = $roleStmt !== false ? $roleStmt->fetch(PDO::FETCH_ASSOC) : false;
        if (! is_array($role) || ! in_array($role['privileged'] ?? null, [false, 'f'], true)) {
            throw new RuntimeException('Privileged runtime role.');
        }

        // A lowered startup role and NOINHERIT membership can hide privileges
        // available through SET ROLE. Inspect every reachable role, including
        // column grants and ownership that can restore revoked privileges.
        $privStmt = $pdo->query(<<<'SQL'
            SELECT EXISTS (
                SELECT 1 FROM pg_catalog.pg_roles AS runtime_role
                WHERE (pg_catalog.pg_has_role(current_user, runtime_role.oid, 'MEMBER')
                    OR pg_catalog.pg_has_role(session_user, runtime_role.oid, 'MEMBER'))
                AND (
                    pg_catalog.has_table_privilege(runtime_role.oid, 'public.tenant_binding', 'INSERT,UPDATE,DELETE,TRUNCATE,REFERENCES,TRIGGER')
                    OR pg_catalog.has_any_column_privilege(runtime_role.oid, 'public.tenant_binding', 'INSERT,UPDATE,REFERENCES')
                    OR pg_catalog.has_schema_privilege(runtime_role.oid, 'public', 'CREATE')
                    OR pg_catalog.has_database_privilege(runtime_role.oid, pg_catalog.current_database(), 'CREATE')
                    OR EXISTS (
                        SELECT 1 FROM pg_catalog.pg_class AS relation
                        JOIN pg_catalog.pg_namespace AS namespace ON namespace.oid = relation.relnamespace
                        WHERE relation.oid = 'public.tenant_binding'::pg_catalog.regclass
                            AND runtime_role.oid IN (relation.relowner, namespace.nspowner)
                    )
                    OR EXISTS (
                        SELECT 1 FROM pg_catalog.pg_database
                        WHERE datname = pg_catalog.current_database() AND datdba = runtime_role.oid
                    )
                )
            ) AS writable
            SQL);
        $privileges = $privStmt !== false ? $privStmt->fetch(PDO::FETCH_ASSOC) : false;
        if (! is_array($privileges) || ! in_array($privileges['writable'] ?? null, [false, 'f'], true)) {
            throw new RuntimeException('Runtime role can mutate binding or create schema objects.');
        }
    }

    private static function assertMarkerMatches(PDO $pdo, string $resourceRef, string $incarnation, string $recoveryGeneration): void
    {
        $markerStmt = $pdo->query('SELECT protocol,owner_id,resource_ref,incarnation,recovery_generation FROM public.tenant_binding');
        $markers = $markerStmt !== false ? $markerStmt->fetchAll(PDO::FETCH_ASSOC) : false;

        $expectedMarker = [
            'protocol' => 'tenant.binding/1',
            'owner_id' => 'tenant-postgres',
            'resource_ref' => $resourceRef,
            'incarnation' => $incarnation,
            'recovery_generation' => $recoveryGeneration,
        ];

        if ($markers !== [$expectedMarker]) {
            throw new RuntimeException('Instance marker mismatch.');
        }
    }
}
