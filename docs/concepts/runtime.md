# Runtime and frames

`Tenant\Runtime\SafeTenantRuntime` is the one implementation of
`Tenant\Contracts\Runtime\TenantRuntime`. `Tenant\Tenant` is a small facade over the same contract.

```php
interface TenantRuntime
{
    public function current(): ContextState;
    public function enter(Selection $selection, Purpose $purpose): FrameToken;
    public function run(Selection $selection, Purpose $purpose, Closure $callback): mixed;
    public function restore(FrameToken $token): void;
}
```

Prefer `run()`. It enters, calls `$callback($state)`, and restores in a `finally` block. Use
`enter()`/`restore()` only when the frame must span code you do not control; restore with the exact token
you received, in LIFO order.

## Entering a frame

1. The runtime refuses to start if it is poisoned, already in a transition, called from another fiber
   than the one that created it, or a guarded resource lease is still open.
2. The profile must exist in the composition with the requested version and accept the selection's mode.
3. Required extensions must have a decoder (`tenant.unsupported_extension`), then the resolver resolves
   the selection. The result must match it: a different mode or identity is `tenant.binding_mismatch`,
   a different profile `tenant.unsupported_profile`, different extensions `tenant.selection_lost`. When
   the selection carries a binding expectation, another resource or incarnation is
   `tenant.stale_incarnation` and another route revision `tenant.stale_route`.
4. Participants are created and run `prepare()` then `activate()`, in compiled order.
5. Before the first `product`-stage participant (or after all participants when there is none) the
   binding is verified if the profile requires it.
6. Extension decoders validate the selection's extensions.
7. The context is published, the generation counter advances, and observers receive `entered`.

If any step throws, every participant that started is restored in reverse order, observers receive
`activation_failed`, and the failure is rethrown as a `TenantFailure` (foreign exceptions are wrapped in
`ContextSwitchFailed`). Nothing is published.

## Restoring a frame

Restoring runs `restore()` and then `verify()` on every started participant in reverse order, then
re-verifies the previous frame's binding and extensions. If all of that succeeds, the previous context is
published and observers receive `restored`.

If anything fails, the runtime collects every failure into `ContextRestoreFailed`, **poisons itself**,
advances the generation and reports `restore_failed` and `poisoned`. From then on every call throws
`RuntimePoisoned`. A poisoned runtime cannot be repaired: the HTTP and queue boundaries stop the worker,
and application code must not catch the error and continue tenant work.

`run()` also poisons the runtime with `FrameLeak` when the callback returns while a nested frame it
entered is still open, or while a guarded lease is held.

## Generation guard

Guarded adapters (database connections, cache stores, file handles, streams) obtain a
`GenerationGuard` from the runtime while a context is active. The guard throws `StaleHandle` once the
published context has changed, and an acquired lease blocks every transition with `OpenResource` until it
is released. This is what stops a connection or cursor opened in one tenant frame from being used in
another.

## Observations and diagnostics

Observers (`ObservationSink`) receive a `RuntimeObservation` whose `kind` is an `ObservationKind`:
`Entered`, `ActivationFailed`, `CallbackFailed`, `Restored`, `RestoreFailed` or `Poisoned`. Its `outcome`
(`ObservationOutcome`: `Success`, `Failure`, `Poisoned`) follows from the kind. Each also carries a frame
correlation ID, the subject context when there is one, and error reasons, never exception messages. An
observer that throws is ignored and reported to the optional `DiagnosticSink` as `observer_failed`;
observers cannot change the outcome of a transition.
