<?php

declare(strict_types=1);

namespace Tenant\Internal\Validation;

use InvalidArgumentException;
use Packman\Attributes\Internal;
use Tenant\Data\Context\ExtensionRef;

#[Internal]
final class Validate
{
    /**
     * @param  list<ExtensionRef>  $actual
     * @param  list<ExtensionRef>  $expected
     */
    public static function sameExtensions(array $actual, array $expected): bool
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

    /** @param array<mixed> $extensions */
    public static function extensions(array $extensions): void
    {
        if (! array_is_list($extensions) || count($extensions) > 16) {
            throw new InvalidArgumentException('Invalid extensions');
        }
        $seen = [];
        foreach ($extensions as $extension) {
            if (! $extension instanceof ExtensionRef || isset($seen[$extension->type])) {
                throw new InvalidArgumentException('Invalid extension');
            }
            $seen[$extension->type] = true;
        }
    }

    /**
     * @param  array<mixed>  $refs
     * @return array<string, string>
     */
    public static function refs(array $refs): array
    {
        foreach ($refs as $key => $value) {
            if (! is_string($key) || ! is_string($value) || strlen($key) > 48 || preg_match('/^[a-z][a-zA-Z0-9]*$/D', $key) !== 1 || $value === '' || strlen($value) > 128 || preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
                throw new InvalidArgumentException('Invalid extension reference');
            }
        }

        return $refs;
    }
}
