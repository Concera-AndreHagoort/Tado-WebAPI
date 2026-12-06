# Validation — Climate Gateway 0.5.47.2-dev

Schema 21. Automated checks: 167 passed, 0 failed, 3 skipped. Counts are check invocations, not individual assertions.

## Skipped / acceptance limits

- Environment HTTP integration: PHP PDO SQLite unavailable
- Live MySQL/Percona integrations: Require separate empty disposable databases; never run automatically
- Physical devices and live deployment: Require explicit beta acceptance on the target server

Detailed command output (including nested unittest skips): the full release archive `validation/results.json`. No live server deployment was performed.
