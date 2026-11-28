# Experimental physical control

Apply migrations/007.sql after backing up the database, then use the existing upgrade script. Physical writes are disabled by default. Enable one known heating zone in the existing configuration array, using the exact inventory ID and tenant ID:

```php
'physical_control' => ['allowed_zones' => ['1' => ['tado_gen1:HOME_ID:ZONE_ID']]],
```

Replace placeholders with actual IDs. PUT /api/v1/control accepts zone_id, mode (manual/off/schedule), temperature (5–25 C in half-degree steps), override (schedule/timer/permanent), minutes (15–1440 in 15-minute steps). Admin/operator only. Commands are serialized, audited and checked against the cloud overlay. No automatic retry. Unconfirmed commands may have taken effect: check the original tado app. Timer duration verification and physical equipment verification are not implemented. The dial is display-only; use plus/minus. Test on one room before expanding the allowlist. OFF uses tado heating OFF, not electrical isolation. Rollback by selecting the previous release; migration is additive.
