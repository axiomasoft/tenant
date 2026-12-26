<?php

declare(strict_types=1);

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Database\Schema\SQLiteBuilder;
use Illuminate\Database\SQLiteConnection;
use Tenant\Postgres\Contracts\Lifecycle\SnapshotRecoveryAnchor;
use Tenant\Postgres\Exceptions\Claim\ClaimConflict;
use Tenant\Postgres\Exceptions\ResourceQuarantined;
use Tenant\Postgres\Exceptions\RetentionHistoryMissing;
use Tenant\Postgres\FileRecoveryAnchor;
use Tenant\Postgres\Internal\Claim\OperationKeys;
use Tenant\Postgres\Internal\Database\DbRow;
use Tenant\Postgres\Internal\Lifecycle\ClusterTargets;
use Tenant\Postgres\Internal\Recovery\AnchorHistory;
use Tenant\Postgres\Internal\Recovery\PhysicalFence;
use Tenant\Postgres\OperationKey;

it('batches AnchorHistory::assertComplete() into one query per table instead of N sequential queries', function (): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $selectQueries = 0;

    $conn = new class($pdo, $selectQueries) extends SQLiteConnection
    {
        public function __construct(PDO $pdo, private int &$selectQueries)
        {
            parent::__construct($pdo, ':memory:');
        }

        public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
        {
            $this->selectQueries++;

            return parent::select($query, $bindings, $useReadPdo, $fetchUsing);
        }
    };

    $schema = $conn->getSchemaBuilder();
    foreach (['tenant_pg_lifecycle_operations', 'tenant_pg_operations'] as $table) {
        $schema->create($table, static function (Blueprint $t): void {
            $t->string('key_hash', 64)->primary();
            $t->string('id');
            $t->string('intent_digest');
            $t->string('resource_ref');
            $t->string('incarnation');
        });
    }

    $entries = [];
    for ($i = 0; $i < 20; $i++) {
        $table = $i < 12 ? 'tenant_pg_lifecycle_operations' : 'tenant_pg_operations';
        $keyHash = hash('sha256', 'op-'.$i);
        $conn->table($table)->insert([
            'key_hash' => $keyHash,
            'id' => 'op-id-'.$i,
            'intent_digest' => 'digest-'.$i,
            'resource_ref' => 'pg:res-'.$i,
            'incarnation' => 'inc-'.$i,
        ]);
        $entries[$keyHash] = [
            'operationId' => 'op-id-'.$i,
            'intentDigest' => 'digest-'.$i,
            'resourceRef' => 'pg:res-'.$i,
            'incarnation' => 'inc-'.$i,
            'generation' => str_repeat('a', 32),
            'table' => $table,
        ];
    }

    $anchor = new class($entries) implements SnapshotRecoveryAnchor
    {
        /** @param array<string, array<string, mixed>> $entries */
        public function __construct(private readonly array $entries) {}

        public function generation(): string
        {
            return str_repeat('a', 32);
        }

        public function entries(): array
        {
            return $this->entries;
        }

        public function snapshot(): array
        {
            return ['generation' => str_repeat('a', 32), 'entries' => $this->entries];
        }

        public function remember(string $keyHash, array $original): void {}

        public function advance(string $expectedGeneration): string
        {
            return str_repeat('b', 32);
        }
    };

    $selectQueries = 0;
    AnchorHistory::assertComplete($conn, $anchor);
    // 20 entries across 2 tables must execute exactly 2 batched queries, not 20.
    expect($selectQueries)->toBe(2);

    // Deleting 1 row must still fail closed with RetentionHistoryMissing.
    $conn->table('tenant_pg_operations')->where('id', 'op-id-15')->delete();
    expect(static fn () => AnchorHistory::assertComplete($conn, $anchor))
        ->toThrow(RetentionHistoryMissing::class);
});

it('caches positive table existence per connection in OperationKeys::lock() while detecting newly migrated tables', function (): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $hasTableCalls = 0;

    $conn = new class($pdo, $hasTableCalls) extends SQLiteConnection
    {
        public function __construct(PDO $pdo, private int &$hasTableCalls)
        {
            parent::__construct($pdo, ':memory:');
        }

        public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
        {
            if (str_contains($query, 'pg_advisory_xact_lock')) {
                return [(object) ['pg_advisory_xact_lock' => '']];
            }

            return parent::select($query, $bindings, $useReadPdo, $fetchUsing);
        }

        public function getSchemaBuilder(): SQLiteBuilder
        {
            if ($this->schemaGrammar === null) {
                $this->useDefaultSchemaGrammar();
            }

            $calls = &$this->hasTableCalls;

            return new class($this, $calls) extends SQLiteBuilder
            {
                public function __construct(SQLiteConnection $connection, private int &$calls)
                {
                    parent::__construct($connection);
                }

                public function hasTable($table): bool
                {
                    $this->calls++;

                    return parent::hasTable($table);
                }
            };
        }
    };

    $key = new OperationKey('ns', 'op-1');
    // Before table exists, false is NOT cached.
    OperationKeys::lock($conn, $key, lifecycle: false);
    OperationKeys::lock($conn, $key, lifecycle: false);
    expect($hasTableCalls)->toBe(2);

    // Once migrated, table is detected immediately and cached for subsequent locks.
    $conn->getSchemaBuilder()->create('tenant_pg_lifecycle_operations', static function (Blueprint $table): void {
        $table->string('key_hash', 64)->primary();
    });
    $conn->table('tenant_pg_lifecycle_operations')->insert(['key_hash' => $key->storageKey()]);

    $hasTableCalls = 0;
    expect(static fn () => OperationKeys::lock($conn, $key, lifecycle: false))
        ->toThrow(ClaimConflict::class);
    expect($hasTableCalls)->toBe(1);

    // Subsequent lock on another key hits the positive cache with 0 hasTable() calls.
    $hasTableCalls = 0;
    OperationKeys::lock($conn, new OperationKey('ns', 'op-2'), lifecycle: false);
    expect($hasTableCalls)->toBe(0);
});

it('executes 1 query in ClusterTargets::assertSafeToDrop() and 1 query each for PhysicalFence acquire/check and iterative runKeys()', function (): void {
    $pdo = new PDO('sqlite::memory:');
    $selectOneCalls = 0;
    $unlocks = [];

    $conn = new class($pdo, $selectOneCalls, $unlocks) extends SQLiteConnection
    {
        public bool $hasSubscriptions = false;

        /** @param list<string> $unlocks */
        public function __construct(PDO $pdo, private int &$selectOneCalls, private array &$unlocks)
        {
            parent::__construct($pdo, ':memory:', '', ['driver' => 'pgsql', 'host' => '127.0.0.1', 'database' => 'central_db']);
        }

        public function selectOne($query, $bindings = [], $useReadPdo = true)
        {
            $this->selectOneCalls++;
            if (str_contains($query, 'pg_try_advisory_lock')) {
                return (object) ['pid' => 9001, 'locked' => true];
            }
            if (str_contains($query, 'FROM pg_locks')) {
                return (object) ['pid' => 9001, 'held' => true];
            }
            if (str_contains($query, 'FROM pg_catalog.pg_database')) {
                return (object) [
                    'oid' => '16401',
                    'datistemplate' => false,
                    'current_db' => 'central_db',
                    'has_prepared_xacts' => false,
                    'has_replication_slots' => false,
                    'has_subscriptions' => $this->hasSubscriptions,
                ];
            }

            return parent::selectOne($query, $bindings, $useReadPdo);
        }

        public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
        {
            if (str_contains($query, 'pg_advisory_unlock')) {
                $this->unlocks[] = (string) ($bindings[0] ?? '');

                return [(object) ['pg_advisory_unlock' => true]];
            }

            return parent::select($query, $bindings, $useReadPdo, $fetchUsing);
        }
    };

    $targets = new ClusterTargets($conn);
    $selectOneCalls = 0;
    $targets->assertSafeToDrop($conn, 'acc_target', '16401');
    expect($selectOneCalls)->toBe(1);

    $conn->hasSubscriptions = true;
    $selectOneCalls = 0;
    expect(static fn () => $targets->assertSafeToDrop($conn, 'acc_target', '16401'))
        ->toThrow(ResourceQuarantined::class)
        ->and($selectOneCalls)->toBe(1);

    // PhysicalFence::runKey() uses 1 query to acquire + 1 query for initial fence check.
    $selectOneCalls = 0;
    new PhysicalFence($conn)->runKey('k1', static function (Closure $fence) use (&$selectOneCalls): void {
        expect($selectOneCalls)->toBe(2);
        $fence();
        expect($selectOneCalls)->toBe(3);
    });

    // Iterative runKeys() acquires multiple keys and unlocks in reverse order.
    $unlocks = [];
    $result = new PhysicalFence($conn)->runKeys(['k-a', 'k-b', 'k-c'], static fn (): string => 'ok');
    expect($result)->toBe('ok')
        ->and($unlocks)->toBe(['k-c', 'k-b', 'k-a']);
});

it('uses LOCK_SH for read-only FileRecoveryAnchor calls and preserves zero-copy DbRow semantics', function (): void {
    $dir = sys_get_temp_dir().'/tenant-perf-anchor-'.bin2hex(random_bytes(6));
    mkdir($dir, 0700, true);
    $path = $dir.'/anchor.json';

    try {
        $anchor = FileRecoveryAnchor::create($path);
        $gen = $anchor->generation();
        expect($anchor->entries())->toBe([])
            ->and($anchor->snapshot()['generation'])->toBe($gen);

        // Hold an external LOCK_SH on the lock file; read-only calls must succeed without blocking.
        $lockHandle = fopen($path.'.lock', 'r');
        expect($lockHandle)->not->toBeFalse();
        try {
            expect(flock($lockHandle, LOCK_SH | LOCK_NB))->toBeTrue();
            expect($anchor->generation())->toBe($gen)
                ->and($anchor->snapshot()['generation'])->toBe($gen);
        } finally {
            flock($lockHandle, LOCK_UN);
            fclose($lockHandle);
        }
    } finally {
        @unlink($path);
        @unlink($path.'.lock');
        @rmdir($dir);
    }

    // DbRow reads stdClass properties directly and respects visibility on non-stdClass objects.
    $std = (object) ['name' => 'acme', 'count' => '42', 'flag' => 't', 'nullable' => null];
    expect(DbRow::str($std, 'name'))->toBe('acme')
        ->and(DbRow::int($std, 'count'))->toBe(42)
        ->and(DbRow::bool($std, 'flag'))->toBeTrue()
        ->and(DbRow::optStr($std, 'nullable'))->toBeNull()
        ->and(DbRow::raw($std, 'missing'))->toBeNull();

    $custom = new class
    {
        public string $visible = 'yes';

        private string $secret = 'no';

        public function secret(): string
        {
            return $this->secret;
        }
    };
    expect($custom->secret())->toBe('no')
        ->and(DbRow::str($custom, 'visible'))->toBe('yes')
        ->and(DbRow::raw($custom, 'secret'))->toBeNull();
});
