# 0.5.12-dev test report

Baseline: distributed 0.5.11-dev archive. PHP CLI 8.4.24.

- 35 PHP files passed syntax validation; 14 PHP test scripts passed (including new ProviderHealth cases: quota, known 429, UTC rollover, stale, authorization failure, retry time, tenant/account isolation).
- Both JavaScript regression scripts passed, including request policy, forecasts/temperature controls and home visibility. Application JS syntax passed.
- Main-page Chromium fixture passed dark desktop, light desktop, and dark mobile; provider add, rename, reauthorization, cancel/confirm disconnect, budget warning, disabled refresh, and unaffected healthy account were exercised with simulated API responses.
- Existing room popup browser fixture passed all five tabs on dark desktop, light desktop, dark mobile.
- Separate HTTP-based audit browser fixture was attempted but Chromium rejected the local test URL with ERR_BLOCKED_BY_ADMINISTRATOR. Audit PHP/JS and main-page audit fixture passed; this specific browser test is not verified.
- Install and migration shell syntax passed. No database migration added.

Not tested: real Tado OAuth authorization, deployed PHP-FPM state directory access, actual Percona database integration, PHP 8.2 runtime, production upgrade on the user's server. No GitHub publication performed. The state directory is optional; legacy quota exhaustion cannot be retrospectively classified as HTTP 429. Existing UI theme and room popups retained. Test fixture screenshots are synthetic.
