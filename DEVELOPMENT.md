# Development and release workflow

## Source and dependencies

Use a normal Git checkout (`dev`) or extract a verified prior release. Both the existing flat Git source and the `application/` ZIP layout are supported. Python 3 (standard library), PHP CLI, Node.js and Bash are needed for the default tests. Browser tests additionally require Playwright and Chromium (set `CLIMATE_CHROMIUM_BIN` where supported by fixtures). The optional environment HTTP fixture needs PDO SQLite; live migration tests need separate empty disposable MySQL databases and are never run automatically. Keep runtime dependencies out of the release tooling.

## Commands

- `./tools/test [--report /tmp/results.json]`: PHP syntax and unit tests, JavaScript syntax/fixtures, shell and Python syntax, local HAP/P1 fixtures, deployment, launcher and workflow suites. Fails on a failed check; logs command output in the optional report. It never deploys, contacts physical devices or runs live DB integrations.
- `./tools/test-ui browser_device_tiles browser_topology`: targeted browser fixtures. `all` selects all. Add `--screenshots /tmp/screenshots` to retain images, otherwise screenshots are temporary. Add `--report /tmp/ui.json` for results.
- `./tools/release VERSION [--output DIRECTORY] [--ui browser_device_tiles ...] [--baseline-archive PREVIOUS.zip]`: stage allowlisted source into a temporary directory, synchronize version mirrors and schema count from `release.json`, require the changelog heading `# vVERSION`, run non-live checks and requested UI checks, generate `VALIDATION.md` and `validation/results.json`, create and validate a full deployable ZIP and SHA256. Only after success update the manifest and runtime version mirrors in the working source. Refuses an existing release file or a version downgrade. No deployment, Git commit or push. Use `--baseline-archive` only for a verified archive baseline. The output folder defaults to `../releases`.
- `./tools/validate ARCHIVE.zip`: verify checksum, launcher-safe extraction, manifest/filename, package requirements, migration sequence, version mirrors and test-report presence. It uses trusted local tools; it does not execute code from the candidate archive or deploy anything.

The default test summary counts command invocations, not individual assertions. Nested unittest counts/skips remain in the JSON report. Browser screenshots are only retained on request; actual product acceptance is separate from simulated fixtures.

## Release checklist

1. Implement and review the change. Add or update relevant regression tests. Follow `AGENTS.md`.
2. Add one concise entry to `application/docs/CHANGELOG.md` (flat Git: `docs/CHANGELOG.md`). Update stable docs only for changed behavior. Record unfinished work in the existing `ROADMAP.md`.
3. Run `tools/release` with affected browser fixtures if UI changed. For security, data or schema changes, perform the necessary additional isolated tests, and record remaining acceptance explicitly.
4. Commit the source and generated version mirrors to Git through the normal workflow. Keep archive output outside the checkout; deploy beta using the existing launcher. Do not promote production until beta acceptance.

## Compatibility

The existing package protocol, schema and deployment hooks remain authoritative. `release.json` is the canonical version; only the app HTML/footer/cache busting, health API, migration check output and public installation manual contain generated full-version mirrors. Image cache revision is intentionally independent; change it only when artwork changes. Keep historical release documentation unmodified. `START-HERE.md`, `START-FRESH.md`, application README and stable technical guides are retained for existing tooling and links, without new per-version duplicate guides. The generated validation summary is the sole current report.

The bundled launcher 1.2.1 extends the optional Git publication allowlist to include the root build tools and rules. Existing installed 1.2.0 can deploy the archive normally, but will not publish those new root paths. For future Git publication, explicitly install the bundled launcher once using the existing protected `--install-command` workflow, or commit the new root paths manually. No remote access is needed for local release builds. The existing flattened Git layout remains supported.
