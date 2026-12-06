# Climate Gateway 0.5.37-dev - validation

Based on the full v0.5.36-dev archive, verified SHA256 21a90c86b3ceb8c59dfe89d28926822e6f62779acedf6fc91ade8f46e4792b56. No database or launcher changes.

## Checks

- Removed the two CSS rules that generate vertical hierarchy guides (desktop rule and mobile position override). All other CSS is unchanged.
- All 27 PHP unit suites and five JavaScript fixture suites passed. PHP syntax checks of the versioned entry points and JavaScript syntax check passed.
- Real Chromium topology fixture passed at 1280px in light mode and 390px in dark mode, with an explicit computed pseudo-element assertion that no tree row has a vertical connector. Existing creation, duplication and assignment tests passed.
- Pointer drag, shared styling, paths and bridge-only floors passed in both desktop themes. Device popup and independent scroll pane regression checks passed.
- Dashboard collapse fixture passed at desktop light/dark and mobile dark sizes, using simulated storage.

## Limitations

Browser fixtures use synthetic provider data and a PHP topology model, not the live server. Real deployment, browser restart persistence and HAP communication were not tested. No GitHub push or production change performed. Earlier HAP pairing limitation remains unresolved.
