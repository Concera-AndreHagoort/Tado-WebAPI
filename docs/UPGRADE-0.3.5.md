# Upgrade 0.3.5-dev

Back up the database, verify the archive checksum, extract and apply migrations/004.sql as a database administrator before running the existing deployment script. The migration adds two tables only. Existing monitoring samples are unchanged. Keep the monitoring timer running. Runtime database access requires SELECT, INSERT, UPDATE and DELETE on the new tables.

Performance settings are accessible in the Performance page. Select an entity, choose a scope, load, save or reset to inherited. Only administrators can write. Default is 0.2 degrees each side. Device settings are supported for known temperature-capable Gen1 models; individual device temperature history and zone-to-device inheritance are not yet available. Devices inherit home then tenant then system defaults. Zones inherit home then tenant then system defaults. Reports can override settings temporarily. Audit rows record actor and before/after values. No automatic retention is introduced.

GET and PUT /api/v1/performance/settings?scope=zone&home=123&id=tado_gen1:123:1. PUT JSON {"lower":0.2,"upper":0.3} or {"inherit":true}. For home omit id; for tenant omit home and id. GET /api/v1/performance uses saved defaults when lower/upper are omitted.
