# Climate Gateway

Provider-independent climate and energy monitoring. The current version and schema are in `release.json`.

## Normal upgrade (beta)

Copy the complete ZIP and matching `.sha256` file into your configured source directory, then run:

```bash
sha256sum -c climate-gateway-v<VERSION>.zip.sha256
climate-control-upgrade --auto
```

Replace `<VERSION>` with the release version. Production is upgraded only with an explicit target and version after beta acceptance. Never use the historical fresh-start procedure for an ordinary upgrade. Normal upgrades retain databases, users, configuration, tokens, pairing keys, topology and history.

## Development and release

Use the Git repository as the source of truth when available. Run from the repository root or an extracted full release:

```bash
./tools/test
./tools/test-ui browser_device_tiles
./tools/release 0.5.45-dev --output ../releases
./tools/validate ../releases/climate-gateway-v0.5.45-dev.zip
```

Add a changelog entry before building a new version. See `AGENTS.md` and `DEVELOPMENT.md` for the permanent rules and workflow. The release includes the generated test report; do not treat simulated tests as real hardware acceptance.

## Documentation

The main changelog, roadmap and stable technical guides are in `application/docs/` in a full ZIP, or `docs/` in the existing flat Git checkout. See `INSTALL.md` for provider configuration and recovery, `API_GUIDE.md` for the API, and `MEASUREMENTS.md` / `TOPOLOGY.md` for the data model. Older version-specific guides remain historical references; they are not updated on every release.
