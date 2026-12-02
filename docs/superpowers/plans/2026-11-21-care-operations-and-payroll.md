# Care operations and Payroll build plan (21 Nov 2026)

Status: approved 21 Nov 2026. A1, B1, B2, B3 and A2 (client profile, assessments, care plans) are built and live. A3 (scheduling) is live (2 Dec 2026). A4 (visits in the field) is live (2 Dec 2026). A5 (rates and invoicing from visits, `2026-12-04-homecare-a5-rates-and-billing.md`) and A6 (family portal, `2026-12-04-homecare-a6-family-portal.md`) are built; Track A is complete. B5 (export for outside payroll providers) and the payslip email and PDF are built (2 Dec 2026); B4 (Ghana pack, `GhanaRulePack`) is built from the GRA table effective 1 Sep 2026 and still needs an accountant's confirmation of the SSNIT employer and tier figures; client import is built; configurable per-organisation tax and contribution tables (the `custom` rule pack) are built, with US clients kept on export-only. A3 onward not started. Every slice goes through its own short design, tests and review before it ships.

## Why this scope
A new tenant runs a care agency that sends qualified staff into clients' homes (see the tenant document "Care Agency Platform: Research, Scope and Questions"). Their specifics (payers, state, ABA, Medicaid/EVV) are unanswered. This plan covers only what any organisation that dispatches staff to people can use, plus Payroll, which has been on hold since the HR module was built.

Out of scope until answers arrive: EVV state submission, ABA clinical module, payer-specific claim formats, US tax calculation.

## What already exists (do not rebuild)
| Need | Reuse |
|---|---|
| Client record, consent, documents, case notes, access log | Beneficiaries (`ben_beneficiaries`, cases, notes, documents) |
| Caregiver record, qualifications, onboarding, timesheets, leave, allowances, salary levels/steps | HrmsCore |
| Invoices, recurring invoices, payments, journals | Finance |
| Policies, acknowledgements, quizzes | DocumentManagement |
| Alerts (mail, sms, database), reports, workflows, incidents | Core alerts, Reports, WorkflowAutomation, IncidentManagement |

Confirmed gaps: no shift or roster model, no visit or check-in model, no credential-expiry tracking, no payroll engine.

## Track A: generic care operations
Placement decision (my call, change if you disagree): credentials go into HrmsCore because any organisation with licensed staff needs them (UGMC clinicians, for one). Care delivery goes into one new module, `HomeCare`, that depends on Beneficiaries (the client) and HrmsCore (the caregiver). It reuses those tables and adds none of its own for people.

| Slice | Content | Depends on |
|---|---|---|
| A1 Staff credentials (HrmsCore) | Credential types (licence, background check, TB, training), per-employee records with issue and expiry dates and document upload, status (valid, expiring, expired), alerts at 60/30/7 days, a rule that lapsed required credentials block assignment to visits, dashboard widget | none |
| A2 Client care profile and care plans (HomeCare) | Home address and access notes, care needs, emergency contacts, assessments (versioned), care plans with a task list per visit type, plan review dates | Beneficiaries |
| A3 Scheduling (HomeCare) | Visit templates (recurring), one-off visits, caregiver matching on skills, credentials, availability and client preference, conflict and overtime warnings, open shifts and offers, calendar and week board | A1, A2 |
| A4 Visits (HomeCare) | Phone web app for caregivers: today's visits, check-in and check-out with timestamp and optional location, task checklist, notes, incident flag, late and missed alerts to the office, visit history | A3 |
| A5 Rates and invoicing from visits | Bill rates and pay rates per service, payer record, invoice lines generated from approved visits into Finance, hours export to payroll | A4, Finance, B2 |
| A6 Family portal | Read-only secure view of schedule, visit notes and invoices for named family contacts, with consent from the client record | A4, A5 |

Cross-cutting for every slice: permissions and roles, sidebar entries, seeder with demo data, feature tests per endpoint, access logging on client data, tenant isolation tests, `.env.example` and docs touchpoints, pricing package entry (see decisions).

## Track B: Payroll
Design stance: one generic engine plus swappable statutory rule packs, so the tax law is data and not woven through the code.

Engine (B1):
- Pay groups (monthly salaried, hourly, per-visit), pay periods, pay items (earnings, deductions, employer contributions) with taxable and pensionable flags.
- Payroll run lifecycle: draft, calculated, reviewed, approved, locked, paid. A locked run is never edited; corrections go in an adjustment run.
- Inputs: salary level and step, allowances (exist), approved timesheet hours (exist), unpaid leave (exists), overtime, loans and advances, one-off additions and deductions.
- Output: payslips (screen, PDF, email), employee self-view, run register and variance report, payment file, journal posted to Finance, audit trail of every change.
- Rule packs: `manual` (user-defined percentage and fixed items, for any country), `GH` (PAYE bands, SSNIT, tier 2, reliefs), `export-only` (gross pay and hours as a file for an outside provider).

Recommendation for the United States: do not calculate US payroll tax. Federal, state and local withholding, FICA, W-2 and quarterly filings are a product of their own. Offer `export-only`: gross pay and hours as a CSV for the agency's payroll provider or accounting tool.

Ghana rule values (PAYE bands, SSNIT rates, reliefs) must be taken from current Ghana Revenue Authority and SSNIT schedules and confirmed by an accountant before B1 ships. The old note that payroll needs "verified Ghana PAYE and SSNIT rules" still stands. I will not enter rates from memory.

| Slice | Content | Depends on |
|---|---|---|
| B1 Engine and manual rule pack | Pay groups, items, periods, run lifecycle, payslips, audit, permissions, approvals | HrmsCore |
| B2 Time inputs | Approved timesheets and, once A4 exists, completed visits feed hours and per-visit pay | B1, A4 |
| B3 Payments and ledger | Bank or mobile-money payment file, journal posting to Finance, payslip email | B1, Finance |
| B4 Ghana pack and statutory reports | PAYE and SSNIT calculation, monthly returns | B1, verified rates |
| B5 Export-only pack | CSV for external payroll providers | B1 |

## Order
1. A1 and B1 in parallel (independent).
2. A2, then A3, then A4.
3. B2 and A5 together (both need visits), then B3 and B5.
4. A6, then B4 once the rates are verified.

Each slice ships on its own behind its module switch. The Thyroid tenant and other live tenants are unaffected: new modules are off by default and migrations are additive.

## Process
- Per slice: short design, failing tests first, implementation, `pint`, targeted tests, review, then the touchpoint checklist from the global rules.
- Codex can build slices while Claude reviews, as with Results Framework, if you want that split.
- Deploy only on your word, with the usual asset certification and fetch check.

## Decisions (21 Nov 2026)
1. Payroll is one engine configurable per country: `manual`, `export-only` and Ghana packs, no US tax calculation. Other countries are added as rule packs.
2. Purpledot Limited, a Ghanaian company, runs payroll first. Its accountant must confirm the Ghana PAYE and SSNIT values before B4 ships.
3. HomeCare can be a Managed Business starter module. Its package name and price are still to be set when A2 ships.

## Risks
- HIPAA: before real client health data is stored for a US tenant, we need a business associate agreement with the hosting provider. Not confirmed.
- Location capture at check-in has privacy and consent implications; make it optional and per tenant.
- Payroll errors are costly. Locked runs, adjustment runs, calculation tests against hand-checked examples and a parallel-run period with the tenant's current process before they rely on it.
