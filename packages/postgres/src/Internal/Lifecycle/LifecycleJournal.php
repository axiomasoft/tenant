<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Lifecycle;

use Closure;
use DateTimeImmutable;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\Connectors\ConnectionFactory;
use Illuminate\Database\Connectors\PostgresConnector;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use PDO;
use Tenant\Exceptions\ArchiveUnverified;
use Tenant\Exceptions\Context\ContextUnavailable;
use Tenant\Exceptions\OriginalOperationMissing;
use Tenant\Exceptions\RecoveryUnsupported;
use Tenant\Exceptions\ResourceQuarantined;
use Tenant\Exceptions\RetentionHistoryMissing;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Exceptions\Verification\StaleRoute;
use Tenant\Postgres\Admission;
use Tenant\Postgres\ArchiveManifest;
use Tenant\Postgres\Contracts\Lifecycle\ArchiveStore;
use Tenant\Postgres\Contracts\Lifecycle\RecoveryAnchor;
use Tenant\Postgres\Data\Binding\ClusterRouteCatalog;
use Tenant\Postgres\DeleteIntent;
use Tenant\Postgres\Exceptions\Claim\ClaimConflict;
use Tenant\Postgres\Exceptions\Claim\ClaimUnavailable;
use Tenant\Postgres\ExportIntent;
use Tenant\Postgres\ExportReceipt;
use Tenant\Postgres\ExportRef;
use Tenant\Postgres\Internal\Claim\CanonicalIntent;
use Tenant\Postgres\Internal\Claim\OperationKeys;
use Tenant\Postgres\Internal\Database\DbRow;
use Tenant\Postgres\Internal\Database\PostgresIdentifier;
use Tenant\Postgres\Internal\Database\PostgresRoute;
use Tenant\Postgres\Internal\Recovery\AnchorHistory;
use Tenant\Postgres\Internal\Recovery\PhysicalFence;
use Tenant\Postgres\OperationKey;
use Tenant\Postgres\OperationReceipt;
use Tenant\Postgres\OperationRef;
use Tenant\Postgres\SchemaSearchPath;
use Throwable;

/** Export/verify/DROP sequence using original receipts and pinned DDL fencing. */
#[Internal]
final readonly class LifecycleJournal
{
    /** @param Closure(object):void $verifyBinding Exact marker/role verification through the owner.
     * @param ?Closure(string,object,object):bool $policy Trusted retention/maintenance policy, no default entitlement.
     * @param ?Closure(string,object):void $checkpoint Fault observation seam; never an effect executor. */
    public function __construct(
        private Connection $connection,
        private Closure $verifyBinding,
        private ?ArchiveStore $archives = null,
        private ?RecoveryAnchor $anchor = null,
        private ?Closure $policy = null,
        private ?Closure $checkpoint = null,
        private ?ClusterRouteCatalog $clusters = null,
    ) {}

    public function request(ExportIntent|DeleteIntent $intent, OperationKey $key, Admission $admission): OperationReceipt
    {
        $kind = $intent instanceof ExportIntent ? 'export' : 'delete';
        $admission->assertAllowed($kind, $intent->resourceRef);
        $this->configured();
        $receipt = $this->register($intent, $key, $admission, $kind);
        if ($receipt->status !== 'accepted') {
            return $this->query($this->reference($receipt), $admission);
        }

        return $this->execute($receipt->operationId, $admission);
    }

    public function hasOperation(string $id): bool
    {
        return $this->table()->where('id', $id)->exists();
    }

    public function query(OperationRef $ref, Admission $admission): OperationReceipt
    {
        $r = $this->referenced($ref, $admission, 'query');
        $kind = DbRow::str($r, 'kind');
        $this->assertOperationHistory($r);
        $status = DbRow::str($r, 'status');
        $this->resource($r, allowDeleted: in_array($kind, ['delete', 'drop_unactivated'], true) && in_array($status, ['succeeded', 'cancelled'], true));
        if ($kind === 'export' && $status === 'succeeded') {
            $this->verifiedArchive($r);
        }

        return $this->receipt($r);
    }

    /**
     * Archive-free saga compensation dropping an unactivated provisioning database under physical fencing.
     */
    public function dropUnactivated(
        string $resourceRef,
        string $incarnation,
        OperationKey $claimKey,
        Admission $admission,
        ?string $expectedDatabaseOid = null,
    ): OperationReceipt {
        CanonicalIntent::reference($resourceRef);
        CanonicalIntent::reference($incarnation);
        if ($expectedDatabaseOid !== null && preg_match('/\A[0-9]{1,20}\z/D', $expectedDatabaseOid) !== 1) {
            throw new ClaimUnavailable('Invalid expected database OID.');
        }
        $admission->assertAllowed('drop_unactivated', $resourceRef);

        if ($this->anchor !== null) {
            $this->history();
        }

        $initialResource = $this->connection->table('tenant_pg_resources')->where('resource_ref', $resourceRef)->first();
        if ($initialResource === null) {
            throw new ContextUnavailable;
        }
        if (DbRow::str($initialResource, 'incarnation') !== $incarnation) {
            throw new StaleIncarnation;
        }

        $databaseName = DbRow::str($initialResource, 'database_name');
        $clusterId = DbRow::str($initialResource, 'cluster_id');
        PostgresIdentifier::assert($databaseName);

        $compKeyHash = hash('sha256', "tenant:drop_unactivated:v1\0".$claimKey->storageKey()."\0".$resourceRef."\0".$incarnation);
        $existingOp = $this->table()->where('key_hash', $compKeyHash)->first();

        if ($existingOp !== null && DbRow::str($existingOp, 'status') === 'cancelled' && DbRow::str($existingOp, 'observed_effect') === 'none') {
            $this->resource($existingOp);

            return $this->receipt($existingOp);
        }

        if (DbRow::raw($initialResource, 'deleted_at') !== null || DbRow::str($initialResource, 'status') === 'deleted') {
            if ($this->database($databaseName, $clusterId) !== null) {
                throw new ClaimUnavailable('Refusing compensation retry against a reused database name.');
            }
            if ($existingOp !== null && in_array(DbRow::str($existingOp, 'status'), ['succeeded', 'cancelled'], true)) {
                $recordedOid = DbRow::optStr($existingOp, 'database_oid');
                if ($expectedDatabaseOid !== null && $recordedOid !== null && $recordedOid !== $expectedDatabaseOid) {
                    throw new ClaimUnavailable('Original database OID differs on compensation retry.');
                }

                return $this->receipt($existingOp);
            }

            throw new ContextUnavailable;
        }

        $initialStatus = DbRow::str($initialResource, 'status');
        $initialGeneration = DbRow::str($initialResource, 'recovery_generation');
        $resumableDelete = $initialStatus === 'deleting'
            && $existingOp !== null
            && in_array(DbRow::str($existingOp, 'status'), ['running', 'unknown'], true);
        if ($initialStatus !== 'provisioning' && ! $resumableDelete) {
            throw new ResourceQuarantined('Activated or non-provisioning database cannot be dropped via unactivated compensation.');
        }

        return new PhysicalFence($this->connection)->run($databaseName, function (Closure $catalogFence) use (
            $resourceRef,
            $incarnation,
            $claimKey,
            $databaseName,
            $clusterId,
            $expectedDatabaseOid,
            $compKeyHash,
            $initialGeneration,
        ): OperationReceipt {
            $catalogFence();
            $generation = $this->anchor !== null ? $this->history() : null;
            if ($generation !== null && $initialGeneration !== $generation) {
                throw new ResourceQuarantined('Stale recovery generation.');
            }

            return $this->withTargetConnection($clusterId, function (Connection $target) use (
                $catalogFence,
                $resourceRef,
                $incarnation,
                $claimKey,
                $databaseName,
                $clusterId,
                $expectedDatabaseOid,
                $compKeyHash,
                $generation,
                $initialGeneration,
            ): OperationReceipt {
                $runWork = function (Closure $targetFence) use (
                    $catalogFence,
                    $target,
                    $resourceRef,
                    $incarnation,
                    $claimKey,
                    $databaseName,
                    $clusterId,
                    $expectedDatabaseOid,
                    $compKeyHash,
                    $generation,
                    $initialGeneration,
                ): OperationReceipt {
                    $assertBothFences = static function () use ($catalogFence, $targetFence): void {
                        $catalogFence();
                        $targetFence();
                    };
                    $assertBothFences();

                    $liveDb = $this->databaseOn($target, $databaseName);
                    $liveOid = null;
                    if ($liveDb !== null) {
                        $liveOidRaw = DbRow::raw($liveDb, 'oid');
                        $liveOid = (is_int($liveOidRaw) || is_string($liveOidRaw))
                            ? (string) $liveOidRaw
                            : throw new ClaimUnavailable('Database OID missing.');
                        if ($expectedDatabaseOid !== null && $liveOid !== $expectedDatabaseOid) {
                            throw new ClaimUnavailable('Physical database OID does not match original unactivated database.');
                        }
                        if ($expectedDatabaseOid !== null) {
                            $this->assertClusterDatabaseSafe($target, $databaseName, $expectedDatabaseOid);
                            $this->verifyTargetMarker($clusterId, $databaseName, $resourceRef, $incarnation, $generation ?? $initialGeneration);
                        }
                    }

                    /** @var array{opId: string, done: ?OperationReceipt, generation: string} $claimed */
                    $claimed = $this->connection->transaction(function () use (
                        $resourceRef,
                        $incarnation,
                        $claimKey,
                        $databaseName,
                        $clusterId,
                        $expectedDatabaseOid,
                        $compKeyHash,
                        $generation,
                        $liveDb,
                        $liveOid,
                    ): array {
                        $resource = $this->connection->table('tenant_pg_resources')
                            ->where('resource_ref', $resourceRef)
                            ->lockForUpdate()
                            ->first();
                        if ($resource === null) {
                            throw new ContextUnavailable;
                        }
                        if (DbRow::str($resource, 'incarnation') !== $incarnation) {
                            throw new StaleIncarnation;
                        }
                        if (DbRow::str($resource, 'database_name') !== $databaseName || DbRow::str($resource, 'cluster_id') !== $clusterId) {
                            throw new ResourceQuarantined('Target binding changed before unactivated drop.');
                        }

                        $existingOp = $this->table()->where('key_hash', $compKeyHash)->lockForUpdate()->first();
                        if (DbRow::raw($resource, 'deleted_at') !== null || DbRow::str($resource, 'status') === 'deleted') {
                            if ($liveDb !== null) {
                                throw new ClaimUnavailable('Refusing compensation retry against a reused database name.');
                            }
                            if ($existingOp !== null && in_array(DbRow::str($existingOp, 'status'), ['succeeded', 'cancelled'], true)) {
                                $recordedOid = DbRow::optStr($existingOp, 'database_oid');
                                if ($expectedDatabaseOid !== null && $recordedOid !== null && $recordedOid !== $expectedDatabaseOid) {
                                    throw new ClaimUnavailable('Original database OID differs on compensation retry.');
                                }

                                return [
                                    'opId' => DbRow::str($existingOp, 'id'),
                                    'done' => $this->receipt($existingOp),
                                    'generation' => DbRow::str($resource, 'recovery_generation'),
                                ];
                            }

                            throw new ContextUnavailable;
                        }

                        if ($existingOp !== null && DbRow::str($existingOp, 'status') === 'cancelled' && DbRow::str($existingOp, 'observed_effect') === 'none') {
                            return [
                                'opId' => DbRow::str($existingOp, 'id'),
                                'done' => $this->receipt($existingOp),
                                'generation' => DbRow::str($resource, 'recovery_generation'),
                            ];
                        }

                        $provision = $this->connection->table('tenant_pg_provision_attempts')
                            ->where('key_hash', $claimKey->storageKey())
                            ->lockForUpdate()
                            ->first();
                        if ($provision === null
                            || DbRow::str($provision, 'key_namespace') !== $claimKey->namespace
                            || DbRow::str($provision, 'operation_key') !== $claimKey->key
                            || DbRow::str($provision, 'resource_ref') !== $resourceRef
                            || DbRow::str($provision, 'incarnation') !== $incarnation
                            || DbRow::str($provision, 'database_name') !== $databaseName
                            || DbRow::str($provision, 'cluster_id') !== $clusterId) {
                            throw new ClaimConflict('Original provisioning claim mismatch.');
                        }

                        $signupKey = DbRow::optStr($resource, 'signup_key');
                        if ($signupKey !== null && ! hash_equals($signupKey, $claimKey->storageKey())) {
                            throw new ClaimConflict('Resource provisioning signup key differs.');
                        }

                        $resourceGeneration = DbRow::str($resource, 'recovery_generation');
                        if ($generation !== null && $resourceGeneration !== $generation) {
                            throw new ResourceQuarantined('Stale recovery generation.');
                        }

                        $resourceId = DbRow::str($resource, 'id');
                        $activatedOperationExists = $this->connection->table('tenant_pg_operations')
                            ->where('resource_id', $resourceId)
                            ->orWhere(static function (Builder $query) use ($resourceRef, $incarnation): void {
                                $query->where('resource_ref', $resourceRef)->where('incarnation', $incarnation);
                            })
                            ->exists();
                        if ($activatedOperationExists) {
                            throw new ResourceQuarantined('Activated claim operation exists; cannot drop unactivated.');
                        }

                        $status = DbRow::str($resource, 'status');
                        $resumable = $status === 'deleting'
                            && $existingOp !== null
                            && in_array(DbRow::str($existingOp, 'status'), ['running', 'unknown'], true);
                        if ($status !== 'provisioning' && ! $resumable) {
                            throw new ResourceQuarantined('Activated or non-provisioning database cannot be dropped via unactivated compensation.');
                        }

                        if ($liveOid !== null && $expectedDatabaseOid === null) {
                            throw new ClaimUnavailable('Supply the independently retained original database OID before compensation.');
                        }

                        $recordedOid = $existingOp === null ? null : DbRow::optStr($existingOp, 'database_oid');
                        if ($expectedDatabaseOid !== null && $recordedOid !== null && $expectedDatabaseOid !== $recordedOid) {
                            throw new ClaimUnavailable('Original database OID differs on compensation retry.');
                        }
                        if ($liveOid === null && $expectedDatabaseOid !== null && $recordedOid === null) {
                            throw new ClaimUnavailable('Expected physical database missing.');
                        }

                        if ($existingOp !== null) {
                            $opId = DbRow::str($existingOp, 'id');
                            $this->table()->where('id', $opId)->update([
                                'status' => 'running',
                                'attempt_generation' => DbRow::int($existingOp, 'attempt_generation') + 1,
                                'receipt_version' => DbRow::int($existingOp, 'receipt_version') + 1,
                                'database_oid' => $expectedDatabaseOid ?? $recordedOid,
                            ]);
                        } else {
                            $opId = (string) Str::uuid7();
                            $effectiveGeneration = $generation ?? $resourceGeneration;
                            $inputDigest = CanonicalIntent::digest([
                                'schemaVersion' => 1,
                                'operationKind' => 'drop_unactivated',
                                'resourceRef' => $resourceRef,
                                'incarnation' => $incarnation,
                                'claimKeyHash' => $claimKey->storageKey(),
                            ]);
                            $row = [
                                'id' => $opId,
                                'key_hash' => $compKeyHash,
                                'key_namespace' => $claimKey->namespace,
                                'operation_key' => $claimKey->key,
                                'input_digest' => $inputDigest,
                                'intent_digest' => CanonicalIntent::digest([
                                    'inputDigest' => $inputDigest,
                                    'clusterBinding' => $clusterId,
                                    'database' => $databaseName,
                                    'routeRevision' => DbRow::str($resource, 'route_revision'),
                                    'recoveryGeneration' => $effectiveGeneration,
                                ]),
                                'kind' => 'drop_unactivated',
                                'purpose_ref' => 'saga:drop_unactivated',
                                'resource_ref' => $resourceRef,
                                'incarnation' => $incarnation,
                                'cluster_id' => $clusterId,
                                'database_name' => $databaseName,
                                'route_revision' => DbRow::str($resource, 'route_revision'),
                                'recovery_generation' => $effectiveGeneration,
                                'status' => 'running',
                                'attempt_generation' => 1,
                                'receipt_version' => 1,
                                'observed_effect' => 'none',
                                'cancel_requested' => false,
                                'export_id' => null,
                                'export_ref' => null,
                                'destination_ref' => null,
                                'retention_ref' => null,
                                'manifest' => null,
                                'backend_pid' => null,
                                'backend_start' => null,
                                'database_oid' => $expectedDatabaseOid,
                            ];

                            if ($this->anchor !== null) {
                                $this->recoveryAnchor()->remember($row['key_hash'], [
                                    'operationId' => $row['id'],
                                    'intentDigest' => $row['intent_digest'],
                                    'resourceRef' => $row['resource_ref'],
                                    'incarnation' => $row['incarnation'],
                                    'generation' => $effectiveGeneration,
                                ]);
                            }

                            $this->table()->insert($row);
                        }

                        if (DbRow::str($provision, 'status') === 'accepted') {
                            $this->closeProvisionAttempt($provision);
                        }

                        $updated = $this->connection->table('tenant_pg_resources')
                            ->where('id', $resourceId)
                            ->whereIn('status', ['provisioning', 'deleting'])
                            ->where('incarnation', $incarnation)
                            ->whereNull('deleted_at')
                            ->update(['status' => 'deleting']);
                        if ($updated !== 1) {
                            throw new ResourceQuarantined('Concurrent activation or resource state change excluded unactivated drop.');
                        }

                        return ['opId' => $opId, 'done' => null, 'generation' => $resourceGeneration];
                    });

                    if ($claimed['done'] !== null) {
                        return $claimed['done'];
                    }

                    $opId = $claimed['opId'];
                    $opRow = $this->find($opId);

                    try {
                        $this->checkpoint('before-drop-unactivated', $opRow);
                        $assertBothFences();
                        if ($this->anchor !== null) {
                            $this->history();
                        }

                        $currentResource = $this->connection->table('tenant_pg_resources')
                            ->where('resource_ref', $resourceRef)
                            ->first();
                        if ($currentResource === null
                            || DbRow::raw($currentResource, 'deleted_at') !== null
                            || DbRow::str($currentResource, 'incarnation') !== $incarnation
                            || DbRow::str($currentResource, 'status') !== 'deleting') {
                            throw new ResourceQuarantined('Unactivated target state changed before DROP.');
                        }

                        $activatedCheck = $this->connection->table('tenant_pg_operations')
                            ->where('resource_id', DbRow::str($currentResource, 'id'))
                            ->orWhere(static function (Builder $query) use ($resourceRef, $incarnation): void {
                                $query->where('resource_ref', $resourceRef)->where('incarnation', $incarnation);
                            })
                            ->exists();
                        if ($activatedCheck) {
                            throw new ResourceQuarantined('Activated claim operation exists; cannot drop unactivated.');
                        }

                        if ($liveOid !== null) {
                            if (DbRow::bool($this->find($opId), 'cancel_requested')) {
                                return $this->publishUnactivatedDrop($opId, $resourceRef, $incarnation, $claimKey, dropped: false);
                            }

                            $originalOid = $expectedDatabaseOid ?? throw new ClaimUnavailable('Original database OID is required for DROP.');
                            $this->assertSafeToDropUnactivated($target, $databaseName, $originalOid, $resourceRef, $incarnation);
                            $this->verifyTargetMarker($clusterId, $databaseName, $resourceRef, $incarnation, $claimed['generation']);

                            $backend = $target->selectOne('SELECT pid, backend_start::text AS started FROM pg_stat_activity WHERE pid = pg_backend_pid()');
                            if (! is_object($backend)) {
                                throw new ClaimUnavailable('Backend identity unavailable.');
                            }
                            $now = $this->databaseOn($target, $databaseName);
                            $nowOid = $now === null ? null : DbRow::raw($now, 'oid');
                            if ($now === null
                                || (! is_int($nowOid) && ! is_string($nowOid))
                                || (string) $nowOid !== $originalOid) {
                                throw new ClaimUnavailable('Original database changed before DROP.');
                            }

                            $targetPdo = $target->getPdo();
                            $assertBothFences();
                            // Reserve submission against cancelIntent before sending nontransactional DDL.
                            $submitted = $this->table()->where('id', $opId)->where('status', 'running')->where('cancel_requested', false)->update([
                                'backend_pid' => DbRow::raw($backend, 'pid'),
                                'backend_start' => DbRow::str($backend, 'started'),
                            ]);
                            if ($submitted !== 1) {
                                if (! DbRow::bool($this->find($opId), 'cancel_requested')) {
                                    throw new ClaimUnavailable('Unactivated drop attempt changed before submission.');
                                }

                                return $this->publishUnactivatedDrop($opId, $resourceRef, $incarnation, $claimKey, dropped: false);
                            }
                            $targetPdo->exec('DROP DATABASE '.PostgresIdentifier::quote($databaseName).' WITH (FORCE)');
                            $this->checkpoint('after-drop-unactivated', $opRow);
                            $assertBothFences();
                        }
                        if ($this->databaseOn($target, $databaseName) !== null) {
                            throw new ClaimUnavailable('Database absence has not been observed.');
                        }

                        return $this->publishUnactivatedDrop($opId, $resourceRef, $incarnation, $claimKey, dropped: true);
                    } catch (Throwable $e) {
                        try {
                            $this->markUnactivatedDropUnknown($opId);
                        } catch (Throwable) {
                        }
                        throw $e;
                    }
                };

                return PhysicalFence::runTarget($target, $this->connection, $databaseName, $runWork);
            });
        });
    }

    public function queryExport(ExportRef $ref, Admission $admission): ExportReceipt
    {
        $r = $this->referenced($ref->operation, $admission, 'query');
        $this->history();
        if (DbRow::str($r, 'kind') !== 'export' || DbRow::optStr($r, 'export_id') !== $ref->exportId) {
            throw new OriginalOperationMissing('Original export reference mismatch.');
        }
        $status = DbRow::str($r, 'status');
        $manifest = $status === 'succeeded' ? $this->verifiedArchive($r) : null;

        return new ExportReceipt($ref, $status === 'succeeded' ? 'ready' : $status, $manifest);
    }

    public function cancel(OperationRef $ref, Admission $admission): OperationReceipt
    {
        $row = $this->referenced($ref, $admission, 'cancel');
        $rowId = DbRow::str($row, 'id');
        $this->assertOperationHistory($row);

        return $this->connection->transaction(function () use ($rowId): OperationReceipt {
            $r = $this->table()->where('id', $rowId)->lockForUpdate()->first();
            if ($r === null) {
                throw new OriginalOperationMissing('Original operation not found');
            }
            $status = DbRow::str($r, 'status');
            if ($status === 'succeeded') {
                throw new ClaimUnavailable('Completed operation cannot be cancelled.');
            }
            if (DbRow::bool($r, 'cancel_requested')) {
                return $this->receipt($r);
            }
            $this->table()->where('id', $rowId)->update(['cancel_requested' => true, 'status' => $status === 'accepted' ? 'cancelled' : $status, 'receipt_version' => DbRow::int($r, 'receipt_version') + 1]);

            return $this->receipt($this->find($rowId));
        });
    }

    public function reconcile(OperationRef $ref, Admission $admission): OperationReceipt
    {
        $r = $this->referenced($ref, $admission, 'reconcile');
        $this->configured();
        $this->history();

        return new PhysicalFence($this->connection)->run(DbRow::str($r, 'database_name'), function (Closure $fence) use ($ref, $admission): OperationReceipt {
            $r = $this->referenced($ref, $admission, 'reconcile');
            $this->guard($r, $fence, allowDeleted: true);
            $status = DbRow::str($r, 'status');
            if (in_array($status, ['succeeded', 'cancelled'], true)) {
                return $this->query($ref, $admission);
            }
            if (! in_array($status, ['running', 'unknown'], true)) {
                throw new ClaimUnavailable('Only an original submitted attempt can be reconciled.');
            }
            $kind = DbRow::str($r, 'kind');
            if ($kind === 'drop_unactivated') {
                throw new ClaimUnavailable('Retry dropUnactivated() for unactivated compensation.');
            }
            $clusterId = DbRow::str($r, 'cluster_id');
            // A backend may release its advisory lock while a delayed command is still running.
            if ($this->backendActiveOnCluster($clusterId, DbRow::raw($r, 'backend_pid'), DbRow::optStr($r, 'backend_start'))) {
                throw new ResourceQuarantined('Original physical backend still exists; quarantine until excluded.');
            }
            if ($kind === 'export') {
                $archives = $this->archives ?? throw new ArchiveUnverified('Archive store required.');
                $manifest = $archives->recover(DbRow::str($r, 'export_id'));
                if ($manifest === null) {
                    return $this->unknown($r);
                }
                $this->assertArchive($r, $manifest);
                $fence();

                return $this->publish($r, $manifest, 'archived');
            }
            // Absence is accepted only after the original attempt was submitted and old backend excluded.
            if ($this->database(DbRow::str($r, 'database_name'), $clusterId) !== null) {
                return $this->unknown($r);
            }
            $this->verifiedDeleteArchive($r);
            $this->assertPolicy($r);
            $fence();

            return $this->publish($r, null, 'dropped');
        });
    }

    public function verifiedArchiveFor(ExportRef $ref, Admission $admission): ArchiveManifest
    {
        $receipt = $this->queryExport($ref, $admission);

        return $receipt->manifest ?? throw new ArchiveUnverified('archive_unverified: original export is not ready');
    }

    public function assertHistory(): string
    {
        return $this->history();
    }

    public function recoveryAnchor(): RecoveryAnchor
    {
        return $this->anchor ?? throw new RecoveryUnsupported('recovery_unsupported: external anchor required');
    }

    private function register(ExportIntent|DeleteIntent $intent, OperationKey $key, Admission $admission, string $kind): OperationReceipt
    {
        return $this->connection->transaction(function () use ($intent, $key, $admission, $kind): OperationReceipt {
            OperationKeys::lock($this->connection, $key, true);
            $generation = $this->history();
            $old = $this->table()->where('key_hash', $key->storageKey())->lockForUpdate()->first();
            if ($old !== null) {
                if (DbRow::str($old, 'key_namespace') !== $key->namespace
                    || DbRow::str($old, 'operation_key') !== $key->key
                    || ! hash_equals(DbRow::str($old, 'input_digest'), $intent->digest())
                    || DbRow::str($old, 'kind') !== $kind) {
                    throw new ClaimConflict('Original operation intent differs, including after tombstone.');
                }
                $admission->assertAllowed($kind, DbRow::str($old, 'resource_ref'));

                return $this->receipt($old);
            }
            $resource = $this->connection->table('tenant_pg_resources')->where('resource_ref', $intent->resourceRef)->lockForUpdate()->first();
            if ($resource === null || DbRow::raw($resource, 'deleted_at') !== null) {
                throw new ContextUnavailable;
            }
            $resourceIncarnation = DbRow::str($resource, 'incarnation');
            if ($resourceIncarnation !== $intent->incarnation) {
                throw new StaleIncarnation;
            }
            if (! in_array(DbRow::str($resource, 'status'), ['ready', 'active', 'exported', 'exporting'], true) || DbRow::str($resource, 'recovery_generation') !== $generation) {
                throw new ResourceQuarantined;
            }
            ($this->verifyBinding)($resource);
            $resourceRef = DbRow::str($resource, 'resource_ref');
            if ($this->table()->where('resource_ref', $resourceRef)->whereIn('status', ['accepted', 'running', 'unknown'])->exists()) {
                throw new ResourceQuarantined('Original target has an unresolved operation.');
            }
            if ($this->policy === null || ($this->policy)($kind, $intent, $resource) !== true) {
                throw new RetentionHistoryMissing('retention_history_missing: host policy refuses operation');
            }
            $r = [
                'id' => (string) Str::uuid7(),
                'key_hash' => $key->storageKey(),
                'key_namespace' => $key->namespace,
                'operation_key' => $key->key,
                'input_digest' => $intent->digest(),
                'kind' => $kind,
                'purpose_ref' => $intent instanceof DeleteIntent ? $intent->policyIntentRef : $intent->retentionProfileRef,
                'resource_ref' => $resourceRef,
                'incarnation' => $resourceIncarnation,
                'cluster_id' => DbRow::str($resource, 'cluster_id'),
                'database_name' => DbRow::str($resource, 'database_name'),
                'route_revision' => DbRow::str($resource, 'route_revision'),
                'recovery_generation' => $generation,
                'status' => 'accepted',
                'attempt_generation' => 0,
                'receipt_version' => 1,
                'observed_effect' => 'none',
                'cancel_requested' => false,
                'export_id' => $intent instanceof ExportIntent ? (string) Str::uuid7() : null,
                'export_ref' => $intent instanceof DeleteIntent && $intent->exportRef !== null
                    ? json_encode(['exportId' => $intent->exportRef->exportId, 'operation' => get_object_vars($intent->exportRef->operation)], JSON_THROW_ON_ERROR)
                    : null,
                'destination_ref' => $intent instanceof ExportIntent ? $intent->destinationRef : null,
                'retention_ref' => $intent instanceof ExportIntent ? $intent->retentionProfileRef : null,
                'manifest' => null,
                'backend_pid' => null,
                'backend_start' => null,
                'database_oid' => null,
            ];
            $r['intent_digest'] = CanonicalIntent::digest(['inputDigest' => $r['input_digest'], 'clusterBinding' => $r['cluster_id'], 'database' => $r['database_name'], 'routeRevision' => $r['route_revision'], 'recoveryGeneration' => $generation]);
            if ($kind === 'delete') {
                $this->verifiedDeleteArchive((object) $r);
            }
            // Anchor is write-ahead: an interrupted registration leaves an orphan that fails closed.
            $this->recoveryAnchor()->remember($r['key_hash'], ['operationId' => $r['id'], 'intentDigest' => $r['intent_digest'], 'resourceRef' => $r['resource_ref'], 'incarnation' => $r['incarnation'], 'generation' => $generation]);
            $this->table()->insert($r);

            return $this->receipt((object) $r);
        });
    }

    private function execute(string $id, Admission $admission): OperationReceipt
    {
        $row = $this->find($id);

        return new PhysicalFence($this->connection)->run(DbRow::str($row, 'database_name'), function (Closure $catalogFence) use ($id, $admission): OperationReceipt {
            $r = $this->find($id);
            $this->guard($r, $catalogFence);
            $rKind = DbRow::str($r, 'kind');
            $rResourceRef = DbRow::str($r, 'resource_ref');
            $rIncarnation = DbRow::str($r, 'incarnation');
            $rDatabaseName = DbRow::str($r, 'database_name');
            $clusterId = DbRow::str($r, 'cluster_id');
            $admission->assertAllowed($rKind, $rResourceRef);
            if (DbRow::str($r, 'status') !== 'accepted') {
                return $this->receipt($r);
            }
            ($this->verifyBinding)($this->resource($r));
            if ($rKind === 'delete') {
                $this->verifiedDeleteArchive($r);
            }

            return $this->withTargetConnection($clusterId, function (Connection $target) use (
                $catalogFence,
                $id,
                $r,
                $rKind,
                $rResourceRef,
                $rIncarnation,
                $rDatabaseName,
                $admission,
            ): OperationReceipt {
                $runWork = function (Closure $targetFence) use (
                    $catalogFence,
                    $target,
                    $id,
                    $r,
                    $rKind,
                    $rResourceRef,
                    $rIncarnation,
                    $rDatabaseName,
                    $admission,
                ): OperationReceipt {
                    $fence = static function () use ($catalogFence, $targetFence): void {
                        $catalogFence();
                        $targetFence();
                    };
                    $fence();
                    $database = $this->databaseOn($target, $rDatabaseName) ?? throw new ClaimUnavailable('Physical target missing before submission.');
                    $databaseOidRaw = DbRow::raw($database, 'oid');
                    $databaseOid = (is_int($databaseOidRaw) || is_string($databaseOidRaw)) ? (string) $databaseOidRaw : throw new ClaimUnavailable('Database OID missing.');
                    $backend = $target->selectOne('SELECT pid,backend_start::text AS started FROM pg_stat_activity WHERE pid=pg_backend_pid()');
                    if (! is_object($backend)) {
                        throw new ClaimUnavailable('Backend identity unavailable.');
                    }
                    $rId = DbRow::str($r, 'id');
                    $this->connection->transaction(function () use ($rId, $rResourceRef, $rIncarnation, $rKind, $databaseOid, $backend): void {
                        if ($this->table()->where('id', $rId)->where('status', 'accepted')->where('cancel_requested', false)->update(['status' => 'running', 'attempt_generation' => 1, 'receipt_version' => 2, 'database_oid' => $databaseOid, 'backend_pid' => DbRow::raw($backend, 'pid'), 'backend_start' => DbRow::str($backend, 'started')]) !== 1) {
                            throw new ClaimUnavailable('Attempt changed before submission.');
                        }
                        $this->connection->table('tenant_pg_resources')->where('resource_ref', $rResourceRef)->where('incarnation', $rIncarnation)->update(['status' => $rKind === 'export' ? 'exporting' : 'deleting']);
                    });
                    $r = $this->find($id);
                    try {
                        $this->checkpoint('before-effect', $r);
                        $this->guard($r, $fence);
                        $admission->assertAllowed($rKind, $rResourceRef);
                        $this->assertPolicy($r);
                        if (DbRow::bool($this->find($id), 'cancel_requested')) {
                            return $this->publish($r, null, 'none');
                        }
                        if ($rKind === 'export') {
                            $archives = $this->archives ?? throw new ArchiveUnverified('Archive store required.');
                            $manifest = $archives->write($this->resource($r), $id, DbRow::str($r, 'export_id'), DbRow::str($r, 'destination_ref'));
                            $this->checkpoint('after-export', $r);
                            $this->guard($r, $fence);
                            $this->assertArchive($r, $manifest);

                            return $this->publish($r, $manifest, 'archived');
                        }
                        $this->verifiedDeleteArchive($r);
                        ($this->verifyBinding)($this->resource($r));
                        $this->guard($r, $fence);
                        $now = $this->databaseOn($target, $rDatabaseName);
                        $nowOid = $now === null ? null : DbRow::raw($now, 'oid');
                        if ($now === null || (! is_int($nowOid) && ! is_string($nowOid)) || (string) $nowOid !== DbRow::optStr($r, 'database_oid')) {
                            throw new ClaimUnavailable('Original database changed before DROP.');
                        }
                        // Direct pinned PDO: Illuminate must never reconnect/retry a lost DDL reply.
                        $pdo = $target->getPdo();
                        $fence();
                        $pdo->exec('DROP DATABASE '.PostgresIdentifier::quote($rDatabaseName));
                        $this->checkpoint('after-drop', $r);
                        $this->guard($r, $fence);
                        if ($this->databaseOn($target, $rDatabaseName) !== null) {
                            throw new ClaimUnavailable('DROP has not been observed.');
                        }

                        return $this->publish($r, null, 'dropped');
                    } catch (Throwable $e) {
                        try {
                            $this->unknown($this->find($id));
                        } catch (Throwable) {
                        }
                        throw $e;
                    }
                };

                return PhysicalFence::runTarget($target, $this->connection, $rDatabaseName, $runWork);
            });
        });
    }

    private function publish(object $r, ?ArchiveManifest $manifest, string $effect): OperationReceipt
    {
        $this->history();
        $id = DbRow::str($r, 'id');
        $expectedAttemptGeneration = DbRow::int($r, 'attempt_generation');
        $resourceRef = DbRow::str($r, 'resource_ref');
        $incarnation = DbRow::str($r, 'incarnation');

        return $this->connection->transaction(function () use ($r, $id, $expectedAttemptGeneration, $resourceRef, $incarnation, $manifest, $effect): OperationReceipt {
            $current = $this->table()->where('id', $id)->lockForUpdate()->first();
            $resource = $this->resource($r);
            if ($current === null || ! in_array(DbRow::str($current, 'status'), ['running', 'unknown'], true) || DbRow::int($current, 'attempt_generation') !== $expectedAttemptGeneration) {
                throw new ClaimUnavailable('Attempt changed before publication.');
            }
            $cancel = DbRow::bool($current, 'cancel_requested');
            $status = $cancel ? 'cancelled' : 'succeeded';
            $receiptVersion = DbRow::int($current, 'receipt_version') + 1;
            $changes = ['status' => $status, 'observed_effect' => $effect, 'receipt_version' => $receiptVersion];
            if ($manifest !== null) {
                $changes['manifest'] = json_encode(get_object_vars($manifest), JSON_THROW_ON_ERROR);
            }
            $this->table()->where('id', $id)->update($changes);
            $target = ['status' => $effect === 'dropped' ? 'deleted' : ($cancel ? 'quarantined' : 'exported')];
            if ($effect === 'dropped') {
                $target['deleted_at'] = new DateTimeImmutable;
                $target['capacity_released'] = true;
            }
            $updated = $this->connection->table('tenant_pg_resources')
                ->where('resource_ref', $resourceRef)->where('incarnation', $incarnation)->whereNull('deleted_at')->update($target);
            if ($updated !== 1) {
                throw new ClaimUnavailable('Resource changed before publication.');
            }
            // An observed DROP removed the database, including when the receipt is cancelled.
            if ($effect === 'dropped') {
                $this->releaseDatabaseCapacity($resource);
            }
            $this->connection->table('tenant_pg_lifecycle_outbox')->insert(['operation_id' => $id, 'resource_ref' => $resourceRef, 'incarnation' => $incarnation, 'effect' => $effect, 'receipt_version' => $receiptVersion]);

            return $this->receipt($this->find($id));
        });
    }

    private function publishUnactivatedDrop(string $opId, string $resourceRef, string $incarnation, OperationKey $claimKey, bool $dropped): OperationReceipt
    {
        if ($this->anchor !== null) {
            $this->history();
        }

        return $this->connection->transaction(function () use ($opId, $resourceRef, $incarnation, $claimKey, $dropped): OperationReceipt {
            $current = $this->table()->where('id', $opId)->lockForUpdate()->first();
            if ($current === null
                || DbRow::str($current, 'kind') !== 'drop_unactivated'
                || ! in_array(DbRow::str($current, 'status'), ['running', 'unknown'], true)) {
                throw new ClaimUnavailable('Unactivated drop attempt changed before publication.');
            }

            $resource = $this->connection->table('tenant_pg_resources')
                ->where('resource_ref', $resourceRef)
                ->lockForUpdate()
                ->first();
            if ($resource === null
                || DbRow::raw($resource, 'deleted_at') !== null
                || DbRow::str($resource, 'incarnation') !== $incarnation
                || DbRow::str($resource, 'status') !== 'deleting') {
                throw new ClaimUnavailable('Unactivated resource changed before publication.');
            }

            $provision = $this->connection->table('tenant_pg_provision_attempts')
                ->where('key_hash', $claimKey->storageKey())
                ->lockForUpdate()
                ->first();
            if ($provision === null
                || DbRow::str($provision, 'resource_ref') !== $resourceRef
                || DbRow::str($provision, 'incarnation') !== $incarnation
                || DbRow::str($provision, 'cluster_id') !== DbRow::str($resource, 'cluster_id')
                || DbRow::str($provision, 'database_name') !== DbRow::str($resource, 'database_name')) {
                throw new ClaimConflict('Original provisioning claim mismatch before publication.');
            }
            if (in_array(DbRow::str($provision, 'status'), ['accepted', 'running', 'unknown'], true)) {
                $this->closeProvisionAttempt($provision);
            }

            $receiptVersion = DbRow::int($current, 'receipt_version') + 1;
            $effect = $dropped ? 'dropped' : 'none';
            $this->table()->where('id', $opId)->update([
                'status' => DbRow::bool($current, 'cancel_requested') ? 'cancelled' : 'succeeded',
                'observed_effect' => $effect,
                'receipt_version' => $receiptVersion,
            ]);

            $updated = $this->connection->table('tenant_pg_resources')
                ->where('resource_ref', $resourceRef)
                ->where('incarnation', $incarnation)
                ->where('status', 'deleting')
                ->where('capacity_released', false)
                ->whereNull('deleted_at')
                ->update($dropped ? [
                    'status' => 'deleted',
                    'deleted_at' => new DateTimeImmutable,
                    'capacity_released' => true,
                ] : ['status' => 'quarantined']);
            if ($updated !== 1) {
                throw new ClaimUnavailable('Resource changed before publication.');
            }

            if ($dropped) {
                $this->releaseDatabaseCapacity($resource);
            }

            $this->connection->table('tenant_pg_lifecycle_outbox')->insert([
                'operation_id' => $opId,
                'resource_ref' => $resourceRef,
                'incarnation' => $incarnation,
                'effect' => $effect,
                'receipt_version' => $receiptVersion,
            ]);

            return $this->receipt($this->find($opId));
        });
    }

    private function closeProvisionAttempt(object $provision): void
    {
        $changes = ['status' => 'cancelled'];
        if (property_exists($provision, 'cancel_requested')) {
            $changes['cancel_requested'] = true;
        }
        if (property_exists($provision, 'observed_effect')) {
            $changes['observed_effect'] = 'quarantined';
        }
        if (property_exists($provision, 'receipt_version')) {
            $changes['receipt_version'] = DbRow::int($provision, 'receipt_version') + 1;
        }

        $this->connection->table('tenant_pg_provision_attempts')
            ->where('id', DbRow::str($provision, 'id'))
            ->whereIn('status', ['accepted', 'running', 'unknown'])
            ->update($changes);
    }

    private function markUnactivatedDropUnknown(string $opId): void
    {
        $this->connection->transaction(function () use ($opId): void {
            $current = $this->table()->where('id', $opId)->lockForUpdate()->first();
            if ($current !== null && in_array(DbRow::str($current, 'status'), ['running', 'unknown'], true)) {
                $this->table()->where('id', $opId)->update([
                    'status' => 'unknown',
                    'observed_effect' => 'quarantined',
                    'receipt_version' => DbRow::int($current, 'receipt_version') + 1,
                ]);
            }
        });
    }

    private function assertSafeToDropUnactivated(
        Connection $target,
        string $databaseName,
        string $liveOid,
        string $resourceRef,
        string $incarnation,
    ): void {
        $this->assertClusterDatabaseSafe($target, $databaseName, $liveOid);

        $resource = $this->connection->table('tenant_pg_resources')->where('resource_ref', $resourceRef)->first();
        if ($resource === null
            || DbRow::raw($resource, 'deleted_at') !== null
            || DbRow::str($resource, 'incarnation') !== $incarnation
            || DbRow::str($resource, 'status') !== 'deleting') {
            throw new ResourceQuarantined('Target resource is no longer eligible for unactivated drop.');
        }
    }

    private function assertClusterDatabaseSafe(Connection $target, string $databaseName, string $liveOid): void
    {
        $db = $this->databaseOn($target, $databaseName);
        if ($db === null) {
            throw new ClaimUnavailable('Original database disappeared before safety checks.');
        }

        $oidRaw = DbRow::raw($db, 'oid');
        if ((! is_int($oidRaw) && ! is_string($oidRaw)) || (string) $oidRaw !== $liveOid) {
            throw new ClaimUnavailable('Original database OID changed before DROP.');
        }

        if (DbRow::bool($db, 'datistemplate')) {
            throw new ResourceQuarantined('Refusing to drop a template database.');
        }

        $current = $target->selectOne('SELECT current_database() AS name');
        if (is_object($current) && DbRow::optStr($current, 'name') === $databaseName) {
            throw new ResourceQuarantined('Refusing to drop the active management database.');
        }

        if ($target->selectOne('SELECT 1 AS present FROM pg_catalog.pg_prepared_xacts WHERE database = ? LIMIT 1', [$databaseName]) !== null) {
            throw new ResourceQuarantined('Refusing to drop database with open prepared transactions.');
        }

        if ($target->selectOne('SELECT 1 AS present FROM pg_catalog.pg_replication_slots WHERE datoid = CAST(? AS oid) OR database = ? LIMIT 1', [$liveOid, $databaseName]) !== null) {
            throw new ResourceQuarantined('Refusing to drop database with active replication slots.');
        }

        if ($target->selectOne('SELECT 1 AS present FROM pg_catalog.pg_subscription WHERE subdbid = CAST(? AS oid) LIMIT 1', [$liveOid]) !== null) {
            throw new ResourceQuarantined('Refusing to drop database with active logical replication subscriptions.');
        }
    }

    private function verifyTargetMarker(
        string $clusterId,
        string $databaseName,
        string $resourceRef,
        string $incarnation,
        string $recoveryGeneration,
    ): void {
        if ($this->clusters !== null) {
            $route = $this->clusters->managementRouteFor($clusterId, $databaseName);
        } else {
            $route = DbRow::configMap($this->connection);
            $route['database'] = $databaseName;
        }
        $route = PostgresRoute::withConnectionDefaults($route, DbRow::configMap($this->connection));
        if (! PostgresRoute::isDirect($route)) {
            throw new ClaimUnavailable('Target management route must be direct and non-persistent.');
        }

        try {
            $pdo = (new PostgresConnector)->connect($route);
        } catch (Throwable $failure) {
            throw new ClaimUnavailable('Target physical database marker could not be inspected: '.$failure->getMessage());
        }

        try {
            SchemaSearchPath::default()->apply($pdo);
            $stmt = $pdo->query('SELECT protocol, owner_id, resource_ref, incarnation, recovery_generation FROM public.tenant_binding');
            $markers = $stmt !== false ? $stmt->fetchAll(PDO::FETCH_ASSOC) : false;
        } catch (Throwable $failure) {
            throw new ClaimUnavailable('Target physical database marker could not be verified: '.$failure->getMessage());
        } finally {
            try {
                SchemaSearchPath::reset($pdo);
            } catch (Throwable) {
            }
            $pdo = null;
        }

        $expectedMarker = [
            'protocol' => 'tenant.binding/1',
            'owner_id' => 'tenant-postgres',
            'resource_ref' => $resourceRef,
            'incarnation' => $incarnation,
            'recovery_generation' => $recoveryGeneration,
        ];
        if ($markers !== [$expectedMarker]) {
            throw new ClaimUnavailable('Target physical database marker does not match unactivated resource.');
        }
    }

    private function releaseDatabaseCapacity(object $resource): void
    {
        $clusterId = DbRow::str($resource, 'cluster_id');
        $released = $this->connection->table('tenant_pg_clusters')->where('id', $clusterId)->where('database_count', '>', 0)->decrement('database_count');
        if ($released !== 1) {
            throw new ClaimUnavailable('Cluster capacity cannot be released.');
        }
    }

    private function unknown(object $r): OperationReceipt
    {
        $id = DbRow::str($r, 'id');
        $resourceRef = DbRow::str($r, 'resource_ref');
        $incarnation = DbRow::str($r, 'incarnation');
        $this->connection->transaction(function () use ($id, $resourceRef, $incarnation): void {
            $current = $this->table()->where('id', $id)->lockForUpdate()->first();
            if ($current !== null && in_array(DbRow::str($current, 'status'), ['running', 'unknown'], true)) {
                $this->table()->where('id', $id)->update(['status' => 'unknown', 'observed_effect' => 'quarantined', 'receipt_version' => DbRow::int($current, 'receipt_version') + 1]);
                $this->connection->table('tenant_pg_resources')->where('resource_ref', $resourceRef)->where('incarnation', $incarnation)->update(['status' => 'quarantined']);
            }
        });

        return $this->receipt($this->find($id));
    }

    private function verifiedDeleteArchive(object $r): ArchiveManifest
    {
        $exportRefRaw = DbRow::optStr($r, 'export_ref');
        if ($exportRefRaw === null) {
            throw new ArchiveUnverified('archive_unverified: retention requires original export');
        }
        $ref = DbRow::exportRef($exportRefRaw);
        $export = $this->find($ref->operation->operationId);
        $rRef = DbRow::str($r, 'resource_ref');
        $rIncarnation = DbRow::str($r, 'incarnation');
        if (DbRow::str($export, 'kind') !== 'export'
            || DbRow::str($export, 'status') !== 'succeeded'
            || DbRow::optStr($export, 'export_id') !== $ref->exportId
            || DbRow::str($export, 'key_namespace') !== $ref->operation->namespace
            || DbRow::str($export, 'resource_ref') !== $rRef
            || DbRow::str($export, 'incarnation') !== $rIncarnation
            || $ref->operation->resourceRef !== $rRef
            || $ref->operation->incarnation !== $rIncarnation
            || DbRow::str($export, 'route_revision') !== DbRow::str($r, 'route_revision')
            || DbRow::str($export, 'recovery_generation') !== DbRow::str($r, 'recovery_generation')) {
            throw new ArchiveUnverified('archive_unverified: original export binding differs');
        }
        // Preserve the source guarantee: a newer interrupted export invalidates older readiness.
        if ($this->table()->where('resource_ref', $rRef)->where('incarnation', $rIncarnation)->where('kind', 'export')->where('id', '>', DbRow::str($export, 'id'))->exists()) {
            throw new ArchiveUnverified('archive_unverified: newer export supersedes original readiness');
        }

        return $this->verifiedArchive($export);
    }

    private function verifiedArchive(object $r): ArchiveManifest
    {
        $manifestJson = DbRow::optStr($r, 'manifest');
        if ($manifestJson === null) {
            throw new ArchiveUnverified('archive_unverified: manifest unavailable');
        }
        $m = DbRow::manifest($manifestJson);
        $this->assertArchive($r, $m);

        return $m;
    }

    private function assertArchive(object $r, ArchiveManifest $m): void
    {
        if ($m->operationId !== DbRow::str($r, 'id')
            || $m->exportId !== DbRow::optStr($r, 'export_id')
            || $m->resourceRef !== DbRow::str($r, 'resource_ref')
            || $m->incarnation !== DbRow::str($r, 'incarnation')
            || $m->routeRevision !== DbRow::str($r, 'route_revision')
            || $m->recoveryGeneration !== DbRow::str($r, 'recovery_generation')
            || $m->destinationRef !== DbRow::optStr($r, 'destination_ref')
            || $this->archives === null
            || ! $this->archives->verify($m)) {
            throw new ArchiveUnverified('archive_unverified: bytes or original ownership differ');
        }
    }

    private function resource(object $r, bool $allowDeleted = false): object
    {
        $resource = $this->connection->table('tenant_pg_resources')->where('resource_ref', DbRow::str($r, 'resource_ref'))->first();
        if ($resource === null || (! $allowDeleted && DbRow::raw($resource, 'deleted_at') !== null)) {
            throw new ContextUnavailable;
        }
        if (DbRow::str($resource, 'incarnation') !== DbRow::str($r, 'incarnation')) {
            throw new StaleIncarnation;
        }
        if (DbRow::str($resource, 'route_revision') !== DbRow::str($r, 'route_revision')) {
            throw new StaleRoute;
        }
        if (DbRow::str($resource, 'cluster_id') !== DbRow::str($r, 'cluster_id')
            || DbRow::str($resource, 'database_name') !== DbRow::str($r, 'database_name')
            || DbRow::str($resource, 'recovery_generation') !== DbRow::str($r, 'recovery_generation')) {
            throw new ResourceQuarantined;
        }

        return $resource;
    }

    /** @param Closure(): void $fence */
    private function guard(object $r, Closure $fence, bool $allowDeleted = false): void
    {
        $fence();
        $generation = $this->history();
        if ($generation !== DbRow::str($r, 'recovery_generation')) {
            throw new ResourceQuarantined('Stale recovery generation.');
        }
        $this->resource($r, $allowDeleted);
        $fence();
    }

    private function referenced(OperationRef $ref, Admission $admission, string $purpose): object
    {
        $admission->assertAllowed($purpose, $ref->resourceRef);
        $r = $this->find($ref->operationId);
        if (DbRow::str($r, 'key_namespace') !== $ref->namespace || DbRow::str($r, 'resource_ref') !== $ref->resourceRef || DbRow::str($r, 'incarnation') !== $ref->incarnation) {
            throw new OriginalOperationMissing('Original operation reference differs.');
        }

        return $r;
    }

    private function assertPolicy(object $r): void
    {
        $kind = DbRow::str($r, 'kind');
        if ($kind === 'export') {
            $intent = new ExportIntent(DbRow::str($r, 'resource_ref'), DbRow::str($r, 'incarnation'), DbRow::str($r, 'destination_ref'), DbRow::str($r, 'retention_ref'));
        } else {
            $exportRefJson = DbRow::optStr($r, 'export_ref');
            $ref = $exportRefJson === null ? null : DbRow::exportRef($exportRefJson);
            $intent = new DeleteIntent(DbRow::str($r, 'resource_ref'), DbRow::str($r, 'incarnation'), $ref, DbRow::str($r, 'purpose_ref'));
        }
        if ($this->policy === null || ($this->policy)($kind, $intent, $this->resource($r, allowDeleted: true)) !== true) {
            throw new RetentionHistoryMissing('retention_history_missing: host policy refuses operation');
        }
    }

    private function configured(): void
    {
        if ($this->archives === null || $this->policy === null) {
            throw new ArchiveUnverified('Qualified archive writer/verifier and explicit retention policy required.');
        }
        $this->history();
    }

    private function history(): string
    {
        return AnchorHistory::assertCurrent($this->connection, $this->recoveryAnchor());
    }

    private function assertOperationHistory(object $row): void
    {
        if ($this->anchor !== null || DbRow::str($row, 'kind') !== 'drop_unactivated') {
            $this->history();
        }
    }

    private function table(): Builder
    {
        return $this->connection->table('tenant_pg_lifecycle_operations');
    }

    private function find(string $id): object
    {
        return $this->table()->where('id', $id)->first() ?? throw new OriginalOperationMissing('Original operation not found');
    }

    /**
     * @template T
     *
     * @param  Closure(Connection): T  $work
     * @return T
     */
    private function withTargetConnection(string $clusterId, Closure $work): mixed
    {
        if ($this->clusters === null) {
            return $work($this->connection);
        }

        $catalogConfig = DbRow::configMap($this->connection);
        $route = PostgresRoute::withConnectionDefaults($this->clusters->managementRouteFor($clusterId), $catalogConfig);
        if (! PostgresRoute::isDirect($route)) {
            throw new ClaimUnavailable('Cluster lifecycle management route must be direct.');
        }

        $routePort = $route['port'] ?? 5432;
        $catalogPort = $catalogConfig['port'] ?? 5432;
        if (($route['host'] ?? null) === ($catalogConfig['host'] ?? null)
            && (is_int($routePort) || is_string($routePort))
            && (is_int($catalogPort) || is_string($catalogPort))
            && (int) $routePort === (int) $catalogPort
            && ($route['database'] ?? null) === ($catalogConfig['database'] ?? null)
            && ($route['username'] ?? null) === ($catalogConfig['username'] ?? null)) {
            return $work($this->connection);
        }

        $target = new ConnectionFactory(new Container)->make($route, 'tenant-pg-cluster-lifecycle');
        try {
            if ($target->transactionLevel() !== 0) {
                throw new ClaimUnavailable('Cluster lifecycle operation must run outside a transaction.');
            }

            return $work($target);
        } finally {
            $target->disconnect();
        }
    }

    private function databaseOn(Connection $target, string $database): ?object
    {
        if (preg_match('/^[A-Za-z0-9_]{1,63}$/D', $database) !== 1) {
            throw new ClaimUnavailable('Invalid physical identifier.');
        }

        $row = $target->selectOne('SELECT oid, datistemplate FROM pg_catalog.pg_database WHERE datname = ?', [$database]);

        return is_object($row) ? $row : null;
    }

    private function database(string $database, ?string $clusterId = null): ?object
    {
        if ($clusterId === null || $this->clusters === null) {
            return $this->databaseOn($this->connection, $database);
        }

        return $this->withTargetConnection(
            $clusterId,
            fn (Connection $target): ?object => $this->databaseOn($target, $database),
        );
    }

    private function backendActiveOnCluster(string $clusterId, mixed $pid, ?string $started): bool
    {
        if ($pid === null || $started === null) {
            return false;
        }

        return $this->withTargetConnection(
            $clusterId,
            static fn (Connection $target): bool => $target->selectOne(
                'SELECT pid FROM pg_stat_activity WHERE pid = ? AND backend_start::text = ?',
                [$pid, $started],
            ) !== null,
        );
    }

    private function reference(OperationReceipt $r): OperationRef
    {
        $key = $r->key ?? throw new OriginalOperationMissing('Operation key is missing.');

        return new OperationRef($key->namespace, $r->operationId, $r->resourceRef, $r->incarnation);
    }

    private function receipt(object $r): OperationReceipt
    {
        $kind = DbRow::str($r, 'kind');
        $keyNamespace = DbRow::str($r, 'key_namespace');
        $id = DbRow::str($r, 'id');
        $resourceRef = DbRow::str($r, 'resource_ref');
        $incarnation = DbRow::str($r, 'incarnation');
        $ref = $kind === 'export' ? new ExportRef(DbRow::str($r, 'export_id'), new OperationRef($keyNamespace, $id, $resourceRef, $incarnation)) : null;

        return new OperationReceipt(
            $id,
            DbRow::str($r, 'intent_digest'),
            $resourceRef,
            $incarnation,
            DbRow::int($r, 'attempt_generation'),
            DbRow::str($r, 'status'),
            DbRow::int($r, 'receipt_version'),
            DbRow::str($r, 'observed_effect'),
            DbRow::bool($r, 'cancel_requested'),
            new OperationKey($keyNamespace, DbRow::str($r, 'operation_key')),
            $ref,
        );
    }

    private function checkpoint(string $point, object $r): void
    {
        if ($this->checkpoint !== null) {
            ($this->checkpoint)($point, $r);
        }
    }
}
