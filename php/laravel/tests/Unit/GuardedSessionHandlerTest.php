<?php

declare(strict_types=1);

use Illuminate\Session\ArraySessionHandler;
use Tenant\Laravel\Internal\Facilities\GuardedSessionHandler;

it('falls back to default-handler semantics for the PHP 9 session methods', function (): void {
    $checks = 0;
    $handler = new GuardedSessionHandler(new ArraySessionHandler(10), function () use (&$checks): void {
        $checks++;
    });

    $id = $handler->create_sid();
    expect($id)->toMatch('/^[0-9a-f]{40}$/')
        ->and($handler->validateId($id))->toBeFalse()
        ->and($handler->write($id, 'payload'))->toBeTrue()
        ->and($handler->validateId($id))->toBeTrue()
        ->and($handler->updateTimestamp($id, 'payload'))->toBeTrue()
        ->and($handler->read($id))->toBe('payload')
        ->and($checks)->toBe(6);
});

it('delegates the PHP 9 session methods when the wrapped handler implements them', function (): void {
    $delegate = new class implements SessionHandlerInterface, SessionIdInterface, SessionUpdateTimestampHandlerInterface
    {
        /** @var list<string> */
        public array $calls = [];

        public function open(string $path, string $name): bool
        {
            return true;
        }

        public function close(): bool
        {
            return true;
        }

        public function read(string $id): string|false
        {
            return '';
        }

        public function write(string $id, string $data): bool
        {
            return true;
        }

        public function destroy(string $id): bool
        {
            return true;
        }

        public function gc(int $max_lifetime): int|false
        {
            return 0;
        }

        public function create_sid(): string
        {
            $this->calls[] = 'create_sid';

            return 'delegate-id';
        }

        public function validateId(string $id): bool
        {
            $this->calls[] = 'validateId';

            return true;
        }

        public function updateTimestamp(string $id, string $data): bool
        {
            $this->calls[] = 'updateTimestamp';

            return true;
        }
    };
    $handler = new GuardedSessionHandler($delegate, static function (): void {});

    expect($handler->create_sid())->toBe('delegate-id')
        ->and($handler->validateId('x'))->toBeTrue()
        ->and($handler->updateTimestamp('x', 'y'))->toBeTrue()
        ->and($delegate->calls)->toBe(['create_sid', 'validateId', 'updateTimestamp']);
});

it('runs the facility guard before every PHP 9 session method', function (): void {
    $handler = new GuardedSessionHandler(new ArraySessionHandler(10), static function (): never {
        throw new RuntimeException('guard refused');
    });

    expect(fn (): string => $handler->create_sid())->toThrow(RuntimeException::class, 'guard refused')
        ->and(fn (): bool => $handler->validateId('x'))->toThrow(RuntimeException::class, 'guard refused')
        ->and(fn (): bool => $handler->updateTimestamp('x', 'y'))->toThrow(RuntimeException::class, 'guard refused');
});
