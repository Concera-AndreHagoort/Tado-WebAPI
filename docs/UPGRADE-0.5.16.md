# 0.5.16-dev — compact providers and HAP readout

Use existing upgrade revision 19. No schema migration is required from 0.5.15. An active HAP service is restarted automatically by the upgrade utility. `--with-hap` can reinstall/repair the optional service if necessary.

Important: v0.5.15 may have completed physical pairing without saving its controller alias or credentials. Before upgrading, keep the original pairing file private and inspect only the count of saved entries, not the contents. If credentials are missing, the bridge cannot be recovered from its advertised HAP ID. Do not reset a bridge indiscriminately. Existing valid saved aliases are loaded unchanged.

Provider cards are collapsed initially; click the header to expand. Expansion survives normal refreshes. Locally paired providers are identified by persisted tenant/account aliases; cloud settings are hidden for HAP-only providers. A paired bridge without a known alias is distinguished from a bridge paired to another managed provider. Pairing is not proof of live operation.

Open Manage > Local communication > Read accessories. Fresh supported characteristics are explicitly requested, and shown as measurement cards with an optional normalized JSON response. A successful new pairing triggers a read. This release does not implement scheduled HAP monitoring, universal inventory mapping, hybrid data merging, HAP physical control, or recovery of lost keys. Unknown or unsupported measurements are not invented. Existing Cloud operation is unchanged.
