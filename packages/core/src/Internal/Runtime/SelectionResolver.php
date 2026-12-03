<?php

declare(strict_types=1);

namespace Tenant\Internal\Runtime;

use OutOfBoundsException;
use Packman\Attributes\Internal;
use Tenant\Composition\CompiledComposition;
use Tenant\Contracts\Context\ContextResolver;
use Tenant\Contracts\Context\ExtensionDecoder;
use Tenant\Contracts\Verification\BindingVerifier;
use Tenant\Data\Composition\CapabilityId;
use Tenant\Data\Context\ExtensionRef;
use Tenant\Data\Context\Purpose;
use Tenant\Data\Context\ResolvedIsolation;
use Tenant\Data\Context\Selection;
use Tenant\Data\Verification\BindingVerificationInput;
use Tenant\Enums\ContextKind;
use Tenant\Enums\IsolationMode;
use Tenant\Exceptions\Context\SelectionLost;
use Tenant\Exceptions\Context\UnsupportedExtension;
use Tenant\Exceptions\Context\UnsupportedProfile;
use Tenant\Exceptions\TenantFailure;
use Tenant\Exceptions\Verification\BindingMismatch;
use Tenant\Exceptions\Verification\StaleIncarnation;
use Tenant\Exceptions\Verification\StaleRoute;

/**
 * @internal Resolves a selection through the host resolver and proves the result matches it:
 * profile, mode, identity, extensions and the expected binding. Also runs the profile's binding
 * verifier. Holds no state, so a failure here never leaves the runtime half-published.
 */
#[Internal]
final readonly class SelectionResolver
{
    public function __construct(private ContextResolver $resolver, private CompiledComposition $composition) {}

    public function resolve(Selection $selection, Purpose $purpose): ResolvedIsolation
    {
        $profile = $this->composition->profiles[$selection->expectedProfile->id] ?? null;
        if (! is_array($profile) || ($profile['version'] ?? null) !== $selection->expectedProfile->version || ! is_array($profile['modes'] ?? null) || ! in_array($selection->mode->value, $profile['modes'], true)) {
            throw new UnsupportedProfile;
        }
        if (isset($profile['bindingCapability']) && (! is_string($profile['bindingCapability']) || ! ($this->composition->services['tenant:binding/default'] ?? null) instanceof BindingVerifier)) {
            throw new TenantFailure('unsupported_capability');
        }
        foreach ($selection->extensions as $extension) {
            if ($extension->required && ! ($this->composition->services['tenant:extension/'.$extension->type.'/'.$extension->version] ?? null) instanceof ExtensionDecoder) {
                throw new UnsupportedExtension;
            }
        }
        $resolved = $this->resolver->resolve($selection, $purpose);
        if ($selection->mode !== IsolationMode::Central && is_string($profile['bindingCapability'] ?? null)) {
            try {
                $resolved->facets->require(new CapabilityId($profile['bindingCapability']));
            } catch (OutOfBoundsException $failure) {
                throw new TenantFailure('unsupported_capability', [$failure]);
            }
        }
        $context = $resolved->context->context;
        if ($selection->mode === IsolationMode::Central) {
            if ($resolved->context->kind !== ContextKind::Central) {
                throw new BindingMismatch;
            }

            return $resolved;
        }
        if ($context === null || $context->mode !== $selection->mode || $selection->identity === null || $context->identity->namespace !== $selection->identity->namespace || $context->identity->id !== $selection->identity->id) {
            throw new BindingMismatch;
        }
        if ($context->profile->id !== $selection->expectedProfile->id || $context->profile->version !== $selection->expectedProfile->version) {
            throw new UnsupportedProfile;
        }
        if (! self::sameExtensions($context->extensions, $selection->extensions)) {
            throw new SelectionLost;
        }
        $expected = $selection->expectedBinding;
        if ($expected !== null) {
            if ($expected->resourceRef !== $context->binding->resourceRef || $expected->incarnation !== $context->binding->incarnation) {
                throw new StaleIncarnation;
            }
            if ($expected->routeRevision !== $context->binding->routeRevision) {
                throw new StaleRoute;
            }
        }

        return $resolved;
    }

    /**
     * @param  list<ExtensionRef>  $actual
     * @param  list<ExtensionRef>  $expected
     */
    private static function sameExtensions(array $actual, array $expected): bool
    {
        if (count($actual) !== count($expected)) {
            return false;
        }
        foreach ($expected as $index => $reference) {
            $other = $actual[$index];
            if ($other->type !== $reference->type || $other->version !== $reference->version || $other->required !== $reference->required) {
                return false;
            }
            $actualRefs = $other->refs;
            $expectedRefs = $reference->refs;
            // Maps have no insertion order semantics; opaque values never undergo numeric coercion.
            ksort($actualRefs, SORT_STRING);
            ksort($expectedRefs, SORT_STRING);
            if ($actualRefs !== $expectedRefs) {
                return false;
            }
        }

        return true;
    }

    public function verifyBinding(Selection $selection, ResolvedIsolation $resolved): void
    {
        if ($selection->mode === IsolationMode::Central) {
            return;
        }
        $profile = $this->composition->profiles[$selection->expectedProfile->id] ?? null;
        $capability = is_array($profile) ? ($profile['bindingCapability'] ?? null) : null;
        $verifier = $this->composition->services['tenant:binding/default'] ?? null;
        if ($capability === null && $verifier === null) {
            return;
        } // Trusted synthetic no-IO resolver profile.
        if (! is_string($capability) || ! $verifier instanceof BindingVerifier) {
            throw new TenantFailure('unsupported_capability');
        }
        $expected = $resolved->context->context->binding ?? throw new BindingMismatch;
        $proof = $verifier->verify(new BindingVerificationInput($expected, $resolved->facets->require(new CapabilityId($capability))));
        if ($proof->expected->resourceRef !== $expected->resourceRef || $proof->expected->incarnation !== $expected->incarnation || $proof->expected->routeRevision !== $expected->routeRevision) {
            throw new BindingMismatch;
        }
    }
}
