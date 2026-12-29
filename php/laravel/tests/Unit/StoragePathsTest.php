<?php

declare(strict_types=1);

use Tenant\Laravel\Internal\Storage\StoragePaths;

it('normalizes relative paths and decodes them fully', function (): void {
    expect(StoragePaths::normalize('a/b.txt'))->toBe('a/b.txt')
        ->and(StoragePaths::normalize('a%2520b'))->toBe('a b');
});

it('rejects invalid, absolute and traversing paths, including encoded ones', function (mixed $path): void {
    expect(fn (): string => StoragePaths::normalize($path))->toThrow(RuntimeException::class);
})->with([
    'non-string' => [42],
    'nul' => ["a\0b"],
    'backslash' => ['a\\b'],
    'encoded backslash' => ['a%5Cb'],
    'absolute' => ['/etc/passwd'],
    'drive' => ['C:/x'],
    'traversal' => ['a/../b'],
    'double-encoded traversal' => ['a/%252E%252E/b'],
]);
