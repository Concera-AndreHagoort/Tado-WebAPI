# 0.5.16-dev test report

- PHP syntax checks: passed.
- All 15 top-level PHP test suites: passed.
- Both JavaScript regression suites: passed.
- Python syntax: passed.
- Simulated browser HAP and main page scenarios: passed in dark desktop, light desktop and dark mobile.
- MySQL integration: not run; disposable DSN required.
- Live HAP and upgrade: not tested in this environment.
- No scheduled HAP monitoring, hybrid merging, or room mapping implemented.
- Existing valid pairings preserved; credentials never saved by earlier release cannot be recreated from mDNS.
