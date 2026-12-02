# Contributing

Tenant is a monorepo of four packages: `packages/core` (`axiomasoft/tenant`), `packages/laravel`,
`packages/postgres` and `packages/panels`. The root Composer project is the development workspace.
The developer documentation is in [docs/development](docs/development/index.md).

## Setup

PHP 8.4 to 8.6 with `intl`, `pdo_pgsql`, `posix` and `sodium`. Check out
[Packman](https://github.com/axiomasoft/packman) at tag `v0.1.2` next to this repository
(`../packman`); `composer.json` loads it through path repositories, as CI does.

```sh
composer install
npm ci                     # only for the documentation site
```

`bin/with-php <version> <command>` runs a command with another installed PHP binary, for example
`bin/with-php 8.4 composer test`; `bin/with-php 8.4 --check` only checks that it exists.

## Checks

```sh
composer test              # everything except the pg group
composer test:pg           # PostgreSQL tests
composer lint:check
composer analyse
composer refactor:check
composer gate
composer php-api
composer error-codes
composer boundaries
composer security:audit
npm run docs:build
```

`test:pg` expects a disposable PostgreSQL on `127.0.0.1:54329`, database `tenant_test`, user `skm`,
password `skm_dev`, and `PACKMAN_TEST_DESTRUCTIVE_OPT_IN=1`, as set in `phpunit.xml` and the CI service.
The database name must end in `_test`. See [Testing](docs/development/testing.md).

## Rules

- Keep `#[Api]`, `#[Spi]` and `#[Internal]` accurate. After a public or SPI change run
  `vendor/bin/packman php-api --write` and commit the snapshot.
- Do not import another package's `Internal` namespace or add a framework dependency to `packages/core`.
- Packages depend on each other with `self.version`.
- Use Conventional Commits; say what changed and why. Mark breaking changes with `!`.
- Larger redesigns start as an entry in [Proposals](docs/development/proposals.md); decisions that change
  a contract get an ADR in `docs/adr`.
- Dependency updates are reviewed by hand; Dependabot is not enabled and CI runs `composer audit`.
- Do not commit agent or local working files (`.claude/`, `.codex/`, `.gemini/`, `AGENTS.md`, `build/`,
  `review/`, `composer.local.*`); they are ignored.

## License

MIT, see [LICENSE](LICENSE). Report vulnerabilities privately as described in [SECURITY.md](SECURITY.md).
