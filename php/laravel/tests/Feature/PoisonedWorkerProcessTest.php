<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

/**
 * Runs a snippet in a real PHP child process, because the fail-stop path ends in exit(70) and cannot be
 * observed in-process. The child prints "survived" if execution continues past the boundary.
 *
 * @return array{exit: int|null, stdout: string, stderr: string}
 */
function runBoundaryChild(string $body): array
{
    $autoload = dirname(__DIR__, 4).'/vendor/autoload.php';
    $preamble = <<<'PHP'
        <?php
        declare(strict_types=1);
        require __AUTOLOAD__;
        use Illuminate\Container\Container;
        use Illuminate\Queue\Jobs\SyncJob;
        use Tenant\Contracts\Context\ContextCodec;
        use Tenant\Contracts\Runtime\TenantRuntime;
        use Tenant\Data\Context\ContextReference;
        use Tenant\Data\Context\ContextState;
        use Tenant\Data\Context\ProfileRef;
        use Tenant\Data\Context\Purpose;
        use Tenant\Data\Context\Selection;
        use Tenant\Data\Runtime\FrameToken;
        use Tenant\Exceptions\Runtime\RuntimePoisoned;
        use Tenant\Laravel\Internal\Boundary\ProcessBoundary;
        use Tenant\Laravel\Internal\Queue\QueueContextBoundary;
        use Tenant\Laravel\Queue\QueueRegistry;

        $poisoned = new class implements TenantRuntime {
            public function current(): ContextState { throw new RuntimePoisoned; }
            public function enter(Selection $selection, Purpose $purpose): FrameToken { throw new RuntimePoisoned; }
            public function run(Selection $selection, Purpose $purpose, Closure $callback): mixed { throw new RuntimePoisoned; }
            public function restore(FrameToken $token): void { throw new RuntimePoisoned; }
        };

        PHP;
    $script = str_replace('__AUTOLOAD__', var_export($autoload, true), $preamble).$body."\necho 'survived';\n";
    $process = new Process([PHP_BINARY, '-d', 'display_errors=0'], input: $script, timeout: 10);
    $process->run();

    return ['exit' => $process->getExitCode(), 'stdout' => $process->getOutput(), 'stderr' => $process->getErrorOutput()];
}

it('exits with status 70 when a poisoned runtime reaches the process boundary', function (): void {
    $result = runBoundaryChild('(new ProcessBoundary($poisoned))->check();');

    expect($result['exit'])->toBe(70)
        ->and($result['stdout'])->not->toContain('survived')
        ->and($result['stderr'])->toContain('tenant boundary stopped');
});

it('lets a worker continue when the runtime is not poisoned', function (): void {
    $healthy = <<<'PHP'
        $ok = new class implements TenantRuntime {
            public function current(): ContextState { return ContextState::missing(); }
            public function enter(Selection $selection, Purpose $purpose): FrameToken { throw new LogicException; }
            public function run(Selection $selection, Purpose $purpose, Closure $callback): mixed { throw new LogicException; }
            public function restore(FrameToken $token): void { throw new LogicException; }
        };
        (new ProcessBoundary($ok))->check();
        PHP;

    expect(runBoundaryChild($healthy))->toMatchArray(['exit' => 0, 'stdout' => 'survived']);
});

it('acknowledges a registered job only after a healthy restore', function (bool $poison): void {
    $queue = <<<'PHP'
        $codec = new class implements ContextCodec {
            public function encode(ContextReference $reference): string { return ''; }
            public function decode(string $json): ContextReference { throw new LogicException; }
        };
        $runtime = new class implements TenantRuntime {
            public bool $poisoned = false;
            public function current(): ContextState { return $this->poisoned ? throw new RuntimePoisoned : ContextState::central(); }
            public function enter(Selection $selection, Purpose $purpose): FrameToken { return new FrameToken; }
            public function run(Selection $selection, Purpose $purpose, Closure $callback): mixed { throw new LogicException; }
            public function restore(FrameToken $token): void { echo 'restored;'; $this->poisoned = __POISON__; }
        };
        $registry = new QueueRegistry([], [], [], [], str_repeat('k', 32), new ProfileRef('central', 1), ['CentralJob@fire']);
        $boundary = new QueueContextBoundary($runtime, $codec, $registry, new ProcessBoundary($runtime));
        $job = new class(new Container, '{"job":"CentralJob@fire"}', 'sync', 'default') extends SyncJob {
            public function delete(): void { echo 'ACKED'; parent::delete(); }
        };
        $boundary->processing($job);
        $boundary->finished($job, true);
        PHP;
    $result = runBoundaryChild(str_replace('__POISON__', $poison ? 'true' : 'false', $queue));

    expect($result['exit'])->toBe($poison ? 70 : 0)
        ->and($result['stdout'])->toBe($poison ? 'restored;' : 'restored;ACKEDsurvived');
})->with([true, false]);
