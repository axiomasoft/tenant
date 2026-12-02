## What and why

## Checks

- [ ] `composer test` (and `composer test:pg` for PostgreSQL changes, against a disposable `_test` database)
- [ ] `composer analyse`, `composer lint:check`, `composer refactor:check`
- [ ] Public API or error codes changed: snapshots regenerated (`packman php-api --write`, `composer error-codes`)
- [ ] Behaviour or configuration changed: documentation under `docs/` updated
- [ ] No agent or local working files committed
