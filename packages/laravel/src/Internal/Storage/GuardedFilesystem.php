<?php

declare(strict_types=1);

namespace Tenant\Laravel\Internal\Storage;

use Closure;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Http\File;
use Illuminate\Http\UploadedFile;
use Packman\Attributes\Internal;
use Psr\Http\Message\StreamInterface;
use RuntimeException as StorageOperationFailed;
use Tenant\Exceptions\TenantFailure;
use Tenant\Laravel\Contracts\Storage\ResourceFilesystem;
use Tenant\Runtime\GenerationGuard;
use Throwable;

/** @internal Filesystem guard: generation check, StoragePaths policy, private-only visibility and tracked streams. */
#[Internal]
final readonly class GuardedFilesystem implements ResourceFilesystem
{
    public function __construct(
        private Filesystem $filesystem,
        private GenerationGuard $guard,
        private string $root,
        private bool $localPaths = true,
    ) {}

    public function path(string $path): never
    {
        $this->assertCurrentContext();
        throw new TenantFailure('unsupported_capability');
    }

    public function exists(string $path): bool
    {
        $safe = $this->safePath($path);

        return $this->run(fn (): bool => $this->filesystem->exists($safe), rootWalked: true);
    }

    public function get(string $path): ?string
    {
        $safe = $this->safePath($path);

        return $this->run(fn (): ?string => $this->filesystem->get($safe), rootWalked: true);
    }

    public function readStream(string $path): TrackedLocalStream
    {
        $safe = $this->safePath($path);
        $this->assertCurrentContext();
        $release = $this->guard->acquire();
        try {
            try {
                $stream = $this->filesystem->readStream($safe);
            } catch (StorageOperationFailed $exception) {
                throw new StorageOperationFailed('Scoped storage operation failed.', previous: $exception);
            }
            if (! is_resource($stream)) {
                throw new StorageOperationFailed('Cannot open stream');
            }

            return new TrackedLocalStream($stream, $this->guard, $release);
        } catch (Throwable $failure) {
            $release();
            throw $failure;
        }
    }

    /** @param array<mixed>|string $options */
    public function put(string $path, mixed $contents, array|string $options = []): bool
    {
        if ($contents instanceof File || $contents instanceof UploadedFile) {
            return $this->putFile($path, $contents, $options) !== false;
        }
        if (! is_string($contents) && ! is_resource($contents) && ! $contents instanceof StreamInterface) {
            throw new StorageOperationFailed('Invalid contents');
        }
        $safe = $this->safePath($path);
        $this->assertPrivateOptions($options);

        return $this->run(fn (): bool => $this->filesystem->put($safe, $contents, $options), rootWalked: true);
    }

    /** @param array<mixed>|string $options */
    public function putFile(mixed $path, mixed $file = null, array|string $options = []): string|false
    {
        if ($file === null || is_array($file)) {
            [$path, $file, $options] = ['', $path, $file ?? []];
        }

        $this->assertCurrentContext();
        $file = is_string($file) ? new File($file) : $file;
        if (! $file instanceof File && ! $file instanceof UploadedFile) {
            throw new StorageOperationFailed('Invalid upload');
        }

        return $this->putFileAs($path, $file, $file->hashName(), $options);
    }

    /** @param array<mixed>|string $options */
    public function putFileAs(mixed $path, mixed $file, mixed $name = null, array|string $options = []): string|false
    {
        if ($name === null || is_array($name)) {
            [$path, $file, $name, $options] = ['', $path, $file, $name ?? []];
        }

        if (! is_string($file) && ! $file instanceof File && ! $file instanceof UploadedFile) {
            throw new StorageOperationFailed('Invalid upload');
        }
        $directory = $this->safePath($path);
        $safeName = $this->safePath($name, rootWalked: true, directory: $directory);
        $this->assertPrivateOptions($options);

        return $this->run(fn (): string|false => $this->filesystem->putFileAs($directory, $file, $safeName, $options), rootWalked: true);
    }

    /** @param array<mixed> $options */
    public function writeStream(string $path, mixed $resource, array $options = []): bool
    {
        if (! is_resource($resource)) {
            throw new StorageOperationFailed('Invalid borrowed resource');
        }
        $safe = $this->safePath($path);
        $this->assertPrivateOptions($options);

        return $this->run(fn (): bool => $this->filesystem->writeStream($safe, $resource, $options), rootWalked: true);
    }

    public function getVisibility(string $path): string
    {
        $safe = $this->safePath($path);

        return $this->run(fn (): string => $this->filesystem->getVisibility($safe), rootWalked: true);
    }

    public function setVisibility(string $path, string $visibility): bool
    {
        $safe = $this->safePath($path);
        $this->assertPrivateVisibility($visibility);

        return $this->run(fn (): bool => $this->filesystem->setVisibility($safe, $visibility), rootWalked: true);
    }

    public function prepend(string $path, string $data): bool
    {
        $safe = $this->safePath($path);

        return $this->run(fn (): bool => $this->filesystem->prepend($safe, $data), rootWalked: true);
    }

    public function append(string $path, string $data): bool
    {
        $safe = $this->safePath($path);

        return $this->run(fn (): bool => $this->filesystem->append($safe, $data), rootWalked: true);
    }

    /** @param string|array<mixed> $paths */
    public function delete(string|array $paths): bool
    {
        if (is_array($paths)) {
            $safe = [];
            foreach ($paths as $path) {
                $safe[] = $this->safePath($path, rootWalked: $safe !== []);
            }

            return $this->run(fn (): bool => $this->filesystem->delete($safe), rootWalked: $safe !== []);
        }

        $safe = $this->safePath($paths);

        return $this->run(fn (): bool => $this->filesystem->delete($safe), rootWalked: true);
    }

    public function copy(string $from, string $to): bool
    {
        $safeFrom = $this->safePath($from);
        $safeTo = $this->safePath($to, rootWalked: true);

        return $this->run(fn (): bool => $this->filesystem->copy($safeFrom, $safeTo), rootWalked: true);
    }

    public function move(string $from, string $to): bool
    {
        $safeFrom = $this->safePath($from);
        $safeTo = $this->safePath($to, rootWalked: true);

        return $this->run(fn (): bool => $this->filesystem->move($safeFrom, $safeTo), rootWalked: true);
    }

    public function size(string $path): int
    {
        $safe = $this->safePath($path);

        return $this->run(fn (): int => $this->filesystem->size($safe), rootWalked: true);
    }

    public function lastModified(string $path): int
    {
        $safe = $this->safePath($path);

        return $this->run(fn (): int => $this->filesystem->lastModified($safe), rootWalked: true);
    }

    /** @return array<string> */
    public function files(?string $directory = null, bool $recursive = false): array
    {
        $safe = $directory === null ? null : $this->safePath($directory);

        return $this->run(fn (): array => $this->filesystem->files($safe, $recursive), rootWalked: $directory !== null);
    }

    /** @return array<string> */
    public function allFiles(?string $directory = null): array
    {
        $safe = $directory === null ? null : $this->safePath($directory);

        return $this->run(fn (): array => $this->filesystem->allFiles($safe), rootWalked: $directory !== null);
    }

    /** @return array<string> */
    public function directories(?string $directory = null, bool $recursive = false): array
    {
        $safe = $directory === null ? null : $this->safePath($directory);

        return $this->run(fn (): array => $this->filesystem->directories($safe, $recursive), rootWalked: $directory !== null);
    }

    /** @return array<string> */
    public function allDirectories(?string $directory = null): array
    {
        $safe = $directory === null ? null : $this->safePath($directory);

        return $this->run(fn (): array => $this->filesystem->allDirectories($safe), rootWalked: $directory !== null);
    }

    public function makeDirectory(string $path): bool
    {
        $safe = $this->safePath($path);

        return $this->run(fn (): bool => $this->filesystem->makeDirectory($safe), rootWalked: true);
    }

    public function deleteDirectory(string $directory): bool
    {
        $safe = $this->safePath($directory);

        return $this->run(fn (): bool => $this->filesystem->deleteDirectory($safe), rootWalked: true);
    }

    public function url(string $path): string
    {
        $this->safePath($path);
        $this->assertCurrentContext();

        throw new StorageOperationFailed('The scoped storage driver does not expose file URLs.');
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $operation
     * @return T
     */
    private function run(Closure $operation, bool $rootWalked = false): mixed
    {
        $this->assertCurrentContext();
        // safePath() already walked this root when $rootWalked is true. Calls with no path still walk here.
        $this->assertNoSymlink(path: '', rootWalked: $rootWalked);

        try {
            return $operation();
        } catch (StorageOperationFailed $exception) {
            throw new StorageOperationFailed('Scoped storage operation failed.', previous: $exception);
        }
    }

    /** @param array<mixed>|string $options */
    private function assertPrivateOptions(array|string $options): void
    {
        if ($this->localPaths) {
            return;
        }
        $visibility = is_array($options) ? ($options['visibility'] ?? 'private') : $options;
        if ($visibility !== 'private' || (is_array($options) && ($options['ACL'] ?? 'private') !== 'private')) {
            throw new StorageOperationFailed('Scoped object storage supports private visibility only.');
        }
    }

    private function assertPrivateVisibility(string $visibility): void
    {
        if (! $this->localPaths && $visibility !== 'private') {
            throw new StorageOperationFailed('Scoped object storage supports private visibility only.');
        }
    }

    private function assertCurrentContext(): void
    {
        $this->guard->check();
    }

    private function safePath(mixed $path, bool $rootWalked = false, string $directory = ''): string
    {
        $this->assertCurrentContext();
        $decoded = StoragePaths::normalize($path);
        $this->assertNoSymlink(path: $directory.'/'.$decoded, rootWalked: $rootWalked);

        return $decoded;
    }

    private function assertNoSymlink(string $path, bool $rootWalked = false): void
    {
        if ($this->localPaths) {
            StoragePaths::assertNoSymlinks($this->root, $path, $rootWalked);
        }
    }
}
