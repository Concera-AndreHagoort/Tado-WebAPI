# Upgrade to 0.5.3-dev

Use upgrade utility revision 12. Copy the archive and its `.sha256` companion to the existing deployment directory, then run `./climate-gateway-upgrade --auto`. No database migration or configuration change is required. Asset URLs carry the new version. Verify the control popup against the approved design; verify forecast fields using the real zone API, including unavailable forecasts and Trend toggle. The prediction is a conditional baseline, not a control algorithm. Confirm actual provider setpoint precision on hardware.
