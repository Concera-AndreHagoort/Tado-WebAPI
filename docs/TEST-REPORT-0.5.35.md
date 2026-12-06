# Climate Gateway 0.5.35-dev - validation

Full data-preserving release, based on the v0.5.34-dev ZIP with verified SHA256 c29f8e8af49d87f8a43426624047b709d067efe8cb935a375a91e24157a77c37. Schema revision 016. No PHP topology model, migration or deployment launcher changes.

## Current release checks

- All 27 PHP unit suites and all five JavaScript fixture suites passed. JavaScript syntax checked.
- Chromium desktop physical topology fixture passed at 1280px in light mode, and mobile fixture at 390px in dark mode. Real PHP pure topology model backs fixture writes. Checked new Home, Floor and Room creation and parent selection, disabled invalid child actions, saved selection, hierarchy typography, matching action metrics and SVG icons, fixed creation toolbar, duplication and room movement.
- Desktop pointer drag fixture passed in light and dark mode. Verified shared device popup from Devices, Topology tree and Topology tiles, default collapsed assignment pane, two-column assignment grid when collapsed, single column when expanded, branch folding, plus and drag-to-assign, individual removal, duplicate rejection, retention of other links, independent scroll areas and resized viewport. No physical assignment path on device tiles. Existing provider paths, bridge-only floor eligibility, Assign/Move/Cancel and shared theme palette regressions passed.
- Main-page Chromium design fixture passed at 1280px light/dark and 390px dark. Local HAP-only inventory fixture passed at 1280px and 390px with 11 distinct accessories. Inspected desktop light/dark screenshots of the location editor.

## Design decisions and limitations

Labelled topology actions use one shared style with icons; compact tree and icon-only controls retain their purpose-specific geometry. Non-topology tabs were deliberately not restyled, preserving approved designs. The creation buttons infer parents from selected homes, floors or rooms; with no suitable selection, child creation is disabled. Browser fixtures use simulated provider data and the real pure PHP model, not a live MySQL deployment. No real touchscreen, bridge, server upgrade or GitHub push was tested. Existing production remains unchanged. Prior release reports are historical evidence, not new deployment tests.

Beta HAP connection issue reported during packaging: the service and its pairing store are isolated by environment; the existing discovery UI disallows initial pairing of an already-paired bridge. This release does not change the HAP pairing workflow. The exact live failure has not been diagnosed. No bridge reset or production credential reuse was performed.
