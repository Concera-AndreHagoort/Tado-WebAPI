# Climate Gateway 0.5.38-dev - validation

Based on v0.5.37-dev, verified SHA256 fe56d29d9f2e4275cd024ab313b7d24559f04b2b45ad3fc2f63915202a82e999. No database or launcher changes.

## Implemented

- Replaced all seven native JavaScript dialog call sites: topology creation, deletion, import and unassign-all; unused provider removal, bridge reconciliation and passkey removal.
- One application modal with existing global theme variables, input validation, icons, explicit confirmation labels, safe DOM text rendering, focus, Enter, Escape, cancellation and session-reset cleanup.
- Topology duplication now uses the same modal; floor room copying defaults on and device assignments default off. Failed topology writes also show a styled error while retaining inline status.
- Added a static regression check for native dialog calls in runtime scripts and inline script/handler code. The PWA install event's own prompt method is intentionally exempt (it is not Window.prompt). Existing WebAuthn/platform interfaces remain unchanged. The check is not a full JavaScript AST analyzer.

## Results

- All 27 PHP unit suites and six JavaScript fixture suites (including the new source policy check) passed.
- Real Chromium action dialog fixture passed in light and dark modes at 1280px and 390px. Covered all seven replacement paths, duplicate options, invalid input, Enter, Cancel, Escape, session reset, nested account dialog, and writes only after confirmation. A native browser dialog event fails the fixture.
- Physical topology browser fixture passed at desktop light and mobile dark widths with real PHP topology model; creation and duplication now use the themed dialog.
- Pointer drag and shared device popup fixtures passed in desktop light and dark. Dashboard collapse, account UI and provider budget fixtures passed.
- Screenshots of actual input dialog inspected in both themes.

## Limitations

Browser fixtures use synthetic data and mocked APIs, or the real PHP topology model in isolation. Real deployment, production provider calls, authenticator interaction and HAP communication were not tested. No GitHub push or production change performed. Earlier HAP pairing limitation remains unresolved.
