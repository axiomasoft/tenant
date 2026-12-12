# Proposals

## PHP-FPM and Redis integration

Exercise supervisor replacement after a poisoned PHP-FPM worker terminates, and session isolation across
requests backed by Redis. These scenarios require service fixtures beyond the CLI and queue subprocess
tests. Keep them in a dedicated CI job so a service failure can be retried independently.

## Catalog and diagnostic vocabularies

Clusters use a single status (`active`) and templates use a single status (`ready`). Introduce enums and
database constraints when another state requires a transition policy. Likewise, keep the diagnostic
sink's string reason while `observer_failed` is the sole value. Changing its type requires coordinating
with sink implementations.

## Context envelopes

Keep the validated envelope available to codecs alongside the typed properties. Consider deprecation
when codecs have a supported replacement for serializing the wire form.

## Journal and recovery responsibilities

Keep provisioning transactions in `ProvisionJournal` and recovery orchestration in `RecoveryOperator`.
The physical target claim has its own transaction and can be verified independently. Consider another
split when a caller needs one of the remaining responsibilities independently.

## Generating configuration schemas

The configuration schema represents `database_search_path` as a string, a list of strings or null. Use
Packman's schema generator when it can preserve that union. Keep the runtime profile vocabulary and
defaults checked against the PHP configuration in the meantime.

## Archive and receipt schemas

Publish schemas for archive manifests and operation receipts when an external producer or consumer
needs a wire contract. Verify each schema against the corresponding PHP serializer and reader.

## Closing connections in packman-testkit

`Packman\Testkit\PackageTestCase` leaves every resolved database connection open when a test ends:
Testbench flushes the container, but the PDO handles stay reachable from static resolvers until the PHP
process exits. `TenantPostgresTestCase` now disconnects them in `tearDown()`. Moving that into
`PackageTestCase` would fix every package built on the testkit; remove the local override once a
Packman release does it.

## Verifying Laravel 12

`tenant-laravel`, `tenant-postgres` and `tenant-panels` declare `illuminate/*: ^12.0 || ^13.0`, but CI
only installs the locked Laravel 13. A Laravel 12 job cannot be added with the current dev toolchain:
Pest 5 requires `symfony/process ^8.1` and Laravel 12 requires `^7.2` (whose releases are also
flagged by a Packagist advisory today). Either drop Laravel 12 from the constraints in the next minor
release, or add a compatibility job that installs Laravel 12 with Testbench 10 and Pest 4.
