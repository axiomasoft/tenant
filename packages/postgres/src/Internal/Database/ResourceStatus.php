<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Database;

use Packman\Attributes\Internal;

/**
 * Technical state of one tenant_pg_resources row. The catalog enforces this list with a CHECK
 * constraint; product, trial or billing states never live here.
 */
#[Internal]
enum ResourceStatus: string
{
    /** Allocated or reserved by a claim; the database may not exist or be verified yet. */
    case Provisioning = 'provisioning';
    /** A verified pooled clone waiting for a claim. */
    case Pending = 'pending';
    /** Claimed and verified; ordinary bindings may open it. */
    case Ready = 'ready';
    /** An export operation owns the resource. */
    case Exporting = 'exporting';
    /** A verified archive exists; the database is still present. */
    case Exported = 'exported';
    /** A delete or compensating drop owns the resource. */
    case Deleting = 'deleting';
    /** The database was dropped; the row is the tombstone. */
    case Deleted = 'deleted';
    /** The state could not be proven; only recovery or reconciliation reopens it. */
    case Quarantined = 'quarantined';
    /** A recovery claimed the resource and is restamping its marker. */
    case Recovering = 'recovering';

    /** Null for a value outside the vocabulary; callers treat it as not admitted (fail closed). */
    public static function ofRow(object $row): ?self
    {
        return self::tryFrom(DbRow::str($row, 'status'));
    }

    /** Only these states may be opened by ordinary (non-maintenance) binding resolution. */
    public function admitsBinding(): bool
    {
        return $this === self::Ready;
    }

    /** States from which an export or delete operation may be registered. */
    public function admitsLifecycle(): bool
    {
        return in_array($this, [self::Ready, self::Exporting, self::Exported], true);
    }
}
