# Climate Gateway 0.5.4-dev validation

Baseline: SHA256-verified 0.5.3-dev release archive. Changes are frontend presentation, version metadata and documentation; migrations and PHP algorithms are unchanged.

Passed:
- All 12 standalone PHP regression scripts and both JavaScript regression suites.
- PHP lint of all PHP files, JavaScript syntax and shell syntax checks.
- Real Chromium DOM fixture with actual release HTML/CSS/JS: original Control dimensions, direct typing, 0.1 degree increment and forecast toggle.
- Real Chromium simulated API design fixture: all five tabs on dark desktop, light desktop and dark mobile (390px); approved maximum widths, active underline, no horizontal overflow, four forecast values and toggle, fullscreen Trend, TIR gauge, tolerance input and scope selection, Audit expand and refresh.
- Visually inspected dark desktop screenshot montage. Additional detailed statistics and existing humidity/tolerance series are intentionally retained, and long views scroll.
- Migrations 001–009 unchanged.

Not tested: live Tado hardware, live MySQL, full HTTP browser integration, live shared-home deduplication and forecast accuracy. Configuration persistence is not verified against a real server. The tolerance illustration is schematic; sampled temperature summary is explicitly labelled, not a time-weighted average. The existing forecast algorithm is unchanged. Tado X / Matter feasibility is deferred. No deployment or GitHub publication performed.
