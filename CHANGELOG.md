# Changelog

## 0.2.1 - 2026-12-25

- Remove the legacy `OC_UPDATER_PASSWORD` alias. Use `OC_DEPLOYER_PASSWORD`
  as the sole environment override for HTTP Basic authentication, falling back
  to the built `PASSWORD` constant when the variable is unset.

## 0.2.0 - 2026-12-25

- Publish OpenCart `system/storage/` source files to the configured external
  `DIR_STORAGE`, including when the admin directory has been renamed. Include
  deployer-managed external storage files in Backup and Restore without
  moving storage or clearing unrelated user data.
- Remove obsolete core files only when the previous source commit is available
  and the local regular file still matches its old source blob. Keep and
  report locally modified obsolete files; skip automatic removal when the
  previous source commit cannot be verified.
- Create missing internal `system/storage/` directories during a clean Install
  so the complete source storage tree, including `session/`, is published.
- Add Clean installation for permanent shop and local Git snapshot removal,
  preserving the active deployer and hosting files while leaving the database
  and external storage untouched. Clean does not inspect `config.php` or
  resolve `DIR_STORAGE`, so it also works on incomplete installations. Remove
  distribution hidden files, keep `.well-known/` and actual hosting files,
  and remove `robots.txt` from the cleaned shop.
- Add the `clean --confirm` CLI operation and a separately confirmed Web
  Clean operation. Improve spacing between the destructive operation labels
  and their confirmation input fields.

## 0.1.1 - 2026-12-23

- Display local shop changes in a collapsible list with colored `A`, `M` and
  `D` status markers; exclude the active deployer from status and snapshots.
- Disable Update when the shop source revision is current, while leaving it
  available when the source status is unknown or unavailable.
- Mark tags matching the current clean file tree and `version.json` metadata
  as `Current snapshot`, and disable their Restore controls.
- Style disabled controls with reduced opacity and a not-allowed cursor.
- Correct singular and plural wording in local change warnings.
