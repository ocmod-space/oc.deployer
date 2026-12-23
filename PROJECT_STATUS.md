# Project status

Updated: 2026-12-23

Release target: `oc.deployer` v0.1.0.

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
- Backup force-adds all current shop files, including ignored paths, and tags
  the local snapshot. Restore first creates a safety tag, then restores the
  selected tag. `backups` lists local user and automatic tags.
- Git records file contents, symlinks and executable status; it cannot record
  empty directories or ordinary permission bits. Database state is untouched.
- Install, Attach, Update, Backup, Restore and Reinstall share the private
  operation lock.
- The web interface detects an OpenCart installation from its `VERSION`
  definition, `system/startup.php` and `catalog/controller/common/home.php`.
  Reinstall requires typing `REINSTALL`, saves an automatic snapshot before
  clearing shop files, preserves local Git history, the active deployer and
  hosting files, and does not access the database.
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

## Verification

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
  authentication uses `OC_UPDATER_PASSWORD` when set, then the legacy
  `OC_DEPLOYER_PASSWORD` override, and otherwise the constant. An empty
  effective password allows access without a password.

## Artifact

- Build: `php tools/build.php`
- Path: `dist/oc.deployer.php`
- SHA-256: `6d626bc24f3ce90cc0742f7323f2005acbf56242487ef883f3f96a3307ef8d72`.

## v0.1.0 release

- Public documentation is available in English (`README.md`) and Ukrainian
  (`README.uk.md`), with cross-links at the top of each file.
- `LICENSE` contains the GNU GPL version 3 text. The project is distributed
  under GPL-3.0-or-later.
- The maintainer reports successful practical verification on real hosting.
- The autonomous artifact is built at `dist/oc.deployer.php`; its SHA-256 is
  recorded above. GitHub publication is deferred as requested.
