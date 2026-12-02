<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Storage;

use Packman\Attributes\Internal;
use RuntimeException as StorageOperationFailed;

/**
 * @internal Path policy for scoped local storage: relative paths only, fully URL-decoded, no NUL,
 * backslash or `..` segment, and no symbolic link in the root, its ancestors or the path below it.
 */
#[Internal]
final class StoragePaths
{
    public static function normalize(mixed $path): string
    {
        if (! is_string($path) || str_contains($path, "\0") || str_contains($path, '\\')) {
            throw new StorageOperationFailed('Storage path is invalid.');
        }

        $decoded = $path;
        do {
            $previous = $decoded;
            $decoded = rawurldecode($decoded);
        } while ($decoded !== $previous);

        if (str_contains($decoded, "\0") || str_contains($decoded, '\\')) {
            throw new StorageOperationFailed('Storage path is invalid.');
        }

        if (str_starts_with($decoded, '/') || preg_match('/^[A-Za-z]:/', $decoded) === 1) {
            throw new StorageOperationFailed('Storage path must be relative.');
        }

        foreach (explode('/', $decoded) as $segment) {
            if ($segment === '..') {
                throw new StorageOperationFailed('Storage path traversal is forbidden.');
            }
        }

        return $decoded;
    }

    /** Walks the root's ancestors (unless the caller already did) and every segment of $path below it. */
    public static function assertNoSymlinks(string $root, string $path, bool $rootWalked = false): void
    {
        $candidate = rtrim($root, DIRECTORY_SEPARATOR);
        if (! $rootWalked) {
            self::assertRoot($candidate);
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '') {
                continue;
            }

            $candidate .= DIRECTORY_SEPARATOR.$segment;

            if (is_link($candidate)) {
                throw new StorageOperationFailed('Storage paths must not contain symbolic links.');
            }
        }
    }

    public static function assertRoot(string $root): void
    {
        for ($path = rtrim($root, DIRECTORY_SEPARATOR); $path !== '' && $path !== dirname($path); $path = dirname($path)) {
            if (is_link($path)) {
                throw new StorageOperationFailed('Storage roots must not contain symbolic links.');
            }
        }
    }
}
