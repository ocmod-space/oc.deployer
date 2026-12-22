# oc.deployer specification

Status: A standalone PHP CLI and temporary browser deployer for the customized
OpenCart 3.x distribution. It installs, updates and rolls back code with Git;
it does not modify a database.

Project: `oc.deployer`.

Description: Install, update and rollback OpenCart with Git.

## Purpose

Upload one PHP file to an OpenCart document root, use it to inspect or change
code, then remove it. The file may have any name. The deployer is for an
administrator's temporary use, not a public shop feature.

## Runtime and state

- PHP 7.4 or newer, Git, `proc_open`, JSON and writable private storage are
  required for Git operations.
- The distribution is one self-contained PHP artifact built from `src/`.
- No external PHP configuration file or runtime package is required.
- The deployer creates a private state directory outside the shop and HTTP
  document root. Prefer the document root's parent; use a private temporary
  location if needed. Temporary storage can be cleared by the host. The
  `OC_DEPLOYER_STATE_DIR` environment variable optionally selects an absolute
  private directory for hosts with different filesystem permissions.
- State directories with group or other permissions are rejected. The state
  directory holds the exclusive operation lock, operation record and verified
  Git bundles.
- Web requests require HTTPS. If `OC_DEPLOYER_PASSWORD` is set in the PHP
  environment, HTTP Basic authentication is required. Without it, the temporary
  deployer URL is accessible to anyone who can reach it. Use a hard-to-guess
  filename, restrict the URL when possible and remove the file after use.
- Browser mutations use POST, a same-site double-submit CSRF token and an
  explicit confirmation checkbox. No PHP sessions are used.
- The deployer and Git metadata must not be made publicly readable by server
  aliases. Configure the web server to deny `.git` and other private paths.

## Operations

The same production services are used by CLI and browser entry points.

- `status` and `check` inspect the current Git branch, commit, upstream, work
  tree and target path conflicts. Check accepts an optional branch, tag or
  commit.
- `install` installs OpenCart branch `3.x` into the deployer's current
  directory, even when hosting files already exist there. It preserves the
  deployer's deployed filename and leaves unrelated files and directories
  untouched. Before publication it reports any exact file or directory path
  that conflicts with the OpenCart tree. If an OpenCart Git repository already
  exists there, install directs the operator to `update`.
- `update` fetches the configured upstream and applies a fast-forward only.
  It rejects tracked local modifications, divergence, unfinished Git work and
  conflicts with untracked or ignored files. Before publication it creates and
  verifies a Git bundle of the current committed refs.
- `backups` lists verified Git bundles held in private state.
- `rollback <backup-id>` restores the selected bundle on the current branch and
  creates a safety bundle first. It preserves current user files and refuses
  path collisions. It does not push or change remote history.
- Install, update and rollback affect code only. Database state is never
  inspected or changed.

## Safety and interruption

The deployer does not use `git reset --hard` or `git clean`. Local tracked edits
must be committed or otherwise handled by the operator before update or
rollback. Untracked and ignored modules, extensions, themes, images and
configuration remain in place unless a target collides with their path; a
collision stops the operation before publication.

An exclusive lock prevents concurrent mutations from CLI and web requests. A
private operation record is marked `started` before update or rollback and
`completed` only after verifying the result. If interrupted, later mutations
stop. Inspect the record and restore from its verified bundle manually; do not
clear the record until the shop's code and user files have been checked. The
deployer does not automatically recover.

## Commands

```sh
php oc.deployer.php status
php oc.deployer.php check
php oc.deployer.php check --target 3.x
php oc.deployer.php install
php oc.deployer.php update
php oc.deployer.php backups
php oc.deployer.php rollback <backup-id>
```

## Verification limits

The first supported source is `ocmod-space/opencart` branch `3.x`. The deployer
does not run database migrations, merge local changes, force updates or update
itself. Verify a built artifact on the target hosting environment before using
it on a shop.
