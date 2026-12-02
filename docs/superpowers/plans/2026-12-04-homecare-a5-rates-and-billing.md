# Home Care A5: Rates and invoicing from visits (design and plan, 2 Dec 2026)

Status: built from the owner's instruction to "choose and start building" (2 Dec 2026); the choices below are mine, not the owner's. Part of `docs/superpowers/plans/2026-11-21-care-operations-and-payroll.md`. Builds on A4 (approved visit minutes) and Finance (`InvoiceService`, `FinContact`).

## Intent
Turn approved visits into draft Finance invoices without re-keying: set what each service costs, say who pays for each client, pick a period, and review the draft invoices before sending them.

## Choices made (owner can change any of these)
- **One payer per client**, a Finance contact ("Bill to"), with an optional reference (for example a funder's authorisation number) printed in the invoice notes. Splitting one client across several payers is a later step.
- **Bill rates only.** Caregiver pay stays on the employee's hourly rate (A4). Pay rates per service are not built.
- **Rates** are per visit type, charged `hour` (approved minutes, rounded up to a billing increment) or `visit` (a flat price per visit), in minor units of the organisation's Finance currency. A rate can be dated (`effective_from`) and can belong to one client, which overrides the type's standard rate. The visit's local start date picks the rate.
- **What is billable:** an assigned visit, approved automatically or by a coordinator (`auto_approved`, `approved`, `adjusted`), with approved minutes above zero, starting inside the period (organisation timezone), whose client has a payer and for whom a rate exists, and which is not already on a non-void invoice. Visits that cannot be billed are listed with the reason (no payer, no rate); visits still under review are counted.
- **Invoices:** one draft invoice per payer for the period, one line per client, visit type and rate ("Personal care, Esi Boateng: 12 visits, 14.5 h"). The invoice stays a draft in Finance until someone sends it. A link table records which visit went on which invoice; voiding the invoice frees its visits, as Finance time billing does.
- **A billed visit cannot be reopened for review** until its invoice is voided.
- **Rounding:** billing increment is a setting (default 1 minute). Quantities are hours to three decimals, money rounded to the minor unit by Finance.
- **Permission** `homecare.billing`; Finance must be enabled for the organisation.

## Non-goals
Pay rates per service, premiums for weekends or holidays, mileage, several payers per client, funder claim files or authorisation limits, automatic recurring billing, sending invoices (done in Finance), credit notes for adjusted hours (use Finance credit notes).

## Tasks
1. **Schema and rates:** migration `2026_12_04_100000_create_home_care_billing_tables.php` (`hc_service_rates`, `hc_client_billing`, `hc_visit_billing`, `hc_settings.billing_increment_minutes`); models; `RateResolver::for(HcVisit, string $timezone): ?HcServiceRate`. Tests: client rate beats type rate, latest effective date wins, future and inactive rates ignored, none returns null.
2. **Billing service:** `VisitBilling::preview(tenantId, from, to)` and `createDrafts(tenantId, from, to, ?userId)`; reopen guard in `VisitReviewService`. Tests: ready and blocked lists, hour rounding by increment, per-visit unit, one invoice per payer with correct lines and totals, visits billed once, void frees them, review reopen refused while billed, outside-period and unreviewed visits excluded.
3. **Screens:** `BillingController` (billing page, rates page, client bill-to), views, nav item, permission, help guide section. Tests: page shows ready and blocked with reasons, creating drafts links to Finance, rates CRUD validation, bill-to saves a customer contact of this organisation only, permission and Finance-enabled guards.
4. **Finish:** regression run, asset build, local browser test, certify from a clean checkout, then ask before deploying.
