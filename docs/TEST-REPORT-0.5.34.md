# Climate Gateway 0.5.34-dev - validation

Full data-preserving release based on the verified v0.5.33-dev ZIP (all original extracted files matched the archive). Schema remains 016. No PHP topology model, SQL migration or deployment launcher changes.

## Passed in this revision

- 27 PHP unit suites, using PHP 8.4.24 CLI, including physical topology and multi-assignment model tests.
- Five JavaScript fixture suites and JavaScript syntax check; both version-stamped PHP entry points passed syntax checks. The minimal local discovery DOM fixture was updated to exercise the newly attached device popup handler.
- Chromium pointer drag tests in light and dark mode at 1440px: first assignment from tile and tree; Assign retains existing links; Move from a multi-linked card replaces the selected source only; Cancel and drop on an already linked location make no changes. Internet Bridge floor assignment and ordinary-device rejection remain correct.
- Same shared device popup from Devices, a topology tree entry and a topology tile; linked location paths, individual removal, adding links and retention of cloud device history tabs in fixtures. Overview cards have no assignment select elements. Checked viewport bounds after resizing to 650px height and computed card colours across all tabs.
- Physical topology browser fixture passed at 1280px light and 390px dark; keyboard/touch alternative uses the popup. Existing main-page fixture passed at 1280px light/dark and 390px dark. Local HAP inventory regression passed at 1280px and 390px with 11 distinct accessories.

## Limits and design decisions

First assignment is direct because there is no existing link to move. The prompt applies to an already assigned device. Move removes only its chosen source link, not every existing link. A drop onto an existing location is a no-op. The selected location editor retains its Add device option; the All devices overview is drag-only for direct assignment and the shared popup remains an alternative. On narrow screens the two independently bounded panes stack. Linked topology uses existing advanced administrator permissions. A device lacking an available provider-history selection uses the same overview popup without trend/performance/audit tabs; no fabricated history. No live server, physical touch/bridge, MySQL deployment, or GitHub publication test was performed. Previous release validation documents remain historical evidence only.
