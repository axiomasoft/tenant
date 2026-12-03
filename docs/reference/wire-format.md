# Context wire format

A `ContextReference` is the scalar form of a selection that can leave the process, for example in a
queued job. Its schema is `tenant.context/1`. `Tenant\Laravel\Codec\JsonContextCodec` encodes it as JSON.
In PHP, read the validated values from its typed properties (`mode`, `profile`, `identity`, `binding`,
`extensions`); the raw `envelope` array is what codecs serialize.

```json
{
  "extensions": [{"refs": {"city": "north"}, "required": true, "type": "acme:city", "version": 1}],
  "incarnation": "7",
  "isolationId": "acme",
  "mode": "tenant",
  "namespace": "org",
  "profileId": "laravel-scoped",
  "profileVersion": 1,
  "resourceRef": "org:acme",
  "routeRevision": "1",
  "schema": "tenant.context/1"
}
```

## Fields

| Field | Type | Rule |
| --- | --- | --- |
| `schema` | string | Exactly `tenant.context/1`. |
| `mode` | string | `tenant`, `single` or `central` (`IsolationMode`). |
| `profileId` | string | `^[a-z][a-z0-9._-]*$`, at most 96 bytes. |
| `profileVersion` | int | 1 to 2147483647. |
| `namespace` | string | Identity namespace: `^[a-z][a-z0-9]*(?:[._-][a-z0-9]+)*$`, at most 48 bytes. |
| `isolationId` | string | Identity ID: 1 to 96 bytes of NFC-normalized UTF-8 without control characters. |
| `resourceRef`, `incarnation`, `routeRevision` | string | `^[A-Za-z0-9][A-Za-z0-9._:/-]*$`, at most 128 bytes; `resourceRef` must not contain `://`. |
| `extensions` | list | Up to 16 extensions, each type at most once. |

Each extension has exactly `type` (a capability ID such as `acme:city`, up to 128 ASCII bytes), `version` (int, 1 to 2147483647), `required` (bool) and
`refs`: 1 to 16 entries whose keys match `^[a-z][a-zA-Z0-9]*$` (at most 48 bytes) and whose values are
1 to 128 bytes of UTF-8 without control characters.

## Mode rules

- `central`: no `namespace`, `isolationId`, `resourceRef`, `incarnation` or `routeRevision`, and no
  extensions.
- `tenant` and `single`: all five identity and binding fields are required.
- `single`: `profileId` must be `single` and `profileVersion` must be `1`.

No other keys are allowed.

## JSON encoding

`JsonContextCodec::encode()` sorts keys and extension types, writes UTF-8 without escaping slashes, and
decodes its own output to prove it round-trips. `decode()` accepts at most 16384 bytes of valid UTF-8,
nesting depth 32, and rejects duplicate keys before PHP's decoder could silently drop them.

## JSON Schema

[`packages/core/resources/schemas/context-reference.schema.json`](https://github.com/axiomasoft/tenant/blob/main/packages/core/resources/schemas/context-reference.schema.json)
describes the envelope for external producers (JSON Schema 2020-12). The schema checks the structure, identifier grammar and character counts. The codec and PHP constructor
also enforce byte lengths, NFC normalization, integer representations and uniqueness by extension type.

## Compatibility

The schema name is the version. A change that existing workers cannot read needs a new schema name and
a migration path for queued work; workers refuse unknown schemas.
