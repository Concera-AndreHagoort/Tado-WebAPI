# Upgrade to 0.5.20-dev

From 0.5.19 use upgrade revision 21: `./climate-gateway-upgrade --auto --debug`. No schema changes, pairing changes or changes to source preference. Device overview shows the bridge listed in the Cloud home and each enabled local HAP source. A difference is diagnostic, not proof of radio pairing or a fault. Stale sources are labeled last known; failed snapshots are not included. Multiple fresh readings still prevent ambiguous measurement replacement. Existing Cloud homes and zone IDs remain unchanged.
