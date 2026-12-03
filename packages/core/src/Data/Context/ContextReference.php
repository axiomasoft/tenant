<?php

declare(strict_types=1);

namespace Tenant\Data\Context;

use InvalidArgumentException;
use Packman\Attributes\Api;
use Tenant\Data\Verification\BindingExpectation;
use Tenant\Enums\IsolationMode;
use Tenant\Internal\Validation\ArraySnapshot;
use Tenant\Internal\Validation\Validate;

/**
 * Validated `tenant.context/1` envelope. The raw envelope stays available for codecs; the typed
 * properties (mode, profile, identity, binding, extensions) are what consumers should read.
 */
#[Api(since: '1.0')]
final readonly class ContextReference
{
    /** @var array<string, mixed> */
    public array $envelope;

    public IsolationMode $mode;

    public ProfileRef $profile;

    /** Null for central references. */
    public ?IsolationIdentity $identity;

    /** Null for central references. */
    public ?BindingExpectation $binding;

    /** @var list<ExtensionRef> */
    public array $extensions;

    /** @param array<string, mixed> $envelope */
    public function __construct(array $envelope)
    {
        $allowed = ['schema', 'mode', 'namespace', 'isolationId', 'profileId', 'profileVersion', 'resourceRef', 'incarnation', 'routeRevision', 'extensions'];
        if (array_diff(array_keys($envelope), $allowed) !== [] || ($envelope['schema'] ?? null) !== 'tenant.context/1' || ! is_string($envelope['mode'] ?? null) || IsolationMode::tryFrom($envelope['mode']) === null || ! is_string($envelope['profileId'] ?? null) || ! is_int($envelope['profileVersion'] ?? null) || ! is_array($envelope['extensions'] ?? null)) {
            throw new InvalidArgumentException('Invalid context reference');
        }
        $mode = IsolationMode::from($envelope['mode']);
        $profile = new ProfileRef($envelope['profileId'], $envelope['profileVersion']);
        $identity = null;
        $binding = null;
        if ($envelope['profileVersion'] > 2147483647 || ! array_is_list($envelope['extensions']) || count($envelope['extensions']) > 16) {
            throw new InvalidArgumentException('Invalid context reference');
        }
        if ($mode === IsolationMode::Central) {
            foreach (['namespace', 'isolationId', 'resourceRef', 'incarnation', 'routeRevision'] as $key) {
                if (array_key_exists($key, $envelope)) {
                    throw new InvalidArgumentException('Central reference contains identity');
                }
            }
            if ($envelope['extensions'] !== []) {
                throw new InvalidArgumentException('Central reference contains extensions');
            }
        } else {
            foreach (['namespace', 'isolationId', 'resourceRef', 'incarnation', 'routeRevision'] as $key) {
                if (! is_string($envelope[$key] ?? null)) {
                    throw new InvalidArgumentException('Missing reference binding');
                }
            }
            $identity = new IsolationIdentity($envelope['namespace'], $envelope['isolationId']);
            $binding = new BindingExpectation($envelope['resourceRef'], $envelope['incarnation'], $envelope['routeRevision']);
            if ($mode === IsolationMode::Single && ($profile->id !== ProfileRef::single()->id || $profile->version !== ProfileRef::single()->version)) {
                throw new InvalidArgumentException('Invalid single profile');
            }
        }
        $seen = [];
        $extensions = [];
        foreach ($envelope['extensions'] as $extension) {
            if (! is_array($extension) || array_diff(array_keys($extension), ['type', 'version', 'required', 'refs']) !== [] || ! is_string($extension['type'] ?? null) || ! is_int($extension['version'] ?? null) || ! is_bool($extension['required'] ?? null) || ! is_array($extension['refs'] ?? null)) {
                throw new InvalidArgumentException('Invalid extension');
            }
            $ref = new ExtensionRef($extension['type'], $extension['version'], $extension['required'], Validate::refs($extension['refs']));
            if (isset($seen[$ref->type])) {
                throw new InvalidArgumentException('Duplicate extension');
            }
            $seen[$ref->type] = true;
            $extensions[] = $ref;
        }
        $this->envelope = ArraySnapshot::copy($envelope);
        $this->mode = $mode;
        $this->profile = $profile;
        $this->identity = $identity;
        $this->binding = $binding;
        $this->extensions = $extensions;
    }
}
