English | [Українська](README.uk.md)

# oc.deployer

Install, update and restore OpenCart files with Git. `oc.deployer` is a
standalone PHP tool for an OpenCart 3.x shop. It manages shop files
only and does not modify the database.

## Requirements

- PHP 7.4 or newer with `proc_open` and JSON enabled.
- Git available to PHP.
- HTTPS for browser use.

## Download and start

Download `oc.deployer.php` from the [latest GitHub release](https://github.com/ocmod-space/oc.deployer/releases/latest). Upload it to the site document root. You can rename the file before upload.

To use the web interface, open the URL of the uploaded file over HTTPS. To
use the command line, change to the site document root and run:

```sh
php oc.deployer.php --help
php oc.deployer.php status
```

Remove the deployer file from the server after use.

## Operations

- **Install** downloads the current `3.x` source and installs OpenCart into
  the directory containing the `oc.deployer` file. Existing unrelated hosting
  files are preserved. File path conflicts are reported before installation.
- **Attach** records an existing OpenCart shop as a local Git snapshot under
  a tag you choose. It does not change shop files; a matching GitHub tag is
  not required.
- **Update** saves an automatic recovery snapshot and updates shop files from
  branch `3.x` in the GitHub source repository. Configuration and the
  `oc.deployer` file are protected. Files absent from the source remain unless
  they belonged to the previous source revision and still match its exact
  contents; unchanged obsolete core files are then removed. Locally changed
  obsolete files are kept and reported. If the previous source commit cannot
  be verified, no files are removed. Files at matching OpenCart source paths
  are updated, so local core edits at those paths are replaced. The web
  Update controls are disabled when the saved source revision is current and
  stay available when the status is unknown or the source cannot be checked.
- **Backup** saves the current shop files under a local tag. This includes
  modules, extensions, themes, images, configuration and ignored files, except
  the active deployer file.
- **Restore** restores files from a selected local tag and first saves the
  current state as an automatic backup snapshot. The Backups & Restore list
  marks tags that match the clean current file tree and `version.json` metadata
  as `Current snapshot`; their Restore controls are disabled. Restore remains
  available when local changes exist.
- **Reinstall** is available in the web interface. It first creates a local
  recovery snapshot, then reinstalls current OpenCart files. It requires the
  exact confirmation `REINSTALL` and preserves local Git history, the
  `oc.deployer` file and hosting files described by the tool.
- **Clean installation** permanently removes shop files, local `.git` history,
  snapshots and `version.json`. It creates no backup, preserves the active
  deployer and hosting files kept by Reinstall, does not follow symlinks, and
  removes hidden distribution files such as `.github/`, `.gitignore`,
  `.htaccess.txt`, `.php-cs-fixer.dist.php` and `.user.ini.txt`. It preserves
  `.well-known/` and actual hosting configuration files. A standard OpenCart
  `robots.txt` is removed with the shop files.
  The database and external `DIR_STORAGE` remain untouched. In the web
  interface it appears as a separate red section after Reinstall and requires
  typing `CLEAN`. Install is available after cleaning.

Web controls expose operations appropriate to the detected shop state.
Mutating operations require explicit confirmation. Concurrent operations are
blocked by a shared lock.

For an attached shop, Shop status has a collapsed list of local changes with
colored `A`, `M` and `D` markers. The active deployer file is excluded from
this list.

### CLI commands

```sh
php oc.deployer.php install
php oc.deployer.php attach my-shop-baseline
php oc.deployer.php update
php oc.deployer.php clean --confirm
php oc.deployer.php backup before-update
php oc.deployer.php backups
php oc.deployer.php restore before-update
```

`status` reports the local Git shop state. Reinstall is currently a web
operation.

## Access and local state

The web interface requires HTTPS. Set a password by editing the `PASSWORD`
constant near the top of the downloaded PHP file. `OC_UPDATER_PASSWORD`
overrides that value when set; the older `OC_DEPLOYER_PASSWORD` variable is
also accepted. An empty password permits access without authentication, so
set a password before exposing the file on a shared host.

The deployer creates a private state directory outside the site document root.
Set `OC_DEPLOYER_STATE_DIR` to an absolute, private, writable
path if the automatic location is unavailable. The shop's `.git` directory
contains its local snapshots; those snapshots are not pushed to GitHub.

Update replaces files at matching source repository paths but retains
unrelated files, including third-party modules and extensions that use their own paths.
Backups and Restore cover the complete file state saved at each snapshot.
Keep the shop's local Git repository private because it may contain
configuration and user data.

When `config.php` and the configured admin `config.php` define the same
absolute `DIR_STORAGE`, files supplied by the source under `system/storage/`
are published into that actual storage directory. The admin config path is
read from `DIR_APPLICATION`, including renamed admin directories. Storage is
not moved and unrelated files or user data there are not cleared. External
storage files managed by the deployer are included in Backup and Restore;
Restore requires the configured storage root to match the snapshot.

## Source version and update availability

After Install, Update or Reinstall, `version.json` records the OpenCart
version, source repository, branch and full source commit SHA-1. The deployer
does not modify OpenCart's `VERSION` constant or track `version.json` in the
shop Git index. Backup stores the `version.json` metadata, and Restore restores
it according to the selected snapshot, including removing the file when
restoring a snapshot created before it existed.

Shop status compares the saved source SHA with the current `3.x` SHA from
GitHub. This check uses `git ls-remote`, has a five-second timeout and does
not download OpenCart files or change shop files. If GitHub is unavailable,
local Backup and Restore remain available.

## License and project

The software is licensed under GPL-3.0-or-later.

Copyright © 2026 [ocmod.space](https://ocmod.space). See the
[project license](https://github.com/ocmod-space/oc.deployer/blob/main/LICENSE)
and the [oc.deployer repository](https://github.com/ocmod-space/oc.deployer).
