# Home Care A3: Scheduling design (2 Dec 2026)

Status: draft for owner approval, after a builder check (calls marked [call] below were settled by me, not the owner). Part of `docs/superpowers/plans/2026-11-21-care-operations-and-payroll.md`. Builds on A1 (staff credentials) and A2 (clients and care plans). A4 (visits in the field), A5 (rates and invoicing) and A6 (family portal) are separate slices and are not built here.

## Intent
An agency that sends qualified staff into clients' homes needs one place where the office decides who goes to which client, when. Care is mostly recurring ("Mon, Wed, Fri 9:00 to 10:30"), so the schedule has to handle repeating visits, one-off visits and visits nobody is yet assigned to, and it has to stop the office from sending someone who is not allowed or not free. This is generic for any agency that dispatches staff to people; no US-specific rules (EVV, payer authorisations) are included.

## Goals
- Visit types per tenant (for example "Personal care", "Companionship"), each with a default duration and optional requirements (a skill, a credential type).
- Recurring templates per client that generate real visits on a rolling 8 week window, plus one-off visits.
- Open visits (no caregiver) with a ranked list of suggested caregivers and the reasons each is or is not eligible.
- Assign, reassign, reschedule, cancel (with a reason) and mark a visit as no longer needed.
- Caregiver skills and a weekly availability pattern with date exceptions.
- Client preferences: preferred caregivers, caregivers to avoid, preferred caregiver gender (optional).
- Warnings and blocks at assignment time (below).
- A week board per caregiver and per client, and an open-visits list.
- Tenant timezone, so visits mean the right wall-clock time.

## Non-goals
- Caregivers seeing, offering for, accepting or declining visits. Coordinator only until A4 (owner decision, 2 Dec 2026).
- Check-in, check-out, task checklists, late and missed alerts (A4).
- Rates, billing, payroll hours (A5, A4 feeding B2).
- Travel time and route optimisation, maps, GPS.
- Payer authorisations or funding limits on hours.
- Automatic assignment. The system suggests, the coordinator decides.

## Anti-goals
- A schedule that quietly sends a caregiver with a lapsed required credential, or double-books them.
- Editing one visit changing a template, or editing a template rewriting visits someone has already worked on or changed by hand.
- Two coordinators assigning the same caregiver to overlapping visits and both succeeding.

## Approaches considered
1. **Generated visits (chosen by owner).** Templates create real visit rows for the next 8 weeks, topped up nightly. Every later feature (assignment, check-in, billing, pay) attaches to a real record. Cost: changing a template means regenerating its untouched future visits.
2. **Computed occurrences.** Store templates only, derive visits on the fly with exception rows. No regeneration, but every screen, report, invoice and payroll query has to merge templates and exceptions, which would make A4 and A5 much harder. Rejected.
3. **One-off visits only first.** Smallest, but care is recurring, so a real agency would re-key every week. Rejected.

## Decisions taken with the owner
- Coordinator-only assignment in A3.
- Generated visits on a rolling 8 week window.
- Hard block for a lapsed required credential, approved leave and an overlapping visit; warning only for overtime. The coordinator can override a warning, not a block.

## Design

### Data (new tables, prefix `hc_`, all with `tenant_id` and `uuid`, additive migration, nothing existing is altered)
- `hc_visit_types`: name, default minutes, `required_skill_id` nullable, `required_credential_type_id` nullable, `is_active`.
- `hc_skills`: name. `hc_employee_skills`: employee, skill.
- `hc_availability`: employee, weekday 0-6, start time, end time (several rows per day allowed); `hc_availability_exceptions`: employee, date, `available` bool, optional start/end, reason.
- `hc_client_preferences`: client, employee, kind (`preferred` or `avoid`); plus `preferred_caregiver_gender` nullable on a small `hc_client_scheduling` row per client (or a column on a new table, not on `hc_clients`).
- `hc_visit_templates`: client, visit type, weekdays, start time, duration minutes, starts on, ends on nullable, default caregiver nullable, active, `generated_until` date. Optional every-N-weeks interval (default 1).
- `hc_visits`: client, visit type, `template_id` nullable, `starts_at` and `ends_at` (UTC timestamps), status (`open`, `assigned`, `cancelled`), `employee_id` nullable, `edited_by_hand` bool, cancel reason and who, notes, `care_plan_id` nullable (the plan active when generated, for A4's checklist). Index on (tenant, starts_at), (employee, starts_at).
- `hc_caregivers`: employee, active.
- `hc_visits` also carries `original_local_date`, `override_warnings`, `override_reason`, `overridden_by`, `overridden_at`, `entered_late`.
- `hc_settings` row per tenant: timezone (IANA, default from the tenant country, editable), `weekly_overtime_minutes` (default 2400, as 40 hours; the tenant can change it or turn it off), generation window weeks (default 8).

### Generation
- `ScheduleGenerator` creates visits from a template for dates from its start up to today plus 8 weeks, never before today, skipping dates that already have a visit for that template (unique key template + local date). Idempotent.
- Nightly `homecare:generate-visits` command (scheduled in `app/Console/Kernel.php`) tops up every active template and records `generated_until`.
- Editing a template: future visits that are still open or assigned and not `edited_by_hand` are deleted and regenerated from today; visits edited by hand or already started are left. Ending a template cancels its untouched future visits.
- Pausing a client (status other than active) stops generation and cancels untouched future visits, with a visible note.
- Times are generated in the tenant timezone and stored in UTC, so a 9:00 visit stays 9:00 across a daylight saving change.

### Eligibility and matching (`SchedulingService`)
For a visit and a caregiver, return `eligible` (bool), `blocks` (reasons) and `warnings` (reasons):
- **Block** if the caregiver is not an active employee, lacks a required skill for the visit type, is missing a required credential type for the visit type (valid on the visit date), is missing any tenant-wide required credential (`CredentialService::missingRequired` on the visit date), has approved leave overlapping the visit, or has another non-cancelled visit overlapping it.
- **Block** if the caregiver is on the client's avoid list.
- **Warn** if outside the weekly availability or on a date exception, if assigning would exceed the weekly overtime threshold (counting that caregiver's non-cancelled visits in the same Monday-to-Sunday week), if the caregiver is not preferred, or if client preference for gender is not met.
- **Rank** eligible caregivers: preferred first, then fewer warnings, then continuity (has visited this client before), then fewest scheduled minutes that week. Reasons are shown in the UI.
- Assignment re-checks everything inside a database transaction that locks the caregiver's visits for the day, so a second coordinator cannot create an overlap. A warning needs an explicit "assign anyway" confirmation, which is recorded.

### Screens (module `home-care`, under the existing sidebar section)
- **Schedule** (default week view): rows are caregivers, columns days; a toggle shows clients as rows. Open visits are listed above or beside the board with a count. Filter by area, visit type, status.
- **Visit** panel: client, type, time, caregiver, status, notes; suggested caregivers with reasons and an Assign button; reschedule, cancel (reason required), reopen.
- **Client page** (existing): a Schedule section with templates and upcoming visits, and preferences.
- **Setup**: visit types, skills (including who holds them, on the employee list), caregiver availability, tenant timezone and overtime threshold.
- Day/week navigation, no drag and drop in the first version (a plain assign/move form); drag and drop is a later nicety.

### Permissions
New permissions `homecare.schedule.view` and `homecare.schedule.manage`, added to the module config and granted to Org Superadmin and Org Admin on enabling, plus a production grant for the existing tenant. `homecare.view` alone does not show the schedule.

### Alerts
- When a nightly top-up leaves a visit starting within 48 hours still open, alert the schedule managers once per visit (`AlertEvent::HOMECARE_OPEN_VISIT`, dedup per visit per day).
- When a caregiver is assigned or a visit is changed or cancelled, the caregiver is not notified in A3 (no caregiver surface yet); this arrives with A4.

### Access and privacy
Viewing a client's visits is logged through the existing Beneficiaries access log; the schedule board shows client name and area only, not the access instructions (which stay behind `homecare.sensitive`).

### Tests
Feature tests for: generation (idempotent, window, DST, template edit, template end, paused client), each block and warning rule, ranking order, double-booking race (assign inside transaction), permissions on every endpoint, tenant isolation, the nightly command and the open-visit alert. Browser check on the local demo tenant before deploy.

## Settled after the builder check (calls marked [call])
- **Area** is `hc_clients.area` (existing). Board filter uses it.
- **Approved leave** means an HR `LeaveRequest` with status `approved` covering whole days from `approved_start_date` to `approved_end_date` (existing). Any visit on those local dates is blocked.
- **Who is a caregiver** [call]: an active HR employee (`is_active`) who has a row in a new `hc_caregivers` table (employee, active), managed in Home Care setup. Office staff never appear on the board. When an employee is deactivated or their caregiver row is switched off, their future assigned visits are reopened and the schedule managers are alerted.
- **Timezone** [call]: one timezone per tenant, used for availability, overtime weeks (Monday 00:00 to Sunday 24:00 local), template dates and the unique key. Default is chosen from the tenant country for single-zone countries (Ghana: Africa/Accra) and left blank for multi-zone countries such as the United States, where the first visit to Setup requires choosing one before any template can be saved. Per-client timezones are out of scope.
- **Overlap** [call]: half-open intervals, so a visit ending 10:30 and one starting 10:30 do not overlap. Cancelled visits never count. There are only three statuses; "no longer needed" is `cancelled` with a reason from a short list (client declined, hospital stay, caregiver unavailable, other). A visit whose `starts_at` is in the past is read-only for reassignment and rescheduling in A3 (A4 adds started and completed states).
- **Hand edits and regeneration** [call]: assigning a caregiver does not count as a hand edit. Changing a visit's time, or cancelling it, does (`edited_by_hand`). A template edit regenerates only open, untouched future visits; assigned visits are kept and marked "differs from template" on the board until the coordinator reviews them. A moved or cancelled occurrence keeps its original template date, so the generator never resurrects it; the unique key is template plus original local date.
- **Credentials** [call]: "valid" is the existing `statusOn($day) !== expired`, so expiry on or after the visit date is fine and verification is not required. Because credentials can lapse after assignment, the nightly job re-checks assigned future visits within the window; any that now fail are flagged "needs attention" on the board and the managers are alerted once. Nothing is silently reassigned.
- **Gender** [call]: HR `Employee.gender` already exists. If it is empty the gender preference shows as "cannot be checked", not as met.
- **Override** [call]: "assign anyway" needs `homecare.schedule.manage`, a reason (free text, required), and is stored on the visit as `override_warnings` (JSON of the warnings) and `override_reason`, with who and when. Blocks cannot be overridden by anyone.
- **Reassign, reschedule and reopen** re-run the same checks as a new assignment. Cancel does not.
- **Paused client** [call]: any client status other than `active`. On pause, untouched future visits are cancelled with reason "client paused" and generation stops. On reactivation, generation resumes from today and the cancelled visits are not restored; the nightly job regenerates open visits for the window.
- **Board window** [call]: the board can show any date. Past dates are read-only history. Future dates beyond the generation window show only one-off visits; a banner says recurring visits are not generated that far ahead. One-off visits may be added for any future date and, for retroactive entry, for past dates by users with `homecare.schedule.manage` (flagged `entered_late`); past visits cannot be assigned until A4 defines how they are verified.
- **Open-visit alert** [call]: goes to every user holding `homecare.schedule.manage`, through the existing `AlertDispatcher` channels, deduplicated per visit per day.
- **Production grant** [call]: the new permissions are granted by `ModuleManager::enableForTenant` on any future enabling, and for the existing care tenant by a one-off command run on production after deploy, as was done for HR credentials. Not a migration.

## Constraints
- Additive migrations only. The care tenant is empty and Thyroid does not use Home Care, so nothing live is at risk, but the rule stands.
- Follow module conventions already used in `app/Modules/HomeCare` (Form Requests, services, `ResolvesHomeCareTenant`, Pest tests with `createHomeCareContext`).
- Skills and availability attach to HR employees by id and live in HomeCare tables, so HrmsCore is not changed.

## Left to the builder
Exact column types and indexes; whether availability exceptions and templates share a form component; the visual layout of the board within the existing Metronic and Tailwind conventions (no `border` utility on cards, per project rule); naming of routes and permissions beyond those above; how the board paginates for a large caregiver list.

## Known limits after A3
No caregiver-facing view, no offers, no travel time, no authorisations, free-text care plan tasks are not yet a visit checklist (A4), and no import of existing schedules.
