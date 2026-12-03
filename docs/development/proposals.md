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
