<?php

declare(strict_types=1);

use Opis\JsonSchema\Validator;
use Tenant\Data\Context\ContextReference;

/** @return array<string, mixed> */
function wireTenant(): array
{
    return ['schema' => 'tenant.context/1', 'mode' => 'tenant', 'profileId' => 'laravel-scoped', 'profileVersion' => 1, 'namespace' => 'org', 'isolationId' => 'acme', 'resourceRef' => 'org:acme', 'incarnation' => '7', 'routeRevision' => '1', 'extensions' => [['type' => 'acme:city', 'version' => 1, 'required' => true, 'refs' => ['city' => 'north']]]];
}

function schemaAccepts(array $envelope): bool
{
    $schema = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/resources/schemas/context-reference.schema.json'), false, 512, JSON_THROW_ON_ERROR);
    $document = json_decode(json_encode($envelope, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);

    return new Validator()->validate($document, $schema)->isValid();
}

function referenceAccepts(array $envelope): bool
{
    try {
        new ContextReference($envelope);

        return true;
    } catch (InvalidArgumentException) {
        return false;
    }
}

it('agrees with ContextReference on valid and invalid envelopes', function (string $name, array $envelope, bool $valid): void {
    expect(schemaAccepts($envelope))->toBe($valid, "schema: {$name}")
        ->and(referenceAccepts($envelope))->toBe($valid, "ContextReference: {$name}");
})->with(function (): iterable {
    $tenant = wireTenant();
    $central = ['schema' => 'tenant.context/1', 'mode' => 'central', 'profileId' => 'central', 'profileVersion' => 1, 'extensions' => []];
    $single = ['mode' => 'single', 'profileId' => 'single'] + $tenant;
    $without = static fn (string $key): array => array_diff_key($tenant, [$key => true]);

    yield 'tenant' => ['tenant', $tenant, true];
    yield 'central' => ['central', $central, true];
    yield 'single' => ['single', ['extensions' => []] + $single, true];
    yield 'central with identity' => ['central with identity', $central + ['namespace' => 'org'], false];
    yield 'central with extensions' => ['central with extensions', ['extensions' => $tenant['extensions']] + $central, false];
    yield 'tenant without namespace' => ['tenant without namespace', $without('namespace'), false];
    yield 'tenant without incarnation' => ['tenant without incarnation', $without('incarnation'), false];
    yield 'single with other profile' => ['single with other profile', ['profileId' => 'laravel-scoped'] + $single, false];
    yield 'single with other version' => ['single with other version', ['profileVersion' => 2] + $single, false];
    yield 'unknown schema' => ['unknown schema', ['schema' => 'tenant.context/2'] + $tenant, false];
    yield 'unknown mode' => ['unknown mode', ['mode' => 'shared'] + $tenant, false];
    yield 'unknown key' => ['unknown key', $tenant + ['extra' => 1], false];
    yield 'uppercase profile id' => ['uppercase profile id', ['profileId' => 'Scoped'] + $tenant, false];
    yield 'profile version zero' => ['profile version zero', ['profileVersion' => 0] + $tenant, false];
    yield 'profile version too large' => ['profile version too large', ['profileVersion' => 2147483648] + $tenant, false];
    yield 'bad namespace' => ['bad namespace', ['namespace' => 'Org'] + $tenant, false];
    yield 'empty isolation id' => ['empty isolation id', ['isolationId' => ''] + $tenant, false];
    yield 'resource ref with scheme' => ['resource ref with scheme', ['resourceRef' => 'pg://x'] + $tenant, false];
    yield 'bad route revision' => ['bad route revision', ['routeRevision' => '-1'] + $tenant, false];
    yield 'too many extensions' => ['too many extensions', ['extensions' => array_map(static fn (int $i): array => ['type' => "acme:e{$i}", 'version' => 1, 'required' => false, 'refs' => ['k' => 'v']], range(1, 17))] + $tenant, false];
    yield 'extension without refs' => ['extension without refs', ['extensions' => [['type' => 'acme:city', 'version' => 1, 'required' => true, 'refs' => []]]] + $tenant, false];
    yield 'extension ref key uppercase' => ['extension ref key uppercase', ['extensions' => [['type' => 'acme:city', 'version' => 1, 'required' => true, 'refs' => ['City' => 'x']]]] + $tenant, false];
    $extension = $tenant['extensions'][0];
    yield 'invalid capability' => ['invalid capability', ['extensions' => [['type' => 'invalid'] + $extension]] + $tenant, false];
    yield 'control character in isolation id' => ['control character in isolation id', ['isolationId' => "acme\n"] + $tenant, false];
    yield 'control character in refs' => ['control character in refs', ['extensions' => [['refs' => ['city' => "a\x7fb"]] + $extension]] + $tenant, false];
    yield 'trailing newline in profile' => ['trailing newline in profile', ['profileId' => "acme\n"] + $tenant, false];
    yield 'duplicate extension' => ['duplicate extension', ['extensions' => [$extension, $extension]] + $tenant, false];
    yield 'extension extra key' => ['extension extra key', ['extensions' => [['type' => 'acme:city', 'version' => 1, 'required' => true, 'refs' => ['city' => 'x'], 'x' => 1]]] + $tenant, false];
});
