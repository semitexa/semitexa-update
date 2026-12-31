# Changelog

All notable changes to `semitexa/update`. Sections are `## <version> — <date>`
(newest first); `## Unreleased` collects changes until the next release tag.

This file is machine-read by `update:changelog` and the OS "What's new"
surface — keep entries short and operator-facing.

## 2026.12.31.2212 — 2026-12-31

### Added
- **`bin/semitexa update` measures a light project against its own set.** "New skeleton packages available" compares a project with the skeleton its `composer.json` names in `extra.semitexa.skeleton`; `semitexa/essential` writes it there. Without the setting it is `semitexa/ultimate`, as before.

## 2026.12.30.0435 — 2026-12-30

### Fixed
- **`bin/semitexa update --dry-run` says when the database will refuse a schema change.** SQLite cannot change some things in a table that exists (a column's type or default, for one), and the update stops there. The dry run counted such a change among those it would make and ended with success. Now it names the change and ends with an error (`failed` under `--json`).
- **The update no longer calls a database out of sync when there is nothing to do.** A column or a table that the code no longer has stays in the database: the update names it, without "Pending: 0 operation(s)".

## 2026.12.26.0253 — 2026-12-26

### Fixed
- **A text with `х`, `ą` or `Å` is no longer cut inside that letter.** "What's new" and `update:changelog` showed such an entry in two lines, and the reason Composer gave for refusing an update came with half a letter in it. In `.env`, what followed such a letter was read as a line of its own: with `APP_TITLE="Вибух APP_ENV=dev"` the check of required settings said it ran for another environment.

## 2026.12.15.0550 — 2026-12-15

### Fixed
- **`bin/semitexa update` no longer runs the schema sync, the scaffold and the data patches on the old code.** When composer moved any `semitexa/*` package, the run used to continue in the same process, whose classes were loaded before composer ran. A new column could be missed: on 14.12 `claim_token` from semitexa/mail was not added. Now the run continues in a fresh process, as it already did when semitexa/update itself moved. That first run shows in `update:history` as `aborted`, with the packages it moved; the fresh process records its own run.

## 2026.12.13.1727 — 2026-12-13

### Added
- **`update:status --json` and `update:plan --json`** print one envelope on one line: `schema_version`, `command`, `outcome` and `data`. A script, a CI job or an agent can read the installed release set, the update policy (automatic or manual, and the channel), the patches per phase, failed patches, the last applied patch and the last run without parsing tables. `update:plan` answers `nothing_to_do` or `pending` and lists each pending patch with its phase and whether it can be reversed. A field is renamed or removed only with a new `schema_version`; a test holds both shapes.
- **`update:status --json --check-available`** also asks the release source and reports `available`: the newest release set, whether an update is available, why, the discovery warnings (a source that could not be asked makes "no update" degraded, not current), and each package's installed and latest version. Without the flag `available` is `null` (status stays offline); a planner that throws reports `{"error": ...}` and does not fail the status.
- **`update --json`** runs the update and prints one envelope in place of the report: `outcome` is `done`, `nothing_to_do` (every stage passed and none changed anything), `failed` (with `failed_stage`), `invalid` (options that exclude each other) or, under `--dry-run`, `pending`; `data.stages` holds each stage's recap. Under `--json` the exit code tells the outcomes apart: 0 done or pending, 1 failed, 2 invalid, 3 nothing to do. Text mode keeps 0 and 1.
- **`update:history --json`** prints the same envelope: `outcome` `ok`, `data.runs` (newest first) or, with `--id`, `data.run`, each run with every journal field. A run not found or a journal that cannot be read (a refused database included, which was a stack trace) answers `outcome: failed`, exit 1. It printed a bare JSON array, or a bare object for `--id`: a caller reads `data.runs` now.
- **`update:packages:rollback --json`** prints the same envelope. `outcome` is `rolled_back`, `rolled_back_with_residue`, `nothing_to_do` or `failed`; `data` keeps the rollback's own fields (`status`, `reason`, `restart_required`, read by the host wrapper as before) and adds `deployed_at`, `backed_out` (the release set the deploy installed) and `not_undone`: the data patches applied since that deploy, each with its phase and whether it has a reverse. A rollback puts composer's state back, never a patch's data, so any such patch makes the run `rolled_back_with_residue`. Under `--json` the exit code is 4 rolled back, 5 rolled back with residue, 3 nothing to roll back, 1 failed; text mode lists the patches not undone and keeps 0 and 1.

### Fixed
- **The patch journal and the run journal work on SQLite behind a decorator.** They asked the adapter's class (`instanceof SqliteAdapter`). A SQLite connection behind query logging (`LoggingAdapter`) or a transaction's held connection is no `SqliteAdapter`, so both threw "Unsupported database adapter". They ask the adapter's dialect now (`DialectResolver::for()`), as the ORM does. An adapter that names no dialect is treated as MySQL, the ORM's default, instead of throwing.

## 2026.12.08.0801 — 2026-12-08

### Fixed
- **`bin/semitexa update` refuses a schema with errors, as `orm:sync` does.** The ORM stage read only the tables the collector returned and went on. A `#[FromTable]` class that cannot be loaded is left out of those tables, so its table was planned as gone and marked deprecated. Now the plan, a dry run and the run itself stop with the error list, before the schema lock and any DDL.

## 2026.12.01.1406 — 2026-12-01

### Changed
- **The agent docs now come from semitexa/installer.** `bin/semitexa update` reads one scaffold: the installer's, which since its last release ships `AGENTS.md`, `AGENTS_DOCTRINE.md`, `AI_CONTEXT.md`, `AI_ENTRY.md`, `AI_REFERENCE.md` and `CLAUDE.md`, with every version this package ever shipped and its whole retired list. A project sees no difference: an untouched doc is updated, an edited one gets the new version as `.new`, and the files this package retired are still removed. This package needs that installer release or later.

### Removed
- `update:scaffold:rebuild`, with this package's own scaffold copy and manifest (`resources/scaffold/`, `resources/scaffold-manifest.json`). The installer builds its manifest itself (`tools/build-manifest.php`, run by `bin/semitexa scaffold:sync`).

## 2026.11.23.0659 — 2026-11-23

### Fixed
- The auto-deploy report no longer says "operator restart required" for a restart its systemd wrapper makes. The wrapper holds `var/lock/semitexa-auto-deploy-wrapper.lock` while `update:packages:auto` runs, and the report then says the wrapper restarts the stack; a run by hand reports as before. The deploy creates the lock file, never the wrapper (nothing under `var/` is created from the host), so the first run after the script is installed still uses the old words. A host with an older copy of `tools/run-auto-deploy-systemd.sh` keeps the old words until the script is installed again (`tools/install-auto-deploy-systemd.sh`).

## 2026.11.21.1434 — 2026-11-21

### Added
- **An update stops when the new code needs a setting `.env` does not have.** `bin/semitexa update` runs a `required-settings` stage after composer and before the scaffold, the schema and the patches (under `--no-composer` too). It asks `system:doctor` of the installed code; a failing check that names a setting, such as `APP_SECRET`, ends the update with exit 1 and prints the setting, the check, the `APP_ENV` judged and the fix. Other failing checks stop nothing. The auto-deploy asks the same before `orm:sync`: a missing setting rolls the code back, and the release is tried again once `.env` changes (a setting given only through the process environment: delete `var/update/rollback/blocked.json`).

### Fixed
- `bin/semitexa update` no longer tells a project to `composer require` a skeleton package that vendor already holds as a dependency of another one (semitexa/installer, which arrives with semitexa/update). The advisory now prints once, after the stages, in the process that finishes the run. It used to print with the plan, before composer had installed the package, and again in the continuation process.

## 2026.11.20.0947 — 2026-11-20

### Changed
- **The scaffold comes from `semitexa/installer`.** `bin/semitexa update` takes
  `bin/semitexa`, the Dockerfile and the Compose files from the installer,
  which Composer now installs with this package; this package keeps only the
  agents' docs. A project file that still matches a shipped version is
  replaced as before, and an edited one is kept.
- **A release of the installer alone reaches every project.** A package the
  project gets only through another one, installed below the version the
  release set pins, now runs composer.
- **A scaffold manifest the update cannot read no longer stops it before
  composer.** The scaffold stage refuses it, and composer can still bring a
  version that reads it.

## 2026.10.09.0942 — 2026-10-09

### Added
- **`update` and `update:packages:auto` record the installed release**: the
  newest `semitexa/ultimate` release whose pins vendor/ meets, read from
  vendor/ rather than the lock. Footers name it through
  `semitexa_version()`. The record is dropped when vendor/ holds no whole
  release and kept when Packagist cannot be asked. `update:packages:auto
  --json` reports it as `release_set`.

## 2026.09.28.0838 — 2026-09-28

### Fixed
- `update` no longer fails when a release does not re-tag `semitexa/update`. It used
  that package's latest tag as the "release set", aimed half the pins at a stale
  version, and the set could not resolve. The set is now the pins of the latest
  `semitexa/ultimate` release.
- A pin is never lowered. An exact pin that is not on Packagist (a private
  package) no longer blocks the update.
- A failed `composer update` restores composer.json and composer.lock, and
  vendor/ too if composer had already moved it. The project is left exactly as
  it was.
- `--dry-run` asks composer whether the plan resolves, instead of reporting
  success for a set composer will refuse.
- After upgrading itself, `update` continues in a fresh process instead of
  stopping with "Update completed." while half the stages never ran.
- A project spanning several release dates is no longer flagged, and no longer
  runs composer on every update. That is the normal shape of an up-to-date set.

### Added
- **Run journal** (`platform_update_run_journal`): every mutating `update` run and
  every auto-deploy attempt is recorded with stages, package version deltas,
  actor, outcome, and duration.
- `update:history` — browse past runs; `--id=<run>` shows stages and package
  changes of one run.
- `update:changelog` — package version changes applied here + available
  upstream, with release-note sections from per-package CHANGELOG.md files.
- **Preflight stage** before any mutating update: database reachable, disk
  space, composer.json/lock coherence, var/ writable.
- **Run lock** (`var/lock/semitexa-update.lock`) shared by `update` and the
  auto-deploy pipeline: concurrent runs fail fast instead of racing.
- **Post-update health check**: mandatory when a health URL is configured
  (`SEMITEXA_UPDATE_HEALTHCHECK_URL`, fallback
  `SEMITEXA_AUTO_DEPLOY_HEALTHCHECK_URL`) in both the manual sweep and
  auto-deploy.
- **Auto-deploy rollback**: composer.json/lock are snapshotted before
  `composer update`; on a later failure the dependency state is restored and
  vendor reinstalled.
- Release discovery failures (unreachable Packagist, failed `git ls-remote`)
  now surface as warnings instead of silently reporting "no update".

### Changed
- `update:status` now shows the updater version, the installed release set,
  and the last recorded run.
- Read-only commands (`update:plan`, `update:status`, `--dry-run`) no longer
  create journal tables; tables are created by the first mutating run.
