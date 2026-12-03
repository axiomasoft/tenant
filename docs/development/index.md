# Development

This section is for people changing Tenant itself.

- [Architecture](./architecture): packages, layers and the rules between them.
- [Processes](./processes): how entering a context, queued jobs, claims and drops work, with diagrams.
- [Testing](./testing): local setup and the test suites.
- [CI](./ci): the workflow and its required check.
- [Proposals](./proposals): larger changes that are agreed in principle but not done yet.

## Local setup

```bash
git clone https://github.com/axiomasoft/tenant.git
git clone --branch v0.1.2 https://github.com/axiomasoft/packman.git packman   # next to tenant/
cd tenant
composer install
npm ci            # only for the documentation
```

`composer.json` resolves `axiomasoft/packman*` from `../packman/packages/*`, so Packman must be checked out
beside the repository at the tag CI uses (see `.github/actions/setup-php/action.yml`).

To run a command with another installed PHP version: `bin/with-php 8.4 vendor/bin/pest`
(`bin/with-php 8.4 --check` only verifies that the binary exists).

## Conventions

- PHP 8.4 to 8.6, `declare(strict_types=1)`, final readonly classes where possible.
- Backed enums for closed vocabularies, value objects that validate in the constructor, no `mixed` in
  public signatures.
- Public API is marked with Packman's `#[Api]` attribute and recorded by `packman php-api`; internal code
  lives under `Internal` namespaces and is marked `#[Internal]`.
- Commits follow Conventional Commits and say what changed and why. Breaking changes use `!`.
