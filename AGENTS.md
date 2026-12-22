# oc.deployer — agent instructions

## Before starting

1. Read [SPEC.md](SPEC.md) and [PROJECT_STATUS.md](PROJECT_STATUS.md).
2. Consult the current [central agent instructions](https://github.com/aeternull/standards/blob/main/AGENTS.md), [common standards](https://github.com/aeternull/standards/tree/main/common) and applicable PHP standards below before changing PHP code.
3. Inspect the actual repository, branch, status and any user changes. If central standards are inaccessible, report that rather than inventing their contents.
4. Propose a small implementation plan for the next stage and wait for approval. Do not start a later stage, commit, push or release without explicit approval for that action.

## Project boundaries

- Develop a new deployer, not a rewrite of the OpenCart core or a continuation of the old update3.php script.
- First target: the ocmod-space OpenCart 3.x distribution, with original OpenCart 3.x as a later compatibility target.
- Keep PHP 7.4 compatibility in the deployer itself; newer PHP versions must also be tested. The managed application's minimum PHP version is separate.
- Keep CLI and web execution on the same core service layer. Build a single deployable `dist/oc.deployer.php` from modular sources; the file may be renamed by its operator.
- Do not require runtime Composer or SSH access for the web workflow.
- Treat production databases, deployments, credentials and Git history as protected. Use isolated fixtures for development and test data. Never modify a live site without explicit scope and approval.
- Never silently delete local or untracked data, overwrite credentials or bypass safeguards. Do not add a generic shell execution UI.

## Code style

Use English for code, comments, CLI/UI strings, documentation and commit messages. Ukrainian is suitable for discussion with the maintainer.

The standalone deployer uses the [general PHP profile](https://github.com/aeternull/standards/blob/main/php/README.md), including its [coding standards](https://github.com/aeternull/standards/blob/main/php/coding.md), [formatting standards](https://github.com/aeternull/standards/blob/main/php/formatting.md) and [PHP CS Fixer configuration](https://github.com/aeternull/standards/blob/main/php/php-cs-fixer.php).

Consult the [OpenCart coding standards](https://github.com/aeternull/standards/blob/main/php/opencart/coding.md) for framework-specific requirements. The [OpenCart formatter profile](https://github.com/aeternull/standards/blob/main/php/opencart/php-cs-fixer.php) applies to core and extension source files. Preserve conditional-compilation markers and extension build directives such as `#--`.

## Verification and handover

- Add tests for changed behavior, especially failure paths, concurrency, Git state and data preservation.
- Report actual executed checks and results; distinguish static review, simulated tests and real integration tests.
- Update PROJECT_STATUS.md with completed work, decisions, open issues and next action.
- Do not treat generated artifacts as verified merely because the build succeeded. Test the final single-file artifact.
- If a requirement is ambiguous or conflicts with another requirement, stop and ask. Keep SPEC.md as the source of approved functionality; update it only after agreement.
