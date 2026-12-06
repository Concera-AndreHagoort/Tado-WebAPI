# Upgrade from 0.2.2-dev

Back up the database and configuration, extract alongside the old release, set permissions, run installer and migration checks and both PHP tests. No schema or configuration changes are required. Do not run setup. Switch the public symlink atomically and verify the authenticated health endpoint reports 0.2.3-dev. If PHP-FPM serves stale code, reload only when shared service impact is acceptable. Roll back by switching the symlink back and verifying the old backend version.

This is a formatting and documentation release. Existing API behavior is intended to remain unchanged. Live integration and browser regression tests are still required.
