# Project status

Updated: 2026-12-23

## Current state

- Repository: `oc.deployer`, branch `main`.
- The CLI and standalone web deployer share `GitDiagnostics` and `GitDeployer`
  in the `OcDeployer` namespace.
- The product artifact is one PHP file and supports arbitrary filenames.
- Product name: `oc.deployer`. Artifact path: `dist/oc.deployer.php`.
- The simplified deployer is the maintained baseline. Earlier fixture-only
  implementation and infrastructure are removed from this baseline.
- Self-update remains out of scope.

## Current behavior

- `status`, `check [--target]`, `install`, `update`, `backups` and
  `rollback <backup-id>` are available in CLI and browser.
- Install runs in the deployer directory even when hosting files are present.
  It preserves the deployer filename and unrelated files/directories, checks
  the complete OpenCart tree for path conflicts before publishing, and names
  any conflicting path. An existing OpenCart Git checkout is directed to
  Update.
- Update is fast-forward only. It rejects tracked edits, divergence, unfinished
  Git work and actual collisions with untracked or ignored paths. It creates a
  verified Git bundle before publication.
- Rollback verifies the chosen bundle, creates a safety bundle and refuses
  conflicts. It does not change remote history.
- Untracked and ignored modules, extensions, themes, images and configuration
  stay in place when their paths do not collide. The deployer does not touch the
  database.
- A shared lock blocks concurrent changes. A `started` operation record blocks
  later mutations after interruption; recovery remains manual.
- State storage is created automatically outside the shop and document root,
  with owner-only permissions. `OC_DEPLOYER_STATE_DIR` is an optional absolute
  override. `OC_DEPLOYER_PASSWORD` optionally enables HTTP Basic auth. HTTPS,
  POST, explicit confirmation and a stateless same-site CSRF token are used in
  the browser. No PHP sessions or external config file are required.

## Recent simplification

- Renamed product branding to `oc.deployer`, updated CLI and web labels,
  documentation, build output, namespace and Git service name, and retained
  runtime support for arbitrary PHP filenames. Environment settings now use
  the `OC_DEPLOYER_*` prefix.
- Removed the fixture-only deployment/backup/journal classes and their tests;
  the standalone artifact never used them.
- Removed external PHP config loading, `install_dir`, login/session storage,
  brute-force counters and session lifetime handling.
- Added in-place install and kept the deployer's deployed basename through
  installation, update and rollback checks.
- Rewrote `README.md` and `SPEC.md` to describe only the current usable CLI and
  browser workflow.
- Removed the empty-directory requirement for Install. In-place publication
  adds OpenCart files individually after full conflict preflight and publishes
  Git metadata last. Tests cover unrelated `.well-known` and `robots.txt`
  files, exact conflict reporting, no publication before conflict detection,
  and existing-repository handling.

## Verification

- `python3 tests/run.py`: PASS on PHP 8.2.37, including disposable Git install,
  update, backup, rollback and reverse update; user config/module/extension/
  theme/image preservation; and the HTTP install → update → backups → rollback
  → update cycle. Web checks cover HTTPS, optional Basic auth, stateless CSRF,
  private state and arbitrary deployer names.
- `python3 -O tests/run.py`: PASS on PHP 8.2.37.
- PHP 7.4.33, 8.2.32 and 8.4.27 were not available locally. Only PHP 8.2.37
  was run; the independent audit's adapted matrix is not a substitute for a
  local run.
- The independent audit previously found state-directory exposure, session
  auto-start bypass and CLI dependence on web credentials. This simplification
  removes session/config authentication paths and rejects non-private or
  document-root state directories. Regressions confirm the web checks fail
  closed and standard PHP sessions cannot bypass optional Basic auth.
- PHP syntax, PHP CS Fixer preview (zero proposed changes), central vertical
  whitespace checker and `git diff --check` passed. The central standards
  checkout is at `e4361b3`.
- After the Install correction, `python3 tests/run.py` and
  `python3 -O tests/run.py` both pass on PHP 8.2.37. These runs include a
  disposable in-place install preserving unrelated hosting files, a concrete
  path-conflict refusal before publication, and routing an existing OpenCart
  Git checkout to Update.
- PHP syntax checks, PHP CS Fixer preview (zero proposed changes), central
  vertical whitespace checker and `git diff --check` pass for the final
  changes. The central standards checkout is still at `e4361b3`.
- Final built artifact `dist/oc.deployer.php` SHA-256:
  `b32cba8c352cd8b32ad84605103e3725739f4d51f35a75438536775f3ec934b9`.
- Real hosting behavior and database behavior have not been tested. No database
  code is present in install/update/rollback. A local archive outside the
  project tree is not included in the repository.

## Next action

Stop for independent audit of the simplified deployer. Do not start self-update.
