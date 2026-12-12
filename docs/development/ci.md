# Continuous integration

Everything runs in one workflow, `.github/workflows/ci.yml`, with one required status check: **CI gate**.

```mermaid
flowchart LR
  changes[Detect changes] --> wf[Workflow lint<br/>actionlint, zizmor]
  changes --> quality[Quality gate<br/>PHP 8.6]
  quality --> sqlite[SQLite tests<br/>PHP 8.4, 8.5, 8.6]
  quality --> pg[PostgreSQL 18, 19 tests<br/>PHP 8.4, 8.6]
  changes --> docs[Documentation build]
  wf & sqlite & pg & docs --> gate{{CI gate}}
```

| Job | Runs |
| --- | --- |
| Detect changes | On pull requests, `dorny/paths-filter` decides whether code, docs or workflow files changed. Pushes to main and manual runs select every path. |
| Workflow lint | `actionlint` (pinned image digest) and `zizmor` offline audits over `.github`. |
| Quality gate | Pint, PHPStan (with a result cache), Rector dry run, Packman gate, PHP API and error-code checks, package boundaries, `composer audit`. |
| SQLite tests | `pest --exclude-group=pg` on PHP 8.4, 8.5 and 8.6. |
| PostgreSQL tests | `pest --group=pg` against `postgres:18` and `postgres:19` services on PHP 8.4 and 8.6. 18 is the oldest major the Vaulter consumers run. |
| Documentation build | `npm ci` and `npm run docs:build`. |
| CI gate | Passes only if every job succeeded or was skipped by the path filter. |

Triggers: pushes to `main`, pull requests and manual runs (`workflow_dispatch`). There is no schedule;
`composer audit` runs with every code change, and a full run can be started by hand at any time. A newer
run for the same branch or pull request cancels the older one.

## Conventions

- Actions are pinned to full commit SHAs with the version in a comment, and the actionlint image to a
  digest. Update them deliberately; Dependabot is not used.
- Local actions use GitHub's self-repository form `$/.github/actions/...`. actionlint does not parse it
  yet, so `.github/actionlint.yaml` ignores only that message.
- The composite action `.github/actions/setup-php` fetches Packman at the commit in `packman-sha`
  (tag `v0.1.2`) beside the repository, installs PHP with the needed extensions and the locked Composer
  dependencies with a cache. A commit is used instead of the tag because a tag can be moved.
- Jobs get `contents: read` only, and checkouts do not persist credentials.
- Test commands fail on skipped, incomplete, risky and deprecation-triggering tests.
- Make **CI gate** the only required check in branch protection; it stays correct when jobs are added or
  skipped.

Validate the workflow locally with [`actionlint`](https://github.com/rhysd/actionlint) and
[`zizmor`](https://docs.zizmor.sh) (`zizmor --offline .github`).

## Running CI by hand

```bash
gh workflow run ci.yml --ref <branch> -F quality_only=true  # static checks and package contracts
gh workflow run ci.yml --ref <branch>                      # full matrix and CI gate
gh run watch
gh run rerun <run-id> --failed   # rerun only the failed jobs
```
