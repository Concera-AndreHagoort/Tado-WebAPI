# Validation — Climate Gateway 0.5.48-dev

Schema 22. Automated checks: 171 passed, 0 failed, 4 skipped. Counts are check invocations, not individual assertions.

## Skipped / acceptance limits

- Environment HTTP integration: PHP PDO SQLite unavailable
- Live MySQL/Percona integrations: Require separate empty disposable databases; never run automatically
- Physical devices and live deployment: Require explicit beta acceptance on the target server
- Browser fixtures: Not selected; run relevant fixtures with --ui or tools/test-ui

Detailed command output (including nested unittest skips): the full release archive `validation/results.json`. No live server deployment was performed.
