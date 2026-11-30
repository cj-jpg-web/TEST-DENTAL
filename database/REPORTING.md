# Clinic reports and period filters

Location: Admin > Clinic Insights > Reports & Export. Analytics has the same period controls.
No migrations, new tables, or changes to billing/booking workflows are required.

## Report definitions

- Appointment Summary counts requests by scheduled appointment date and current status. Cancelled, Rejected, No-show, Pending Review and Treatment Postponed are separate outcomes. Service and status filters apply to this report.
- Collections & Settlement Summary includes paid final billings by paid/recorded date, plus refunded deposits by refund date. The totals use `BillingModel::getCollectionTotals`, the same calculation used by Billing Summary. Balance collected is the lesser of amount due and cash tendered. Net collections are deposits applied plus balance collected less refunds. Transfers are not new collections and cash returned as change is excluded. Deposits are recognized when applied at settlement, not when originally received. Only the clinic filter applies.
- Treatment Summary uses actual billing-item snapshots from paid, completed visits. Its date is completion date, with paid/recorded date as a legacy fallback. Counts are distinct visits per treatment-name/billing-unit group; quantity retains the Service or Tooth unit. A multi-procedure visit appears in multiple rows but only once in the overall completed-visit total. Legacy missing prices display as unavailable instead of estimated values. Clinic and service filters apply, including inactive services that have historical records.
- Clinic Utilization retains capacity, bookings, remaining slots and completed visits by schedule date, with Cancelled and Rejected separate. Schedule windows are counted, not distinct days. Only the clinic filter applies.
- Insurance, profit/expenses and accounts receivable were not added because those workflows/data are outside the current scope.

## Periods and Analytics

- Daily, Weekly, Monthly and Yearly use a date within the chosen period, allowing historical periods. They cover the full calendar period; weeks run Monday through Sunday. Reference dates start with the server's Manila date. Client date arithmetic uses UTC calendar operations, avoiding browser-timezone shifts.
- Custom permits editing From/To. Other periods show those calculated bounds as read-only fields. The server recomputes period bounds independently and validates custom dates. Maximum range: five years.
- Analytics grouping is independent: Daily, Weekly, Monthly or Yearly. A yearly period defaults to monthly chart buckets. Daily grouping remains limited to a year. Partial boundary buckets and their drill-downs include only records inside the applied period.
- The existing Most Requested Services chart remains explicitly a requested-service chart. Actual performed treatments are in Treatment Summary; they are not inferred from booked services.
- Drill-downs and Analytics exports retain successfully applied filters while a user edits the next selection or an Apply request fails.
- CSV monetary cells use numeric decimals; currency is explicitly PHP. Print keeps the existing A4 portrait, plain table, repeating table headers, logo, confidential footer, and no navigation/filter controls. Pagination only affects the screen, never print or CSV.

## Design decisions

Reading: an administrator reporting screen in the established gold-and-cream clinic language. ENERGY 1 / RHYTHM 1 / MOTION 1.

- Palette and typography are retained to avoid UI conflicts with other modules; the new CSS rules are scoped to Reports/Analytics.
- Existing labeled selects/date inputs make historical periods available without a separate date-picker dependency.
- Conditional filters remove misleading service/status constraints from money and capacity reports.
- Generate remains the main report action; existing CSV and print actions remain in the same locations.
- Summary cards retain the established screen pattern for real database totals; smaller scoped amount typography prevents long currency values overflowing. Printed summaries remain plain tabular data.
- Loading buttons stay visible but disabled, with no new decorative animation, imagery, navigation or invented metrics.

## Verification

Run from the repository root with XAMPP MySQL available:

```powershell
& C:\xampp\php\php.exe tests/reportModelTest.php
& C:\xampp\php\php.exe tests/analyticsModelTest.php
node tests/reportBrowserTest.js
node tests/reportPrintBrowserTest.js
```

Database fixtures use a transaction and are rolled back. Browser integration renders administrator-authenticated PHP partials and routes Analytics requests through the real controller using CLI-only fixtures. It does not sign in through the production login form or send emails. Browser tests use installed Edge and the existing Chart.js CDN version. Screenshots are local under ignored `test-results`; print screenshots/PDFs are in the OS temporary directory.

## Delivery gate

Scope: the changed reporting controls, report contents and Analytics period/grouping behavior, not a redesign or audit of unrelated dashboard modules.

### Hard gate

- R-02 PASS: no new em-dash copy; the report footer uses a colon.
- R-03 PASS: browser checks at 1280, 768 and 390px find no document overflow; existing wide report tables remain inside their scroll containers. Print checks find no overflow.
- R-17 PASS: summary values come from the database; rollback fixtures verify the arithmetic.
- R-18 PASS: no testimonials or fabricated identities added.
- R-23 PASS: no new visual assets or navigation created; existing clinic logo retained.
- R-24 PASS: existing navigation unchanged; CSV actions address actual role-protected controllers.
- R-25 PASS: retained text/background pairs measure 13.74:1 (body), 10.11:1 (labels), 5.76:1 (white/gold action), and 5.53:1 (muted text/white).
- R-26 PASS: browser tests exercise every new period option, reference dates, custom bounds, report types, Generate, CSV, Print, Reset, pagination and Analytics grouping controls.
- R-27 PASS: Generate has visible disabled loading feedback; browser checks verify empty records and invalid-date alerts; Analytics keeps its loading and error states.
- R-28 PASS: no FAQ added.
- R-32 PASS: keyboard Enter submits report forms; Analytics dialogs close with Escape and restore focus to the invoking record control; native input/select and existing focus styles retained.
- R-33 PASS: source edits used patches; no source-rewriting scripts added.
- R-34 PASS: no theme toggle introduced or changed.
- R-35 PASS: PHP syntax checks, both model test suites, all four print checks and interactive browser regression pass; no browser runtime errors.
- R-36 PASS: no compliance, security, customer or performance claims added.
- R-37 PASS: established clinic direction and 1/1/1 dials declared before UI implementation.
- R-38 PASS: report contents come from current records or explicit missing-price messages.

### Purpose gate

- R-01 PASS: existing functional gold is retained for action hierarchy; no new gradients or glows.
- R-04 PASS: existing export/print/filter icons denote their actual actions; no new icon system.
- R-06 PASS: existing clinic typography and field-label treatment retained for consistency.
- R-07 PASS: no background pattern introduced.
- R-08 PASS: no decorative button arrows added.
- R-09 PASS: no promotional/status badges added to the new controls.
- R-10 PASS: no glassmorphism introduced.
- R-12 PASS: existing dashboard surfaces retained; no new shadow treatment.
- R-13 PASS: no glow introduced.
- R-14 PASS: existing summary pattern displays distinct real report metrics, not promotional feature cards.
- R-19 PASS: no new animation; loading feedback and existing chart transitions retain their functional purpose.
- R-22 PASS: no illustrations introduced.

### Liveliness

- Dials PASS: ENERGY 1 / RHYTHM 1 / MOTION 1, consistent with this operational screen.
- Focal point PASS: Generate applies the selected report scope; charts/tables display the resulting data.
- Whitespace PASS: existing filter grid separates controls from report definitions and results.
- Accent PASS: functional gold remains the main action color.
- Identity PASS: existing clinic typography, cream surfaces and logo are retained.
- Design read PASS: declared before edits and recorded above.

### Craftsmanship and consistency

- C-1 PASS: major decisions have explicit reasons above.
- C-2 PASS: period, export, print, pagination and chart-group actions are exercised in browser tests.
- C-3 PASS: new report sections represent current appointments, payments and finalized procedures, not filler.
- C-4 PASS: changed views pass mobile, keyboard, empty/error and print checks.
- C-5 PASS: fixture assertions verify real query calculations without fabricated claims.
- R-05 PASS: operational page structure retained, with no new landing-page template sections.
- R-11 PASS: established control/card radii retained.
- R-15 PASS: actions remain Generate, Export CSV, Print / Save as PDF, Apply and Reset.
- R-16 PASS: new text states specific definitions without marketing buzzwords.
- R-20 PASS: established clinic visual identity preserved.
- R-21 PASS: existing clinic light theme preserved, no unrelated theme work.
- R-29 PASS: no palette expansion.
- R-30 PASS: no other product's interface copied.
- R-31 PASS: palette, typography, spacing, controls, summary treatment and print preservation are explained above.

### Print summary order

The print-only summary appears after the report header and definition, before the detail table. It stays together on the first page; detail rows continue across pages as needed. The on-screen dashboard order and plain print style remain unchanged.

Verification: `tests/reportPrintBrowserTest.js` passes for all four report types, checking first-page summary fit, summary-before-table order, screen-only visibility, repeating table headers and all printed rows. The appointment print screenshot was visually reviewed. PHP syntax and diff whitespace checks also pass.
