# Changelog

## 0.1.1 - 2026-12-23

- Display local shop changes in a collapsible list with colored `A`, `M` and
  `D` status markers; exclude the active deployer from status and snapshots.
- Disable Update when the shop source revision is current, while leaving it
  available when the source status is unknown or unavailable.
- Mark tags matching the current clean file tree and `version.json` metadata
  as `Current snapshot`, and disable their Restore controls.
- Style disabled controls with reduced opacity and a not-allowed cursor.
- Correct singular and plural wording in local change warnings.
