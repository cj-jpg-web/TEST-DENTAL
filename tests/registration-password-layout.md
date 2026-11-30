# Registration password checklist verification

Design direction: refine the existing patient registration form in the clinic's gold, cream and established typography, ENERGY 1 / RHYTHM 1 / MOTION 1.

Decisions: the checklist spans both fields because its matching rule concerns both inputs. Three columns use desktop space; container queries choose two or one when the actual form width shrinks. Shorter labels avoid wrapping. Existing text colors and typography preserve clinic identity. Checkmarks supplement color for completed rules. No cards, assets or new animations were added. Rules and server validation remain unchanged.

Run: `node tests/registerPasswordLayoutBrowserTest.js`. Screenshots are saved to the Windows temporary directory as `registration-password-1440.png`, `registration-password-1024.png`, `registration-password-719.png` and `registration-password-390.png`. These are local browser tests of registration, without submitting or creating an account.

## Delivery gate (scope: changed checklist)

- R-02 PASS: new labels contain no em dash.
- R-03 PASS: 1440, 1024, 719 and 390 pixel browser checks find no overflow; desktop and phone screenshots visually reviewed.
- R-17 PASS: length requirement is the existing eight-character validation, not an invented statistic.
- R-18 PASS: no testimonials added.
- R-23 PASS: no assets created; existing branding retained.
- R-24 PASS: no navigation changes.
- R-25 PASS: checklist keeps existing readable dark neutral and green text on cream, without introducing lighter text.
- R-26 PASS: all six rules respond to input; matching and mismatching confirmations tested.
- R-27 PASS: empty, partially satisfied and satisfied checklist states tested.
- R-28 PASS: no FAQ added.
- R-32 PASS: Enter toggles password visibility; Terms opens and closes with Escape; both inputs reference the checklist.
- R-33 PASS: markup and CSS edited directly with apply_patch.
- R-34 PASS: no theme changes or toggle introduced.
- R-35 PASS: browser regression passes with no runtime errors; PHP syntax and whitespace checks pass.
- R-36 PASS: no security or performance claims added.
- R-37 PASS: uses the user's approved layout and existing clinic identity.
- R-38 PASS: checklist labels correspond to existing validation rules.
- R-01 PASS: colors retained for identity; no gradient added.
- R-04 PASS: checkmark identifies a satisfied rule, not decoration.
- R-06 PASS: existing clinic typefaces retained for visual consistency.
- R-07 PASS: no background pattern added.
- R-08 PASS: no button arrows added.
- R-09 PASS: no badges added.
- R-10 PASS: no glass effect added.
- R-12 PASS: no shadow added.
- R-13 PASS: no glow added.
- R-14 PASS: no feature cards added.
- R-19 PASS: existing rule-state transitions preserved; no extra motion added.
- R-22 PASS: no illustrations added.
- Dials PASS: restrained layout-only adjustment matches ENERGY 1 / RHYTHM 1 / MOTION 1.
- Focal point PASS: Create Account remains the primary action; checklist is supporting text.
- Whitespace PASS: full-width checklist fills the previous unused confirmation-side space.
- Accent PASS: existing gold primary action retained.
- Identity PASS: clinic logo, colors and typography remain unchanged.
- Design read PASS: direction follows the approved plan and existing registration surface.
- C-1 PASS: reasons for layout, labels, typography, colors and indicators recorded above.
- C-2 PASS: password toggles, Back/Continue and Terms Escape exercised in browser.
- C-3 PASS: only existing password requirements displayed.
- C-4 PASS: responsive and validation states exercised without creating an account.
- C-5 PASS: no invented product claims or metrics.
- R-05 PASS: existing form composition retained, no template sections added.
- R-11 PASS: existing input and button radii unchanged.
- R-15 PASS: existing specific registration actions unchanged.
- R-16 PASS: new labels are plain requirements without marketing language.
- R-20 PASS: clinic-specific branding preserved.
- R-21 PASS: existing light clinic theme preserved.
- R-29 PASS: palette unchanged.
- R-30 PASS: no third-party product styling copied.
- R-31 PASS: major visual decisions documented above.

The shared reset-password and account change-password checklist selectors are unchanged. Registration layout overrides are scoped to `.vd-register-wrap #regPasswordHint`.
