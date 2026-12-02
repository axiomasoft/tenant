<?php

declare(strict_types=1);

namespace Tenant\Internal\Runtime;

use Packman\Attributes\Internal;
use Tenant\Contracts\Runtime\DiagnosticSink;
use Tenant\Contracts\Runtime\ObservationSink;
use Tenant\Data\Context\ContextState;
use Tenant\Data\Runtime\Diagnostic;
use Tenant\Data\Runtime\RuntimeObservation;
use Tenant\Enums\ObservationKind;
use Tenant\Exceptions\TenantFailure;
use Throwable;

/**
 * @internal Delivers runtime observations to every sink. A failing sink never changes the outcome
 * of a transition; it is reported to the optional diagnostic sink instead.
 */
#[Internal]
final readonly class ObservationDispatcher
{
    /** @param list<ObservationSink> $observers */
    public function __construct(private array $observers, private ?DiagnosticSink $diagnostics) {}

    public function emit(ObservationKind $kind, ?Frame $frame, ?ContextState $subject, ?Throwable $failure = null): void
    {
        $reason = $failure instanceof TenantFailure ? $failure->reason() : ($failure === null ? null : 'switch_failed');
        $causes = $failure instanceof TenantFailure ? array_map(static fn (Throwable $e): string => $e instanceof TenantFailure ? $e->reason() : 'switch_failed', $failure->causes()) : [];
        $observation = new RuntimeObservation(1, $kind, $frame->correlation ?? bin2hex(random_bytes(16)), $subject, $reason, $causes);
        foreach ($this->observers as $id => $observer) {
            try {
                $observer->observe($observation);
            } catch (Throwable) {
                try {
                    $this->diagnostics?->report(new Diagnostic('observer_failed', (string) $id, $observation->frameCorrelation));
                } catch (Throwable) { /* Do not recursively diagnose a dead diagnostic transport. */
                }
            }
        }
    }
}
