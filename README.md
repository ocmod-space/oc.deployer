# oc.deployer

Install, update and rollback OpenCart with Git.

Upload the standalone `dist/oc.deployer.php` to an OpenCart document root, use the
browser interface or CLI, then remove the deployer file. It works under any PHP
filename. It updates code only; it does not touch the database.

## Browser use

1. Copy `dist/oc.deployer.php` to the shop document root. Rename it to a random name
   if the hosting provider allows that.
2. Open that URL over HTTPS. Set `OC_DEPLOYER_PASSWORD` in the PHP environment
   to require HTTP Basic authentication. This setting is optional; without it,
   anyone who knows the URL can use the deployer.
3. Use Status or Check first. Check accepts an optional branch, tag or commit.
4. Confirm Install, Update or Rollback in its form. Install adds the approved
   OpenCart `3.x` files to the current directory and keeps the deployer's
   filename. Hosting files outside the OpenCart tree remain untouched. If an
   existing path conflicts with an OpenCart file or directory, the operation
   names that path and stops before publishing files. If an OpenCart Git
   repository is already present, use Update instead.
5. Remove the deployer file when finished.

The interface uses the same Git services as CLI. Mutations require POST, a
same-site CSRF token and an explicit checkbox. It does not use PHP sessions.
Configure the web server to deny access to `.git` and private maintenance
files. Keep the deployer temporary and do not leave it available to shop
visitors.

## CLI use

```sh
php oc.deployer.php status
php oc.deployer.php check
php oc.deployer.php check --target 3.x
php oc.deployer.php install
php oc.deployer.php update
php oc.deployer.php backups
php oc.deployer.php rollback <backup-id>
```

`install` reuses the current directory and preserves unrelated existing files
and directories. It refuses to overwrite an existing path required by the
OpenCart tree and reports the conflicting path. If an OpenCart Git checkout is
already present, use `update`. The deployer creates private state
outside the document root, normally beside its parent directory. If that path
is not writable, set `OC_DEPLOYER_STATE_DIR` to an absolute private writable
directory. The deployer can fall back to the system temporary directory; the
host may clear that directory, so use the override when backups must persist.
State includes the operation lock, update journal and Git bundles; its
permissions must exclude group and other users.

`update` requires a clean tracked worktree and a fast-forward target. Tracked
local changes must be committed or handled by the operator first. Untracked and
ignored modules, extensions, themes, images and configuration are preserved;
an actual target path collision blocks the operation. A verified Git bundle is
created before publication.

`backups` lists verified code bundles. `rollback` creates a safety bundle and
restores the selected commit on the current branch without pushing or changing
remote history. It does not modify the database. Neither operation removes
user files; collisions stop before publication.

An interrupted update or rollback leaves a `started` operation record and
blocks later mutations. Recovery is manual: inspect the record, verify and use
its bundle, check the shop and user files, then clear the record. Do not use
`git reset --hard` or `git clean`.

## Development

Build the single-file artifact and run the disposable Git tests:

```sh
php tools/build.php
php dist/oc.deployer.php --help
python3 tests/run.py
python3 -O tests/run.py
```

The suite uses local Git repositories and a loopback PHP server. It does not
modify an installed shop or database. Check `PROJECT_STATUS.md` for the latest
tested runtimes and remaining limitations.
