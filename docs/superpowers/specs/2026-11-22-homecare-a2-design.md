# HomeCare A2: client care profile, assessments and care plans (design, 22 Nov 2026)

Status: proposed, awaiting approval. Part of `docs/superpowers/plans/2026-11-21-care-operations-and-payroll.md`.

## Intent
Any organisation that sends staff to people (home care, respite, community nursing, disability support) needs three things before it can schedule a visit: where and how to reach the client, what the client needs, and what staff should do at each visit. A2 provides those. Scheduling (A3) and visits (A4) build on it.

## Constraints
- Additive only. Beneficiaries tables are not altered, so the live Thyroid data cannot be affected.
- The client is a Beneficiaries record. HomeCare registers clients through the existing Beneficiaries service, so consent, anonymisation and the access log apply without a second client table.
- Caregivers are HR employees; HomeCare adds no people table.
- Health information is sensitive: access codes and clinical notes need their own permissions and every view is logged.

## Approaches considered
1. Extend `ben_beneficiaries` with home care columns. Rejected: it changes a live NGO table and mixes two domains.
2. A new module `HomeCare` that links to a beneficiary by id and owns its tables. Chosen: additive, switchable per tenant, keeps NGO and care concerns apart.
3. A separate client table in HomeCare. Rejected: duplicates consent and audit.

## Data (all new tables, prefix `hc_`)
- `hc_clients`: one row per beneficiary: address lines, area, directions, access instructions and key or door code (encrypted), preferred language, care needs summary, hazards (pets, stairs, smoking, oxygen), status (enquiry, assessed, active, paused, ended).
- `hc_contacts`: family, emergency contacts, GP or doctor: name, relationship, phone, email, is_emergency, may_receive_updates (used by the family portal in A6).
- `hc_assessments`: dated, by an employee; structured answers (personal care, mobility, nutrition, continence, cognition, medication support, risks) plus a summary and next review date. Finalising an assessment freezes it; a change is a new version.
- `hc_care_plans` and `hc_care_plan_tasks`: versioned plan with goals, start and review dates; tasks per visit type (personal care, meals, medication prompt, mobility, household, companionship, other) with instructions. Only one plan is active per client; approving a new version supersedes the old one.

## Screens and menu
Home care: Clients (list, filter by status and review due), a client page with tabs Profile, Contacts, Assessments, Care plan, and an Overview showing reviews due. Reviews due raise the existing alert system.

## Permissions
`homecare.view`, `homecare.manage`, `homecare.clinical` (assessments and plans), `homecare.sensitive` (access codes). All client views are written to the Beneficiaries access log.

## Packaging
Package "Home Care", GHS 650 / USD 55, includes the Beneficiaries module, requires HR. Starter-eligible for Managed Business within the existing GHS 700 / USD 60 cap. The package requires HR, which is a paid package, so a starter pick still needs HR bought separately.

## Out of scope for A2
Scheduling, visits, billing, the family portal, medication records, EVV, ABA notes.

## Open items for the owner
- Confirm the package name, price and the HR requirement.
- Confirm "Client" as the label in the interface (the underlying records stay Beneficiaries).
