# oc.deployer specification

Status: A standalone PHP CLI and temporary browser tool for installing and
updating the customized OpenCart 3.x distribution, with independent local Git
history for each shop. Database state is outside its scope.

Project: `oc.deployer`.

## Runtime and local state

- PHP 7.4+, Git, `proc_open` and JSON are required.
- One self-contained PHP artifact is built from `src/` and may have any name.
- The shop's `.git` repository is local history only. It has no required remote
  or shared commit history with GitHub. The deployer never pushes.
- A private external state directory holds a shared lock and temporary source
  checkouts. `OC_DEPLOYER_STATE_DIR` optionally selects an absolute path.
- Web requests require HTTPS. The built `PASSWORD` constant optionally enables
  HTTP Basic authentication; `OC_UPDATER_PASSWORD` overrides it, with
  `OC_DEPLOYER_PASSWORD` retained as a compatibility override. Mutations use
  POST, same-site CSRF protection and explicit confirmation.

## Operations

- `status` reports whether a local shop snapshot exists and whether files have
  changed since its last local commit. The active deployer file is excluded
  from this check regardless of its filename.
- `install` downloads branch `3.x` from the configured OpenCart GitHub source,
  checks every source path before writing, and installs into the current
  directory. Existing unrelated files, the active deployer and store config
  are preserved. It includes `install/`, then initializes a local shop Git
  repository without an origin remote.
- `attach <tag>` initializes local Git in a shop that lacks `.git`, force-adds
  its complete file state and creates a local user-named tag. It does not
  require that tag or commit to exist on GitHub and does not edit shop files.
- `update` creates an automatic local tag of the complete current state,
  downloads the current GitHub `3.x` tree into private temporary storage, then
  overlays its files onto the shop. Matching source paths are replaced;
  configuration and active deployer paths are protected; unrelated files not
  present in the source are retained. Files removed from the source are
  deleted only when the previous source commit is known, the path belonged to
  that source tree, and the current regular file bytes exactly match the old
  source blob. Locally changed obsolete files are kept and reported. If the
  previous source commit cannot be verified, no obsolete files are deleted.
  A missing `install/` is not recreated. No fast-forward or common history is
  required.
- `backup <tag>` force-adds all files, including ignored files, commits any
  pending changes except the active deployer, removes that file from the Git
  index if already tracked, and creates the requested local tag. The file
  remains on disk and existing tags are never overwritten. Earlier snapshots
  are unchanged.
- `backups` lists local user and automatic tags.
- In the web Backups & Restore list, tags whose Git tree and saved
  `version.json` contents match the clean current shop state are marked
  `Current snapshot`; their Restore button and confirmation checkbox are
  disabled. Local changes or different metadata keep Restore available.
- `restore <tag>` creates an automatic safety tag, checks out the selected
  tagged file tree on the current local branch and commits the restored state.
  It does not change any remote repository. The active deployer remains
  available. Source revision metadata is read from the selected snapshot and
  carried onto the restored state.
- `clean --confirm` permanently removes the shop file tree, local `.git`
  repository, snapshots and `version.json`. It keeps the active deployer and
  hosting files preserved by Reinstall, creates no backup, and does not access
  the database or read `config.php` or `DIR_STORAGE`. Recursive deletion is
  limited to the shop root and does not follow symlinks. It removes hidden
  distribution files and directories, preserves `.well-known/` and actual
  hosting configuration files, and removes `robots.txt` with the shop files.
  The web operation requires typing `CLEAN`.
- After successful Install, Update and Reinstall, `version.json` in the shop
  root records the OpenCart `VERSION`, source repository, source branch and the
  full SHA-1 of the deployed source commit. The deployer writes it through a
  same-directory temporary file and atomic rename. It does not modify the
  `VERSION` constant in OpenCart files.
- `version.json` is excluded from the local shop Git index. Each shop snapshot
  stores the exact metadata contents, or their absence, in a Git note attached
  to its local commit. Backup carries the current metadata; Restore restores
  the metadata for the selected snapshot, removing `version.json` when that
  snapshot predates it. Attach leaves source metadata unknown. A changed
  source SHA receives its own local snapshot even when OpenCart files are
  identical.
- When the web page opens, Shop status compares the source SHA in
  `version.json` with the SHA returned by `git ls-remote` for `refs/heads/3.x`.
  The check has a five
  second timeout, performs no fetch or shop write, and reports `PASS Up to
  date`, `WARN Update available`, `Source revision unknown` or `Unable to check
  for updates`. A failed remote check does not fail local Backup or Restore.
  The web Update button and confirmation checkbox are disabled only for `PASS
  Up to date`; they remain enabled for all other statuses so the operator can
  retry when the source is unavailable.
- The web interface detects OpenCart only when `index.php` defines `VERSION`
  and both `system/startup.php` and `catalog/controller/common/home.php` are
  regular files. Without OpenCart it shows Install; without local Git it shows
  Attach and Reinstall; with local Git it shows Update, Backup, Restore and
  Reinstall.
- When local file changes are detected, the web interface shows a collapsed
  `Show changes` block beneath the warning, listing each changed path and its
  Git status. Renames include the previous path. Displayed paths are HTML
  escaped. Added, modified and deleted statuses use green, amber and red text,
  respectively, and the list has no markers.
- Web Reinstall requires typing `REINSTALL`. It first saves a complete local
  Git snapshot, then removes the current shop file tree and installs the
  current source. It preserves `.git` and its tags, the active deployer, root
  hidden files and directories, plus existing `robots.txt`, `php.ini`,
  `user.ini` and `web.config`. The saved snapshot can restore the prior file
  state. The operation does not access or modify the database.
- The web interface shows a separate red Clean installation section after
  Reinstall. Clean requires the exact confirmation `CLEAN`. After successful
  Clean, the interface offers Install.
- Git tracks files, symlinks and executable status; it does not track empty
  directories or ordinary permission bits.
- When both shop configuration files define `DIR_STORAGE`, Install, Update and
  Reinstall publish source files under `system/storage/` to that configured
  directory. The frontend and admin storage paths must resolve to the same
  existing absolute real directory. The admin config path is derived from
  `DIR_APPLICATION`, so renamed admin directories are supported. Storage is
  never moved and unrelated storage data is never cleared. Existing files are
  preserved on Install; corresponding source files are updated on Update and
  Reinstall.
- Local snapshots include the contents or absence of external storage files
  managed by the deployer. Backup captures those files, and Restore restores
  them only when the configured storage root matches the snapshot. Storage
  files and user data outside that managed source path set are not copied,
  moved or removed.

All mutations share an exclusive lock. Local history, tags and shop contents
remain inside the shop's `.git` repository. The external private state path is
not a backup store and can be cleared after an operation finishes.

## Commands

```sh
php oc.deployer.php status
php oc.deployer.php install
php oc.deployer.php attach installed-3.0.3.8
php oc.deployer.php update
php oc.deployer.php clean --confirm
php oc.deployer.php backup before-update
php oc.deployer.php backups
php oc.deployer.php restore before-update
```

## Safety boundaries

Install and Update preflight source path conflicts and never recursively clear
shop directories. Update overwrites corresponding OpenCart source files after
creating its recovery tag, while retaining protected configuration, the active
deployer, unrelated files and a removed `install/`. Restore intentionally
replaces the tracked file state with the selected tag after first recording
the current state. No database files or tables are read or modified.
