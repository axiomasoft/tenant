<?php

declare(strict_types=1);

use Tenant\Composition\CompositionBuilder;
use Tenant\Contracts\Runtime\Facility;
use Tenant\Contracts\Runtime\FrameState;
use Tenant\Contracts\Runtime\ParticipantFactory;
use Tenant\Contracts\Runtime\PhaseContext;
use Tenant\Contracts\Runtime\RestoreContext;
use Tenant\Data\Composition\ParticipantDeclaration;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Runtime\FrameToken;
use Tenant\Data\Runtime\RuntimeObservation;
use Tenant\Enums\ContextKind;
use Tenant\Enums\ObservationKind;
use Tenant\Enums\ParticipantStage;
use Tenant\Exceptions\Runtime\ConcurrentEntry;
use Tenant\Exceptions\Runtime\StaleHandle;
use Tenant\Runtime\SafeTenantRuntime;
use TenantTests\Check;
use TenantTests\RuntimeRig;

require_once __DIR__.'/../Support/RuntimeRig.php';

it('closes activation capabilities before notifying observers', function (bool $decorated): void {
    $rig = new RuntimeRig($decorated);
    $observed = [];
    $rig->onObserve = function (RuntimeObservation $observation) use ($rig, &$observed): void {
        if (in_array($observation->kind, [ObservationKind::Entered, ObservationKind::ActivationFailed], true)) {
            expect(fn (): ContextState => $rig->retainedPhase->candidate())->toThrow(StaleHandle::class);
            $observed[] = $observation->kind->value;
        }
    };
    $a = $rig->enter('A');
    $failure = new RuntimeException('activation failed');
    $rig->failures['activate:db:B'] = $failure;
    Check::switchFailure(fn (): FrameToken => $rig->enter('B'), $failure);
    $rig->tenant->restore($a);

    expect($rig->observerFailures)->toBe([])
        ->and($observed)->toBe(['entered', 'activation_failed']);
})->with([false, true]);

it('revokes the failed candidate before compensating participants', function (bool $decorated): void {
    $rig = new RuntimeRig($decorated);
    $a = $rig->enter('A');
    $checked = 0;
    $rig->hook = function (string $phase) use ($rig, &$checked): void {
        if ($phase === 'restore') {
            expect(fn (): ContextState => $rig->retainedPhase->candidate())->toThrow(StaleHandle::class);
            $checked++;
        }
    };
    $failure = new RuntimeException('activation failed');
    $rig->failures['activate:db:B'] = $failure;
    Check::switchFailure(fn (): FrameToken => $rig->enter('B'), $failure);

    expect($checked)->toBe(2)
        ->and($rig->tenant->current()->context->identity->id)->toBe('A');
    $rig->tenant->restore($a);
})->with([false, true]);

it('refuses phase capabilities from another fiber during activation', function (bool $decorated): void {
    $rig = new RuntimeRig($decorated);
    $checked = 0;
    $rig->hook = function (string $phase) use ($rig, &$checked): void {
        if ($phase === 'prepare') {
            $fiber = new Fiber(fn (): ContextState => $rig->retainedPhase->candidate());
            expect($fiber->start(...))->toThrow(ConcurrentEntry::class);
            $checked++;
        }
    };
    $a = $rig->enter('A');
    $rig->tenant->restore($a);

    expect($checked)->toBe(4)
        ->and($rig->tenant->current()->kind)->toBe(ContextKind::Missing);
})->with([false, true]);

it('refuses cloning an open phase capability to extend its lifetime', function (bool $decorated): void {
    $rig = new RuntimeRig($decorated);
    $rig->hook = function (string $phase) use ($rig): void {
        if ($phase === 'prepare') {
            expect(fn (): PhaseContext => clone $rig->retainedPhase)->toThrow(Error::class);
        }
    };
    $a = $rig->enter('A');
    $rig->tenant->restore($a);

    expect($rig->tenant->current()->kind)->toBe(ContextKind::Missing);
})->with([false, true]);

it('separates PhaseContext and RestoreContext interfaces across transition phases', function (): void {
    $rig = new RuntimeRig(false, []);
    $checks = [];
    $retainedRestore = null;

    $factory = new class($checks, $retainedRestore) implements ParticipantFactory
    {
        /**
         * @param  array<string, bool>  $checks
         */
        public function __construct(private array &$checks, private ?RestoreContext &$retainedRestore) {}

        public function create(): Facility
        {
            $checks = &$this->checks;
            $retainedRestore = &$this->retainedRestore;

            return new class($checks, $retainedRestore) implements Facility
            {
                /**
                 * @param  array<string, bool>  $checks
                 */
                public function __construct(private array &$checks, private ?RestoreContext &$retainedRestore) {}

                public function prepare(PhaseContext $context, FrameState $state): void
                {
                    $this->checks['prepare_not_restore'] = ! ($context instanceof RestoreContext);
                }

                public function activate(PhaseContext $context, FrameState $state): void
                {
                    $this->checks['activate_not_restore'] = ! ($context instanceof RestoreContext);
                }

                public function restore(RestoreContext $context, FrameState $state): void
                {
                    $this->checks['restore_not_phase'] = ! ($context instanceof PhaseContext);
                    $this->retainedRestore = $context;
                    expect(fn (): RestoreContext => clone $context)->toThrow(Error::class);
                }

                public function verify(RestoreContext $context, FrameState $state): void
                {
                    $this->checks['verify_not_phase'] = ! ($context instanceof PhaseContext);
                }
            };
        }
    };

    $builder = new CompositionBuilder(RuntimeRig::profiles());
    $builder->register(new ParticipantDeclaration('acme:probe', 1, ParticipantStage::Resource, [], [], [], [], [], null, $factory));
    $runtime = new SafeTenantRuntime($rig->resolver, $builder->compile());

    $token = $runtime->enter(RuntimeRig::selection('A'), RuntimeRig::purpose());
    $runtime->restore($token);

    expect($checks)->toBe([
        'prepare_not_restore' => true,
        'activate_not_restore' => true,
        'restore_not_phase' => true,
        'verify_not_phase' => true,
    ])
        ->and($retainedRestore)->not->toBeNull()
        ->and(fn (): ContextState => $retainedRestore->previous())->toThrow(StaleHandle::class);
});
