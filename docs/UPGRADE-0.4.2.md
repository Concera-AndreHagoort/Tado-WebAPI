# Upgrade to 0.4.2-dev

From 0.4.1-dev, no new migration or configuration changes are required. Back up the database and use the normal upgrade utility. Run `./migrate.sh --check` before activation. Migration 008 must already be present.

Audit entries now use a compact date/time, change and originator summary. Expand an entry to see full attribution, evidence and before/after data. The same renderer is used in room and device popups. Actor email is resolved from the current tenant user record; deleted users fall back to their recorded ID. This is not a historical email snapshot. Unknown external actors remain unknown. The API adds nullable `actor_name` without removing existing fields.
