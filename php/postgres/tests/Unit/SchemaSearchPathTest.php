<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Tenant\Postgres\SchemaSearchPath;

it('builds validated multi-schema search_path with pg_temp strictly last', function (): void {
    $default = SchemaSearchPath::default();
    expect($default->schemas())->toBe(['public', 'pg_temp'])
        ->and($default->toString())->toBe('public, pg_temp')
        ->and($default->toSqlIdentifiers())->toBe('"public", "pg_temp"')
        ->and($default->toSetSql())->toBe('SET search_path TO "public", "pg_temp"')
        ->and((string) $default)->toBe('public, pg_temp');

    $fromNull = SchemaSearchPath::from(null);
    expect($fromNull->schemas())->toBe(['public', 'pg_temp']);

    $fromArray = SchemaSearchPath::from(['org', 'crm', 'ext']);
    expect($fromArray->schemas())->toBe(['org', 'crm', 'ext', 'pg_temp'])
        ->and($fromArray->toString())->toBe('org, crm, ext, pg_temp')
        ->and($fromArray->toSetSql())->toBe('SET search_path TO "org", "crm", "ext", "pg_temp"');

    $fromString = SchemaSearchPath::from('org, crm, ext');
    expect($fromString->schemas())->toBe(['org', 'crm', 'ext', 'pg_temp']);

    $alreadyTail = SchemaSearchPath::from(['org', 'crm', 'ext', 'pg_temp']);
    expect($alreadyTail->schemas())->toBe(['org', 'crm', 'ext', 'pg_temp']);

    expect(SchemaSearchPath::from($alreadyTail))->toBe($alreadyTail);
});

it('rejects pg_temp first, control characters, SQL metacharacters, duplicates, and system schemas fail-closed', function (string|array $invalid): void {
    expect(static fn (): SchemaSearchPath => SchemaSearchPath::from($invalid))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'pg_temp first array' => [['pg_temp', 'org']],
    'pg_temp first string' => ['pg_temp, org'],
    'pg_temp middle' => [['org', 'pg_temp', 'crm']],
    'pg_temp alone array' => [['pg_temp']],
    'pg_temp alone string' => ['pg_temp'],
    'crlf array' => [["crm\r\n"]],
    'crlf string' => ["crm\r\n"],
    'lf string' => ["crm\npublic"],
    'cr string' => ["crm\rpublic"],
    'tab string' => ["crm\tpublic"],
    'nul byte' => ["crm\0public"],
    'sql injection semicolon' => ['crm; DROP TABLE'],
    'sql injection array' => [['crm; DROP TABLE']],
    'quoted identifier' => [['"org"']],
    'duplicate array' => [['org', 'crm', 'org']],
    'duplicate string' => ['org, crm, org'],
    'pg_catalog' => [['pg_catalog', 'org']],
    'pg_toast' => [['pg_toast', 'org']],
    'information_schema' => [['information_schema']],
    'uppercase' => [['Org']],
    'leading digit' => [['1org']],
    'too long' => [[str_repeat('a', 64)]],
    'empty string' => [''],
    'empty list' => [[]],
    'trailing comma' => ['org, '],
    'associative array' => [['a' => 'org']],
]);

it('emits SET search_path and RESET search_path statements through Connection or PDO', function (): void {
    $statements = [];
    $connection = new class(static fn (): PDO => new PDO('sqlite::memory:'), $statements) extends Connection
    {
        /** @param list<string> $statements */
        public function __construct(mixed $pdo, private array &$statements)
        {
            parent::__construct($pdo);
        }

        /** @param array<mixed> $bindings */
        public function statement($query, $bindings = []): bool
        {
            $this->statements[] = $query;

            return true;
        }
    };

    $searchPath = SchemaSearchPath::from(['org', 'crm', 'ext']);
    $searchPath->apply($connection);
    SchemaSearchPath::reset($connection);

    expect($statements)->toBe([
        'SET search_path TO "org", "crm", "ext", "pg_temp"',
        'RESET search_path',
    ]);
});
