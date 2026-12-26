<?php

declare(strict_types=1);

namespace Tenant\Postgres\Internal\Crypto;

use Packman\Attributes\Internal;
use Tenant\Postgres\Exceptions\Provisioning\TemplateIntegrityException;

use function base64_decode;
use function base64_encode;
use function rtrim;
use function strtr;

/** @internal Shared unpadded base64url encoder/decoder for signed manifests and route descriptors. */
#[Internal]
final class Base64Url
{
    public static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    /** @return non-empty-string */
    public static function decode(string $value, string $errorMessage = 'Invalid base64url encoding.'): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), strict: true);
        if ($decoded === false || $decoded === '') {
            throw new TemplateIntegrityException($errorMessage);
        }

        return $decoded;
    }
}
