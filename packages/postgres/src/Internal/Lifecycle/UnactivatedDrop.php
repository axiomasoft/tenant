<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Lifecycle;

use Closure;
use DateTimeImmutable;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use Packman\Attributes\Internal;
use Tenant\Exceptions\Context\ContextUnavailable;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Postgres\Admission;
use Tenant\Postgres\Enums\ObservedEffect;
use Tenant\Postgres\Enums\OperationStatus;
use Tenant\Postgres\Exceptions\Claim\ClaimConflict;
use Tenant\Postgres\Exceptions\Claim\ClaimUnavailable;
use Tenant\Postgres\Exceptions\ResourceQuarantined;
use Tenant\Postgres\Internal\Claim\CanonicalIntent;
use Tenant\Postgres\Internal\Database\DbRow;
use Tenant\Postgres\Internal\Database\PostgresIdentifier;
use Tenant\Postgres\Internal\Database\ResourceStatus;
use Tenant\Postgres\Internal\Recovery\PhysicalFence;
use Tenant\Postgres\OperationKey;
use Tenant\Postgres\OperationReceipt;
use Throwable;

/**
 * Saga compensation for a provisioning claim that never activated: records a drop_unactivated
 * operation, verifies the original database (OID, marker, safety) under catalog and target fences,
 * submits DROP DATABASE and publishes the receipt. Retries are idempotent per claim key.
 */
#[Internal]
final readonly class UnactivatedDrop
{
    public function __construct(
        private Connection $connection,
        private LifecycleOperations $operations,
        private ClusterTargets $targets,
    ) {}

    /**
     * Archive-free saga compensation dropping an unactivated provisioning database under physical fencing.
     */
    public function drop(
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

        if ($this->operations->hasAnchor()) {
            $this->operations->history();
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
        $existingOp = $this->operations->table()->where('key_hash', $compKeyHash)->first();

        if ($existingOp !== null && DbRow::str($existingOp, 'status') === OperationStatus::Cancelled->value && DbRow::str($existingOp, 'observed_effect') === ObservedEffect::None->value) {
            $this->operations->resource($existingOp);

            return $this->operations->receipt($existingOp);
        }

        if (DbRow::raw($initialResource, 'deleted_at') !== null || DbRow::str($initialResource, 'status') === ResourceStatus::Deleted->value) {
            if ($this->targets->database($databaseName, $clusterId) !== null) {
                throw new ClaimUnavailable('Refusing compensation retry against a reused database name.');
            }
            if ($existingOp !== null && DbRow::operationStatus($existingOp)->isSettled()) {
                $recordedOid = DbRow::optStr($existingOp, 'database_oid');
                if ($expectedDatabaseOid !== null && $recordedOid !== null && $recordedOid !== $expectedDatabaseOid) {
                    throw new ClaimUnavailable('Original database OID differs on compensation retry.');
                }

                return $this->operations->receipt($existingOp);
            }

            throw new ContextUnavailable;
        }

        $initialStatus = DbRow::str($initialResource, 'status');
        $initialGeneration = DbRow::str($initialResource, 'recovery_generation');
        $resumableDelete = $initialStatus === ResourceStatus::Deleting->value
            && $existingOp !== null
            && DbRow::operationStatus($existingOp)->isInFlight();
        if ($initialStatus !== ResourceStatus::Provisioning->value && ! $resumableDelete) {
            throw new ResourceQuarantined('Activated or non-provisioning database cannot be dropped via unactivated compensation.');
        }

        $request = new DropRequest($resourceRef, $incarnation, $claimKey, $databaseName, $clusterId, $expectedDatabaseOid, $compKeyHash, $initialGeneration);

        return new PhysicalFence($this->connection)->run(
            $databaseName,
            fn (Closure $catalogFence): OperationReceipt => $this->underCatalogFence($request, $catalogFence),
        );
    }

    /** @param Closure(): void $catalogFence */
    private function underCatalogFence(DropRequest $request, Closure $catalogFence): OperationReceipt
    {
        $catalogFence();
        $generation = $this->operations->hasAnchor() ? $this->operations->history() : null;
        if ($generation !== null && $request->initialGeneration !== $generation) {
            throw new ResourceQuarantined('Stale recovery generation.');
        }

        return $this->targets->run(
            $request->clusterId,
            fn (Connection $target): OperationReceipt => PhysicalFence::runTarget(
                $target,
                $this->connection,
                $request->databaseName,
                fn (Closure $targetFence): OperationReceipt => $this->underBothFences(
                    $request,
                    $target,
                    $generation,
                    static function () use ($catalogFence, $targetFence): void {
                        $catalogFence();
                        $targetFence();
                    },
                ),
            ),
        );
    }

    /** @param Closure(): void $assertBothFences */
    private function underBothFences(DropRequest $request, Connection $target, ?string $generation, Closure $assertBothFences): OperationReceipt
    {
        $assertBothFences();

        $liveDb = $this->targets->databaseOn($target, $request->databaseName);
        $liveOid = null;
        if ($liveDb !== null) {
            $liveOidRaw = DbRow::raw($liveDb, 'oid');
            $liveOid = (is_int($liveOidRaw) || is_string($liveOidRaw))
                ? (string) $liveOidRaw
                : throw new ClaimUnavailable('Database OID missing.');
            if ($request->expectedOid !== null && $liveOid !== $request->expectedOid) {
                throw new ClaimUnavailable('Physical database OID does not match original unactivated database.');
            }
            if ($request->expectedOid !== null) {
                $this->targets->assertSafeToDrop($target, $request->databaseName, $request->expectedOid);
                $this->targets->verifyMarker($request->clusterId, $request->databaseName, $request->resourceRef, $request->incarnation, $generation ?? $request->initialGeneration);
            }
        }

        /** @var array{opId: string, done: ?OperationReceipt, generation: string} $claimed */
        $claimed = $this->connection->transaction(fn (): array => $this->claim($request, $generation, $liveDb, $liveOid));
        if ($claimed['done'] !== null) {
            return $claimed['done'];
        }

        return $this->submit($request, $target, $claimed['opId'], $claimed['generation'], $liveOid, $assertBothFences);
    }

    /**
     * Records (or resumes) the drop_unactivated operation and moves the resource to `deleting` inside one
     * catalog transaction, after re-reading every row the compensation depends on under row locks.
     *
     * @return array{opId: string, done: ?OperationReceipt, generation: string}
     */
    private function claim(DropRequest $request, ?string $generation, ?object $liveDb, ?string $liveOid): array
    {
        $resource = $this->connection->table('tenant_pg_resources')
            ->where('resource_ref', $request->resourceRef)
            ->lockForUpdate()
            ->first();
        if ($resource === null) {
            throw new ContextUnavailable;
        }
        if (DbRow::str($resource, 'incarnation') !== $request->incarnation) {
            throw new StaleIncarnation;
        }
        if (DbRow::str($resource, 'database_name') !== $request->databaseName || DbRow::str($resource, 'cluster_id') !== $request->clusterId) {
            throw new ResourceQuarantined('Target binding changed before unactivated drop.');
        }

        $existingOp = $this->operations->table()->where('key_hash', $request->keyHash)->lockForUpdate()->first();
        if (DbRow::raw($resource, 'deleted_at') !== null || DbRow::str($resource, 'status') === ResourceStatus::Deleted->value) {
            if ($liveDb !== null) {
                throw new ClaimUnavailable('Refusing compensation retry against a reused database name.');
            }
            if ($existingOp !== null && DbRow::operationStatus($existingOp)->isSettled()) {
                $recordedOid = DbRow::optStr($existingOp, 'database_oid');
                if ($request->expectedOid !== null && $recordedOid !== null && $recordedOid !== $request->expectedOid) {
                    throw new ClaimUnavailable('Original database OID differs on compensation retry.');
                }

                return [
                    'opId' => DbRow::str($existingOp, 'id'),
                    'done' => $this->operations->receipt($existingOp),
                    'generation' => DbRow::str($resource, 'recovery_generation'),
                ];
            }

            throw new ContextUnavailable;
        }

        if ($existingOp !== null && DbRow::str($existingOp, 'status') === OperationStatus::Cancelled->value && DbRow::str($existingOp, 'observed_effect') === ObservedEffect::None->value) {
            return [
                'opId' => DbRow::str($existingOp, 'id'),
                'done' => $this->operations->receipt($existingOp),
                'generation' => DbRow::str($resource, 'recovery_generation'),
            ];
        }

        $provision = $this->connection->table('tenant_pg_provision_attempts')
            ->where('key_hash', $request->claimKey->storageKey())
            ->lockForUpdate()
            ->first();
        if ($provision === null
            || DbRow::str($provision, 'key_namespace') !== $request->claimKey->namespace
            || DbRow::str($provision, 'operation_key') !== $request->claimKey->key
            || DbRow::str($provision, 'resource_ref') !== $request->resourceRef
            || DbRow::str($provision, 'incarnation') !== $request->incarnation
            || DbRow::str($provision, 'database_name') !== $request->databaseName
            || DbRow::str($provision, 'cluster_id') !== $request->clusterId) {
            throw new ClaimConflict('Original provisioning claim mismatch.');
        }

        $signupKey = DbRow::optStr($resource, 'signup_key');
        if ($signupKey !== null && ! hash_equals($signupKey, $request->claimKey->storageKey())) {
            throw new ClaimConflict('Resource provisioning signup key differs.');
        }

        $resourceGeneration = DbRow::str($resource, 'recovery_generation');
        if ($generation !== null && $resourceGeneration !== $generation) {
            throw new ResourceQuarantined('Stale recovery generation.');
        }

        $resourceId = DbRow::str($resource, 'id');
        $activatedOperationExists = $this->connection->table('tenant_pg_operations')
            ->where('resource_id', $resourceId)
            ->orWhere(static function (Builder $query) use ($request): void {
                $query->where('resource_ref', $request->resourceRef)->where('incarnation', $request->incarnation);
            })
            ->exists();
        if ($activatedOperationExists) {
            throw new ResourceQuarantined('Activated claim operation exists; cannot drop unactivated.');
        }

        $status = DbRow::str($resource, 'status');
        $resumable = $status === ResourceStatus::Deleting->value
            && $existingOp !== null
            && DbRow::operationStatus($existingOp)->isInFlight();
        if ($status !== ResourceStatus::Provisioning->value && ! $resumable) {
            throw new ResourceQuarantined('Activated or non-provisioning database cannot be dropped via unactivated compensation.');
        }

        if ($liveOid !== null && $request->expectedOid === null) {
            throw new ClaimUnavailable('Supply the independently retained original database OID before compensation.');
        }

        $recordedOid = $existingOp === null ? null : DbRow::optStr($existingOp, 'database_oid');
        if ($request->expectedOid !== null && $recordedOid !== null && $request->expectedOid !== $recordedOid) {
            throw new ClaimUnavailable('Original database OID differs on compensation retry.');
        }
        if ($liveOid === null && $request->expectedOid !== null && $recordedOid === null) {
            throw new ClaimUnavailable('Expected physical database missing.');
        }

        if ($existingOp !== null) {
            $opId = DbRow::str($existingOp, 'id');
            $this->operations->table()->where('id', $opId)->update([
                'status' => OperationStatus::Running->value,
                'attempt_generation' => DbRow::int($existingOp, 'attempt_generation') + 1,
                'receipt_version' => DbRow::int($existingOp, 'receipt_version') + 1,
                'database_oid' => $request->expectedOid ?? $recordedOid,
            ]);
        } else {
            $opId = $this->insertOperation($request, $resource, $generation, $resourceGeneration);
        }

        if (DbRow::str($provision, 'status') === OperationStatus::Accepted->value) {
            $this->closeProvisionAttempt($provision);
        }

        $updated = $this->connection->table('tenant_pg_resources')
            ->where('id', $resourceId)
            ->whereIn('status', [ResourceStatus::Provisioning->value, ResourceStatus::Deleting->value])
            ->where('incarnation', $request->incarnation)
            ->whereNull('deleted_at')
            ->update(['status' => ResourceStatus::Deleting->value]);
        if ($updated !== 1) {
            throw new ResourceQuarantined('Concurrent activation or resource state change excluded unactivated drop.');
        }

        return ['opId' => $opId, 'done' => null, 'generation' => $resourceGeneration];
    }

    /** Inserts the first drop_unactivated row; with an external anchor the key is remembered there first. */
    private function insertOperation(DropRequest $request, object $resource, ?string $generation, string $resourceGeneration): string
    {
        $opId = (string) Str::uuid7();
        $effectiveGeneration = $generation ?? $resourceGeneration;
        $inputDigest = CanonicalIntent::digest([
            'schemaVersion' => 1,
            'operationKind' => 'drop_unactivated',
            'resourceRef' => $request->resourceRef,
            'incarnation' => $request->incarnation,
            'claimKeyHash' => $request->claimKey->storageKey(),
        ]);
        $row = [
            'id' => $opId,
            'key_hash' => $request->keyHash,
            'key_namespace' => $request->claimKey->namespace,
            'operation_key' => $request->claimKey->key,
            'input_digest' => $inputDigest,
            'intent_digest' => CanonicalIntent::digest([
                'inputDigest' => $inputDigest,
                'clusterBinding' => $request->clusterId,
                'database' => $request->databaseName,
                'routeRevision' => DbRow::str($resource, 'route_revision'),
                'recoveryGeneration' => $effectiveGeneration,
            ]),
            'kind' => 'drop_unactivated',
            'purpose_ref' => 'saga:drop_unactivated',
            'resource_ref' => $request->resourceRef,
            'incarnation' => $request->incarnation,
            'cluster_id' => $request->clusterId,
            'database_name' => $request->databaseName,
            'route_revision' => DbRow::str($resource, 'route_revision'),
            'recovery_generation' => $effectiveGeneration,
            'status' => OperationStatus::Running->value,
            'attempt_generation' => 1,
            'receipt_version' => 1,
            'observed_effect' => ObservedEffect::None->value,
            'cancel_requested' => false,
            'export_id' => null,
            'export_ref' => null,
            'destination_ref' => null,
            'retention_ref' => null,
            'manifest' => null,
            'backend_pid' => null,
            'backend_start' => null,
            'database_oid' => $request->expectedOid,
        ];

        if ($this->operations->hasAnchor()) {
            $this->operations->recoveryAnchor()->remember($row['key_hash'], [
                'operationId' => $row['id'],
                'intentDigest' => $row['intent_digest'],
                'resourceRef' => $row['resource_ref'],
                'incarnation' => $row['incarnation'],
                'generation' => $effectiveGeneration,
            ]);
        }

        $this->operations->table()->insert($row);

        return $opId;
    }

    /**
     * Re-validates the claimed resource, reserves the submission against cancellation, sends DROP DATABASE
     * and publishes the receipt. Any failure after the claim leaves the operation `unknown` for a retry.
     *
     * @param  Closure(): void  $assertBothFences
     */
    private function submit(DropRequest $request, Connection $target, string $opId, string $claimedGeneration, ?string $liveOid, Closure $assertBothFences): OperationReceipt
    {
        $opRow = $this->operations->find($opId);

        try {
            $this->operations->checkpoint('before-drop-unactivated', $opRow);
            $assertBothFences();
            if ($this->operations->hasAnchor()) {
                $this->operations->history();
            }

            $currentResource = $this->connection->table('tenant_pg_resources')
                ->where('resource_ref', $request->resourceRef)
                ->first();
            if ($currentResource === null
                || DbRow::raw($currentResource, 'deleted_at') !== null
                || DbRow::str($currentResource, 'incarnation') !== $request->incarnation
                || DbRow::str($currentResource, 'status') !== ResourceStatus::Deleting->value) {
                throw new ResourceQuarantined('Unactivated target state changed before DROP.');
            }

            $activatedCheck = $this->connection->table('tenant_pg_operations')
                ->where('resource_id', DbRow::str($currentResource, 'id'))
                ->orWhere(static function (Builder $query) use ($request): void {
                    $query->where('resource_ref', $request->resourceRef)->where('incarnation', $request->incarnation);
                })
                ->exists();
            if ($activatedCheck) {
                throw new ResourceQuarantined('Activated claim operation exists; cannot drop unactivated.');
            }

            if ($liveOid !== null) {
                if (DbRow::bool($this->operations->find($opId), 'cancel_requested')) {
                    return $this->publish($opId, $request->resourceRef, $request->incarnation, $request->claimKey, dropped: false);
                }

                $originalOid = $request->expectedOid ?? throw new ClaimUnavailable('Original database OID is required for DROP.');
                $this->assertStillDroppable($target, $request->databaseName, $originalOid, $request->resourceRef, $request->incarnation);
                $this->targets->verifyMarker($request->clusterId, $request->databaseName, $request->resourceRef, $request->incarnation, $claimedGeneration);

                $backend = $target->selectOne('SELECT pid, backend_start::text AS started FROM pg_stat_activity WHERE pid = pg_backend_pid()');
                if (! is_object($backend)) {
                    throw new ClaimUnavailable('Backend identity unavailable.');
                }
                $now = $this->targets->databaseOn($target, $request->databaseName);
                $nowOid = $now === null ? null : DbRow::raw($now, 'oid');
                if ($now === null
                    || (! is_int($nowOid) && ! is_string($nowOid))
                    || (string) $nowOid !== $originalOid) {
                    throw new ClaimUnavailable('Original database changed before DROP.');
                }

                $targetPdo = $target->getPdo();
                $assertBothFences();
                // Reserve submission against cancelIntent before sending nontransactional DDL.
                $submitted = $this->operations->table()->where('id', $opId)->where('status', OperationStatus::Running->value)->where('cancel_requested', false)->update([
                    'backend_pid' => DbRow::raw($backend, 'pid'),
                    'backend_start' => DbRow::str($backend, 'started'),
                ]);
                if ($submitted !== 1) {
                    if (! DbRow::bool($this->operations->find($opId), 'cancel_requested')) {
                        throw new ClaimUnavailable('Unactivated drop attempt changed before submission.');
                    }

                    return $this->publish($opId, $request->resourceRef, $request->incarnation, $request->claimKey, dropped: false);
                }
                $targetPdo->exec('DROP DATABASE '.PostgresIdentifier::quote($request->databaseName).' WITH (FORCE)');
                $this->operations->checkpoint('after-drop-unactivated', $opRow);
                $assertBothFences();
            }
            if ($this->targets->databaseOn($target, $request->databaseName) !== null) {
                throw new ClaimUnavailable('Database absence has not been observed.');
            }

            return $this->publish($opId, $request->resourceRef, $request->incarnation, $request->claimKey, dropped: true);
        } catch (Throwable $e) {
            try {
                $this->markUnknown($opId);
            } catch (Throwable) {
            }
            throw $e;
        }
    }

    private function publish(string $opId, string $resourceRef, string $incarnation, OperationKey $claimKey, bool $dropped): OperationReceipt
    {
        if ($this->operations->hasAnchor()) {
            $this->operations->history();
        }

        return $this->connection->transaction(function () use ($opId, $resourceRef, $incarnation, $claimKey, $dropped): OperationReceipt {
            $current = $this->operations->table()->where('id', $opId)->lockForUpdate()->first();
            if ($current === null
                || DbRow::str($current, 'kind') !== 'drop_unactivated'
                || ! DbRow::operationStatus($current)->isInFlight()) {
                throw new ClaimUnavailable('Unactivated drop attempt changed before publication.');
            }

            $resource = $this->connection->table('tenant_pg_resources')
                ->where('resource_ref', $resourceRef)
                ->lockForUpdate()
                ->first();
            if ($resource === null
                || DbRow::raw($resource, 'deleted_at') !== null
                || DbRow::str($resource, 'incarnation') !== $incarnation
                || DbRow::str($resource, 'status') !== ResourceStatus::Deleting->value) {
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
            if (in_array(DbRow::str($provision, 'status'), [OperationStatus::Accepted->value, OperationStatus::Running->value, OperationStatus::Unknown->value], true)) {
                $this->closeProvisionAttempt($provision);
            }

            $receiptVersion = DbRow::int($current, 'receipt_version') + 1;
            $effect = $dropped ? ObservedEffect::Dropped->value : ObservedEffect::None->value;
            $this->operations->table()->where('id', $opId)->update([
                'status' => DbRow::bool($current, 'cancel_requested') ? OperationStatus::Cancelled->value : OperationStatus::Succeeded->value,
                'observed_effect' => $effect,
                'receipt_version' => $receiptVersion,
            ]);

            $updated = $this->connection->table('tenant_pg_resources')
                ->where('resource_ref', $resourceRef)
                ->where('incarnation', $incarnation)
                ->where('status', ResourceStatus::Deleting->value)
                ->where('capacity_released', false)
                ->whereNull('deleted_at')
                ->update($dropped ? [
                    'status' => ResourceStatus::Deleted->value,
                    'deleted_at' => new DateTimeImmutable,
                    'capacity_released' => true,
                ] : ['status' => ResourceStatus::Quarantined->value]);
            if ($updated !== 1) {
                throw new ClaimUnavailable('Resource changed before publication.');
            }

            if ($dropped) {
                $this->operations->releaseDatabaseCapacity($resource);
            }

            $this->connection->table('tenant_pg_lifecycle_outbox')->insert([
                'operation_id' => $opId,
                'resource_ref' => $resourceRef,
                'incarnation' => $incarnation,
                'effect' => $effect,
                'receipt_version' => $receiptVersion,
            ]);

            return $this->operations->receipt($this->operations->find($opId));
        });
    }

    private function closeProvisionAttempt(object $provision): void
    {
        $changes = [
            'status' => OperationStatus::Cancelled->value,
            'cancel_requested' => true,
            'observed_effect' => ObservedEffect::Quarantined->value,
            'receipt_version' => DbRow::int($provision, 'receipt_version') + 1,
        ];

        $this->connection->table('tenant_pg_provision_attempts')
            ->where('id', DbRow::str($provision, 'id'))
            ->whereIn('status', [OperationStatus::Accepted->value, OperationStatus::Running->value, OperationStatus::Unknown->value])
            ->update($changes);
    }

    private function markUnknown(string $opId): void
    {
        $this->connection->transaction(function () use ($opId): void {
            $current = $this->operations->table()->where('id', $opId)->lockForUpdate()->first();
            if ($current !== null && DbRow::operationStatus($current)->isInFlight()) {
                $this->operations->table()->where('id', $opId)->update([
                    'status' => OperationStatus::Unknown->value,
                    'observed_effect' => ObservedEffect::Quarantined->value,
                    'receipt_version' => DbRow::int($current, 'receipt_version') + 1,
                ]);
            }
        });
    }

    private function assertStillDroppable(
        Connection $target,
        string $databaseName,
        string $liveOid,
        string $resourceRef,
        string $incarnation,
    ): void {
        $this->targets->assertSafeToDrop($target, $databaseName, $liveOid);

        $resource = $this->connection->table('tenant_pg_resources')->where('resource_ref', $resourceRef)->first();
        if ($resource === null
            || DbRow::raw($resource, 'deleted_at') !== null
            || DbRow::str($resource, 'incarnation') !== $incarnation
            || DbRow::str($resource, 'status') !== ResourceStatus::Deleting->value) {
            throw new ResourceQuarantined('Target resource is no longer eligible for unactivated drop.');
        }
    }
}
