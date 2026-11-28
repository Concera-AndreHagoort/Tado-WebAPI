# Upgrade from 0.5.0-dev to 0.5.1-dev

No migration or configuration change. Back up as usual and use upgrade revision 12. Existing migrations 001–009 are unchanged. Select 0.5.1-dev; defer GitHub publication if acceptance is pending.

Open Advanced mode > Providers > select a connected provider > Visible homes. Toggle a home and confirm Saved, then return to Dashboard. All visible homes are still listed simultaneously. Verify persistence after sign-out and in a second browser. Hidden homes continue monitoring. Verify switching providers does not alter other preferences; shared homes use the same home ID. Non-admin users may manage personal visibility but cannot administer provider authorization.

First discovery through a second account now fetches a shared home if that account has never cached it. This can cost up to three extra cloud calls per shared home on initial discovery; subsequent duplicate refresh suppression remains. Live shared-home acceptance is pending. No Tado X or advanced quota/Retry-After support is added.

Rollback to 0.5.0 is schema compatible; do not roll back across the 0.5.0 database transition without recovery precautions.
