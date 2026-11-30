<?php

declare(strict_types=1);

namespace Tenant\Postgres\Data\Binding;

use InvalidArgumentException;
use Packman\Attributes\Api;
use Tenant\Postgres\Exceptions\Provisioning\TemplateIntegrityException;

use function base64_decode;
use function base64_encode;
use function is_int;
use function is_string;
use function json_encode;
use function ksort;
use function rtrim;
use function sodium_crypto_sign_detached;
use function sodium_crypto_sign_verify_detached;
use function strtr;
use function time;

use const JSON_THROW_ON_ERROR;
use const JSON_UNESCAPED_SLASHES;
use const JSON_UNESCAPED_UNICODE;
use const SORT_STRING;

/**
 * Ed25519-signed route descriptor enabling zero-central-SQL runtime binding verification.
 */
#[Api(since: '1.0')]
final readonly class SignedRouteDescriptor
{
    private const string DOMAIN_PREFIX = "tenant-route-descriptor/v1\0";

    public function __construct(
        public string $resourceRef,
        public string $incarnation,
        public string $routeRevision,
        public string $recoveryGeneration,
        public string $clusterId,
        public string $host,
        public int $port,
        public string $database,
        public string $keyId,
        public string $signature,
        public ?int $expiresAt = null,
    ) {
        foreach ([
            'resourceRef' => $resourceRef,
            'incarnation' => $incarnation,
            'routeRevision' => $routeRevision,
            'recoveryGeneration' => $recoveryGeneration,
            'clusterId' => $clusterId,
            'host' => $host,
            'database' => $database,
            'keyId' => $keyId,
            'signature' => $signature,
        ] as $field => $value) {
            if ($value === '') {
                throw new InvalidArgumentException(sprintf('Signed route descriptor field "%s" must be non-empty.', $field));
            }
        }

        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('Signed route descriptor port must be between 1 and 65535.');
        }

        if ($expiresAt !== null && $expiresAt < 1) {
            throw new InvalidArgumentException('Signed route descriptor expiresAt must be a positive Unix timestamp.');
        }
    }

    public static function sign(
        string $resourceRef,
        string $incarnation,
        string $routeRevision,
        string $recoveryGeneration,
        string $clusterId,
        string $host,
        int $port,
        string $database,
        string $keyId,
        string $secretKeyBase64Url,
        ?int $expiresAt = null,
    ): self {
        if ($secretKeyBase64Url === '') {
            throw new InvalidArgumentException('Signing key must be non-empty.');
        }

        $secretKey = self::decodeBase64Url($secretKeyBase64Url);
        if (strlen($secretKey) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) {
            throw new InvalidArgumentException('Invalid Ed25519 secret key length.');
        }

        $payload = self::canonicalPayload(
            $resourceRef,
            $incarnation,
            $routeRevision,
            $recoveryGeneration,
            $clusterId,
            $host,
            $port,
            $database,
            $keyId,
            $expiresAt,
        );
        $rawSignature = sodium_crypto_sign_detached(self::DOMAIN_PREFIX.$payload, $secretKey);
        $signature = rtrim(strtr(base64_encode($rawSignature), '+/', '-_'), '=');

        return new self(
            resourceRef: $resourceRef,
            incarnation: $incarnation,
            routeRevision: $routeRevision,
            recoveryGeneration: $recoveryGeneration,
            clusterId: $clusterId,
            host: $host,
            port: $port,
            database: $database,
            keyId: $keyId,
            signature: $signature,
            expiresAt: $expiresAt,
        );
    }

    /** @param array<string, mixed> $data */
    public static function fromArray(array $data): self
    {
        $requiredStrings = [
            'resource_ref',
            'incarnation',
            'route_revision',
            'recovery_generation',
            'cluster_id',
            'host',
            'database',
            'key_id',
            'signature',
        ];
        foreach ($requiredStrings as $key) {
            if (! is_string($data[$key] ?? null) || $data[$key] === '') {
                throw new InvalidArgumentException(sprintf('Signed route descriptor missing valid "%s".', $key));
            }
        }

        $port = $data['port'] ?? null;
        if (! is_int($port)) {
            throw new InvalidArgumentException('Signed route descriptor "port" must be an integer.');
        }

        $expiresAt = $data['expires_at'] ?? null;
        if ($expiresAt !== null && ! is_int($expiresAt)) {
            throw new InvalidArgumentException('Signed route descriptor "expires_at" must be an integer or null.');
        }

        /** @var non-empty-string $resourceRef */
        $resourceRef = $data['resource_ref'];
        /** @var non-empty-string $incarnation */
        $incarnation = $data['incarnation'];
        /** @var non-empty-string $routeRevision */
        $routeRevision = $data['route_revision'];
        /** @var non-empty-string $recoveryGeneration */
        $recoveryGeneration = $data['recovery_generation'];
        /** @var non-empty-string $clusterId */
        $clusterId = $data['cluster_id'];
        /** @var non-empty-string $host */
        $host = $data['host'];
        /** @var non-empty-string $database */
        $database = $data['database'];
        /** @var non-empty-string $keyId */
        $keyId = $data['key_id'];
        /** @var non-empty-string $signature */
        $signature = $data['signature'];

        return new self(
            resourceRef: $resourceRef,
            incarnation: $incarnation,
            routeRevision: $routeRevision,
            recoveryGeneration: $recoveryGeneration,
            clusterId: $clusterId,
            host: $host,
            port: $port,
            database: $database,
            keyId: $keyId,
            signature: $signature,
            expiresAt: $expiresAt,
        );
    }

    /** @param array<string, string> $trustedKeys */
    public function assertTrusted(array $trustedKeys, ?int $now = null): void
    {
        $encodedKey = $trustedKeys[$this->keyId] ?? null;
        if (! is_string($encodedKey) || $encodedKey === '') {
            throw new TemplateIntegrityException('The signed route descriptor key is not trusted.');
        }

        $publicKey = self::decodeBase64Url($encodedKey);
        $signature = self::decodeBase64Url($this->signature);
        if (strlen($publicKey) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new TemplateIntegrityException('The signed route descriptor has malformed cryptographic bytes.');
        }

        $payload = self::canonicalPayload(
            $this->resourceRef,
            $this->incarnation,
            $this->routeRevision,
            $this->recoveryGeneration,
            $this->clusterId,
            $this->host,
            $this->port,
            $this->database,
            $this->keyId,
            $this->expiresAt,
        );

        if (! sodium_crypto_sign_verify_detached($signature, self::DOMAIN_PREFIX.$payload, $publicKey)) {
            throw new TemplateIntegrityException('The signed route descriptor signature is invalid.');
        }

        $currentTime = $now ?? time();
        if ($this->expiresAt !== null && $this->expiresAt < $currentTime) {
            throw new TemplateIntegrityException('The signed route descriptor has expired.');
        }
    }

    /** @param array<string, mixed> $route */
    public function matchesRoute(array $route): bool
    {
        $routeHost = $route['host'] ?? null;
        $routeDatabase = $route['database'] ?? null;
        $routePort = $route['port'] ?? 5432;

        if (! is_string($routeHost) || ! is_string($routeDatabase) || (! is_int($routePort) && ! is_string($routePort))) {
            return false;
        }

        return $routeHost === $this->host
            && $routeDatabase === $this->database
            && (int) $routePort === $this->port;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        $data = [
            'cluster_id' => $this->clusterId,
            'database' => $this->database,
            'host' => $this->host,
            'incarnation' => $this->incarnation,
            'key_id' => $this->keyId,
            'port' => $this->port,
            'recovery_generation' => $this->recoveryGeneration,
            'resource_ref' => $this->resourceRef,
            'route_revision' => $this->routeRevision,
            'signature' => $this->signature,
        ];

        if ($this->expiresAt !== null) {
            $data['expires_at'] = $this->expiresAt;
        }

        return $data;
    }

    private static function canonicalPayload(
        string $resourceRef,
        string $incarnation,
        string $routeRevision,
        string $recoveryGeneration,
        string $clusterId,
        string $host,
        int $port,
        string $database,
        string $keyId,
        ?int $expiresAt,
    ): string {
        $fields = [
            'cluster_id' => $clusterId,
            'database' => $database,
            'host' => $host,
            'incarnation' => $incarnation,
            'key_id' => $keyId,
            'port' => $port,
            'recovery_generation' => $recoveryGeneration,
            'resource_ref' => $resourceRef,
            'route_revision' => $routeRevision,
        ];

        if ($expiresAt !== null) {
            $fields['expires_at'] = $expiresAt;
        }

        ksort($fields, SORT_STRING);

        return json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return non-empty-string */
    private static function decodeBase64Url(string $value): string
    {
        $decoded = base64_decode(strtr($value, '-_', '+/'), strict: true);
        if ($decoded === false || $decoded === '') {
            throw new TemplateIntegrityException('Invalid base64url encoding in signed route descriptor.');
        }

        return $decoded;
    }
}
