# Climate Gateway 0.5.8-dev validation

Baseline: SHA256-verified 0.5.7-dev archive. Existing flat entity projections already supplied home_id and home_name. This release adds the same fields at the common inventory projection layer, including nested zones/devices; no response shape or existing field is removed. Home IDs remain strings, and entity IDs are unchanged.

Passed: 12 standalone PHP regression scripts, 32 PHP syntax checks, both Node regression suites, JavaScript syntax and shell syntax checks. New tests cover duplicate room names in different homes, nested/flat metadata consistency, existing field and forecast preservation, distinct entity IDs and home filtering. CSS, JavaScript and migrations are byte-identical to the baseline; HTML changes are version strings only. No additional provider requests or database migration.

Limitations: live HTTP/MySQL/Tado integration and browser rendering not run for this additive backend-only release. No deployment or GitHub publication performed.
