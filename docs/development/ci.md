# Continuous integration

Everything runs in one workflow, `.github/workflows/ci.yml`, with one required status check: **CI gate**.

```mermaid
flowchart LR
  changes[Detect changes] --> quality[Quality gate<br/>PHP 8.6]
  quality --> sqlite84[SQLite tests<br/>PHP 8.4]
  quality --> sqlite86[SQLite tests<br/>PHP 8.6]
  quality --> pg84[PostgreSQL 19 tests<br/>PHP 8.4]
  quality --> pg86[PostgreSQL 19 tests<br/>PHP 8.6]
  changes --> docs[Documentation build]
  sqlite84 & sqlite86 & pg84 & pg86 & docs --> gate{{CI gate}}
```

| Job | Runs |
| --- | --- |
| Detect changes | On pull requests, `dorny/paths-filter` decides whether code or docs changed. Full manual runs, pushes to main and scheduled runs select both paths. |
| Quality gate | Pint, PHPStan (with a result cache), Rector dry run, Packman gate, PHP API and error-code checks, package boundaries, `composer audit`. |
| SQLite tests | `pest --exclude-group=pg` on PHP 8.4 and 8.6. |
| PostgreSQL tests | `pest --group=pg` against a `postgres:19` service on PHP 8.4 and 8.6. |
| Documentation build | `npm ci` and `npm run docs:build`. |
| CI gate | Passes only if every job succeeded or was skipped by the path filter. |

Triggers: pushes to `main`, pull requests, manual runs (`workflow_dispatch`) and a weekly schedule
(Mondays 06:17 UTC). A newer run for the same branch or pull request cancels the older one.

## Conventions

- Actions are pinned to full commit SHAs with the version in a comment. Update them deliberately.
- The composite action `.github/actions/setup-php` checks out Packman at `packman-ref` beside the
  repository, installs PHP with the needed extensions and the locked Composer dependencies with a cache.
- Jobs get `contents: read` only, and checkouts do not persist credentials.
- Test commands fail on skipped, incomplete, risky and deprecation-triggering tests.
- Make **CI gate** the only required check in branch protection; it stays correct when jobs are added or
  skipped.

Validate the workflow locally with [`actionlint`](https://github.com/rhysd/actionlint).

## Running CI by hand

```bash
gh workflow run ci.yml --ref <branch> -F quality_only=true  # static checks and package contracts
gh workflow run ci.yml --ref <branch>                      # full matrix and CI gate
gh run watch
gh run rerun <run-id> --failed   # rerun only the failed jobs
```
