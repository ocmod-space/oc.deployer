# Project status

Updated: 2026-12-25

Release target: `oc.deployer` v0.2.1.

## v0.2.1 preparation

- Runtime configuration uses only `OC_DEPLOYER_PASSWORD` and
  `OC_DEPLOYER_STATE_DIR`. Password configuration falls back to the built
  `PASSWORD` constant only when `OC_DEPLOYER_PASSWORD` is unset.
- Removed the old password variable and all compatibility/fallback handling.
  Tests and both READMEs use the same deployer environment variable names.
- v0.2.0 remains published and unchanged.

## v0.2.0 changes

- Publish OpenCart `system/storage/` source files to a configured external
  `DIR_STORAGE`, including when the admin directory has been renamed. Backup
  and Restore include deployer-managed external storage files without moving
  storage or clearing unrelated user data.
- Remove obsolete source files during Update only when the previous source
  commit is known and the local regular file still matches its old source
  blob. Keep and report locally modified files; skip automatic removal when
  the previous source commit cannot be verified.
- Create missing internal `system/storage/` directories during clean Install,
  including `session/` source files.
- Add Clean for Web and CLI. It removes shop files, local `.git`, snapshots,
  `version.json`, hidden distribution files and `robots.txt`; it preserves the
  active deployer, `.well-known/` and actual hosting configuration files. It
  does not follow symlinks, create a backup, inspect `config.php`, alter the
  database or touch external storage. Install is available after Clean.
- Improve spacing between the Reinstall and Clean confirmation labels and
  their input fields. Database migrations and extra `.git` diagnostics remain
  out of scope.

## v0.2.0 verification

- `php tests/deployer.php dist/oc.deployer.php`: PASS on PHP 8.2.37.
- `python3 tests/run.py` and `python3 -O tests/run.py`: PASS on PHP 8.2.37,
  including HTTP Clean removal of `robots.txt` and Install availability after
  Clean.
- `git diff --check`: PASS.
- Artifact SHA-256: `e18b6334272c48367dcc0e1762d21d9eb7a37c5e626b41416bdb64f3fc239286`.
- PHP 7.4 and newer PHP matrix versions were not tested for this release.

## v0.2.1 preparation verification

- `php tests/deployer.php dist/oc.deployer.php`: PASS on PHP 8.2.37.
- `python3 tests/run.py` and `python3 -O tests/run.py`: PASS on PHP 8.2.37,
  including HTTP Basic authentication configured with `OC_DEPLOYER_PASSWORD`.
- The tracked source, tests, documentation and rebuilt artifact contain no
  references to the retired environment-variable prefix.
- `git diff --check`: PASS. PHP 7.4 and newer PHP matrix versions were not run.
- Artifact SHA-256: `58adef252e9a5be161c07b985ac98ddab76f3fd5a555eb8ca98336852b19472a`.
- Published `v0.2.0` remains unchanged.

## Current model

- `oc.deployer` is a standalone PHP CLI and web deployer for OpenCart 3.x.
- GitHub branch `3.x` is only a source for Install and Update. A shop's local
  `.git` repository and tags are independent and are never pushed.
- Install overlays current source after a complete path-conflict preflight,
  includes `install/`, then initializes a local shop repository.
- Attach snapshots the actual existing shop under a user-supplied local tag.
  The tag does not need to exist on GitHub and Attach does not change shop files.
- Update creates a full automatic pre-update tag, overlays files from a shallow
  temporary clone of GitHub `3.x`, protects configuration and the active
  deployer, preserves files absent from the source, and does not recreate a
  removed `install/`.
- Reinstall first creates an automatic snapshot, then clears shop files and
  publishes current OpenCart source. It preserves `.git`, the active deployer,
  hidden root files and directories, and existing hosting service files.
  Failure recovery is available through the automatic snapshot and Restore.
- Backup force-adds all current shop files, including ignored paths, except
  the active deployer. If tracked, that file is removed from the Git index
  while remaining on disk. Existing snapshots are unchanged. Restore first
  creates a safety tag, then restores the selected tag. `backups` lists local
  user and automatic tags.
- Git records file contents, symlinks and executable status; it cannot record
  empty directories or ordinary permission bits. Database state is untouched.
- Install, Attach, Update, Backup, Restore and Reinstall share the private
  operation lock.
- The web interface detects an OpenCart installation from its `VERSION`
  definition, `system/startup.php` and `catalog/controller/common/home.php`.
  Reinstall requires typing `REINSTALL`, saves an automatic snapshot before
  clearing shop files, preserves local Git history, the active deployer and
  hosting files, and does not access the database.
- Shop status shows a collapsed `Show changes` block under the warning for
  local changes. It lists Git status and changed paths, including the previous
  path for renames, and escapes paths for HTML output. `A`, `M` and `D` use
  green, amber and red text; list markers are removed. The active deployer is
  excluded regardless of filename.
- In Backups & Restore, tags matching the clean current Git tree and exact
  `version.json` contents are marked `Current snapshot`; their Restore button
  and confirmation checkbox are disabled. Restore remains available when
  local changes or metadata differences exist.
- Install, Update and Reinstall atomically publish root `version.json` with
  OpenCart `VERSION`, `ocmod-space/opencart`, branch `3.x` and the full source
  commit SHA-1. OpenCart core version constants are unchanged.
- `version.json` is excluded from the shop Git index. Exact contents or
  absence are saved in a Git note with every local snapshot. Backup carries
  the current metadata; Restore recreates the selected snapshot's metadata or
  removes the file when restoring a snapshot from before it existed. Attach
  leaves source metadata unknown. A changed source SHA gets a local snapshot
  even when the source file tree is identical.
- Shop status compares `version.json` to `git ls-remote` with a five second
  timeout; checking performs no fetch or shop write.
- The web Update button and its confirmation checkbox are disabled only when
  Shop status is `PASS Up to date`. They remain enabled for `WARN Update
  available`, `Source revision unknown` and a temporary source check failure.
- Disabled buttons and inputs have reduced opacity and a not-allowed cursor.

## Verification

- Local change display: `python3 tests/run.py` passes on PHP 8.2.37, including
  a dirty-shop HTTP check for the collapsed block and HTML-escaped paths.
- Active deployer exclusion: `python3 tests/run.py` passes on PHP 8.2.37,
  verifying an arbitrarily named active file is hidden from changes and new
  snapshots, removed from the index while preserved on disk, and retained in
  its earlier tagged snapshot. The same run verifies A/M/D colors, list marker
  removal and singular warning grammar.
- Update control state: `python3 tests/run.py` verifies both the button and
  confirmation checkbox are disabled for `PASS Up to date`, and enabled for
  `WARN Update available`, `Source revision unknown` and an unreachable source.
- Current snapshot marking: `python3 tests/run.py` verifies exact Git-tree and
  `version.json` matching, disabled Restore controls for a current tag, and
  active Restore controls when metadata differs or local changes exist.

- `php tests/deployer.php dist/oc.deployer.php`: PASS on PHP 8.2.37. Disposable
  fixtures cover Install, Attach with a tag absent from GitHub, independent
  local history, Update overlay, automatic and user tags, Restore and reverse
  Restore, Reinstall with and without local Git, automatic Reinstall backup
  restoration, ignored files, configuration, modules, themes, images, removed
  `install/`, source path conflicts and operation locking.
- `python3 tests/run.py`: PASS on PHP 8.2.37, including an isolated HTTP flow
  through OpenCart detection, Install → Backup → Update → Restore → Reinstall,
  exact confirmation checks and hosting-file preservation.
- `python3 -O tests/run.py`: PASS on PHP 8.2.37 with the same workflow.
- Reinstall regressions: PASS for shops with and without local Git. The tests
  check exact confirmation, automatic snapshot restoration, local module and
  configuration recovery, and preservation of `.git`, the active deployer,
  `.well-known`, `.htaccess` and `robots.txt`.
- Source revision regressions: PASS for Install, Update, Restore, unknown
  Attach, a newer remote revision, and a missing source remote. Tests verify
  metadata fields, index exclusion, snapshot notes, Restore removal when the
  selected snapshot predates `version.json`, and recreation on the next
  Update. Source status checks leave HEAD and the Git index unchanged; Backup
  and Restore still pass when the source remote is unavailable.
- Version metadata tests: PASS for exact Install JSON, source commit SHA-1,
  non-tracked status, Backup snapshot metadata, Restore to an older snapshot
  without `version.json`, and Update after that Restore. A preflight-failed
  Update preserves existing metadata byte-for-byte.
- Full runner: `python3 tests/run.py` and `python3 -O tests/run.py` both PASS
  on PHP 8.2.37, including HTTP Install → Backup → Update → Restore and
  Reinstall. The Shop status source revision is separated from Git diagnostics
  by a line break for every source status. PHP syntax checks and the central
  vertical whitespace checker pass. Central PHP CS Fixer preview reports no
  changes, and `git diff --check` passes.
- Central standards checkout: `e4361b3`. PHP syntax, formatter preview,
  vertical whitespace checker and `git diff --check` all pass on the final
  source and artifact.
- The maintainer reports successful practical verification on real hosting.
  No database changes are part of the tool. PHP 7.4 and newer PHP matrix
  versions were not run in this environment.
- The single-page web interface detects OpenCart and local Git independently.
  It shows Install without OpenCart, Attach and Reinstall for OpenCart without
  Git, and Update, Backup, Restore and Reinstall for an OpenCart shop with Git.
  HTTP regressions verify each state and the transitions after operations. No
  tab navigation is rendered.
- The built artifact starts with an editable `PASSWORD` constant. HTTP Basic
  authentication uses `OC_DEPLOYER_PASSWORD` when set and otherwise the
  constant. An empty effective password allows access without a password.

## Artifact

- Build: `php tools/build.php`
- Path: `dist/oc.deployer.php`
- SHA-256: `58adef252e9a5be161c07b985ac98ddab76f3fd5a555eb8ca98336852b19472a`.

## v0.1.0 tag and artifact

- Public documentation is available in English (`README.md`) and Ukrainian
  (`README.uk.md`), with cross-links at the top of each file.
- `LICENSE` contains the GNU GPL version 3 text. The project is distributed
  under GPL-3.0-or-later.
- The maintainer reports successful practical verification on real hosting.
- The autonomous artifact is built at `dist/oc.deployer.php`; its SHA-256 is
  recorded above. The `main` branch and annotated `v0.1.0` tag were published;
  GitHub Release creation was blocked by the expired `gh` token.

## v0.1.1 release

- Includes the current local change list, active deployer exclusion, current
  Update and Restore controls, disabled-control styling, grammatical warning
  corrections and `CHANGELOG.md`.
- The maintainer reports successful practical verification on real hosting.
- Release commit: `ba417bcb17913239324ddaafbfceb5f3e2c61908`.
- The annotated `v0.1.1` tag and `main` were published. GitHub Release:
  https://github.com/ocmod-space/oc.deployer/releases/tag/v0.1.1
- Both release assets were downloaded and verified against the SHA-256 file.
