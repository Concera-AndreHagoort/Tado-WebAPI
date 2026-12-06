# Climate Gateway 0.5.15-dev — test report

Baseline: supplied v0.5.14 archive and revision 18. Includes both startup fixes confirmed on the user's Debian server in the previous iteration.

Passed in this build: PHP syntax for all PHP source/test files; all 15 top-level PHP test scripts; both JavaScript regression scripts; app.js syntax; Python service syntax; installer and revision 19 Bash syntax. Chromium/Playwright main-page tests passed dark and light desktop and dark mobile (simulated API). Dedicated HAP browser tests passed all three viewport/theme combinations, covering automatic discovery before creation, paired-device state, invalid PIN response, retry, account creation on success, and accessory reading. The screenshots contain simulated devices, not actual discovery results.

Not tested: live aiohomekit runtime, live discovery/pairing/read, real database transaction during HAP pair, production upgrade/rollback, firewall and network behavior. No local monitoring, inventory merging, physical HAP control or strategy selection. Discovery returns a snapshot after a short scan; not a stream. Local accounts use the Cloud provider schema and Cloud status remains distinct from HAP pairing. Pairing and database commit cannot be atomically combined if the database or credential storage fails after physical pairing. See upgrade notes.
