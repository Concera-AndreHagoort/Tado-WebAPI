# Upgrade to 0.5.19-dev

From 0.5.18 use revision 21: `./climate-gateway-upgrade --auto --debug`. No schema changes. Existing HAP pairings and monitoring are unchanged. Remove the obsolete disconnected Cloud provider using its Remove button. Active pending authorization must be cancelled in Manage first. Local pairing checks still fail closed if HAP is unavailable. Cached provider inventory is discarded on removal; separate audit and monitoring history is retained. Account 1 remains reserved.
