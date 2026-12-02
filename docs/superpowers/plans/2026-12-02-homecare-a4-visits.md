# Home Care A4 Visits in the Field Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans (native, one session). Steps use checkbox syntax.

**Goal:** Caregivers check in and out of their visits from a phone (offline-capable), tick care tasks, report incidents; clean visits approve themselves, odd ones go to coordinator review; approved minutes feed Payroll.

**Architecture:** Additive tables and columns in `app/Modules/HomeCare`. One service owns every state change (`VisitExecutionService`); a pure `CleanVisitTest` decides approval; controllers stay thin. Caregiver pages are Blade with an Alpine offline queue modelled on `beneficiaries::field.page`. A five-minute command watches for late and missed visits.

**Tech Stack:** Laravel 12, Pest 4, Blade + Alpine, Spatie permissions (teams), existing `AlertDispatcher`, Payroll `PayInputProvider`.

**Spec:** `docs/superpowers/specs/2026-12-02-homecare-a4-visits-design.md` (every rule, threshold and `[call]` decision is there; read it first).

## Global Constraints
- Module `app/Modules/HomeCare`, tables prefixed `hc_`, uuid and tenant_id on new tables, models use `BelongsToTenant` and `HasUuid`. Migration `2026_12_03_100000_create_home_care_visit_execution_tables.php`, additive and guarded with `Schema::hasTable`/`hasColumn`.
- New permissions `homecare.visits.own` and `homecare.visits.review`. Caregiver routes under `/home-care/my-visits`, review routes under `/home-care/visits/review`.
- Settings defaults: `location_mode` off, `late_after_minutes` 15, `missed_after_minutes` 60, `duration_tolerance_percent` 20, `early_checkin_minutes` 30, `checkout_grace_minutes` 30, `location_retention_days` 365.
- Times UTC in the database, displayed in the tenant timezone. Offline event older than 7 days rejected; `occurred_at` more than 5 minutes in the future replaced by `received_at` with reason `clock_adjusted`.
- A caregiver sees only visits where `employee_id` is their own employee. Door codes: online only, assigned caregiver only, from 2 hours before start to 1 hour after end, logged, never cached on the phone.
- A reviewer cannot approve, adjust, reject, reopen, record by hand or close an incident on a visit they delivered.
- Follow module conventions (`ResolvesHomeCareTenant`, Form Requests with messages, no `border` utility on cards, PHPDoc not inline comments). Pest tests in `tests/Feature/Modules/HomeCare/` using the helpers in `HomeCareTestHelpers.php`. Never run test files in parallel. Pint before each commit. PHP is `"$HOME/Library/Application Support/Herd/bin/php"`; nvm for node. Co-author trailer on every commit.

## Review Focus
- Caregiver with a visit reassigned while offline: the work is kept as an unmatched event for a reviewer, not lost.
- Same sync batch sent twice (phone retries): nothing duplicates.
- Check-in with location refused or no signal: still allowed, recorded without location.
- Visit never checked out: flagged once, a late check-out clears it, and coordinator decisions are never overwritten by the watcher.
- Caregiver or reviewer trying another caregiver's or another organisation's visit: 404/403 with no data.

## File map
- Create: migration; models `HcVisitTask, HcVisitIncident, HcVisitEvent`; `Support/CleanVisitTest.php`, `Support/Caregiver.php` (resolves signed-in caregiver); services `VisitExecutionService, VisitReviewService, VisitWatcher, LocationRetention`; `Console/WatchVisits.php`, `Console/PurgeLocations.php`; controllers `CaregiverVisitController, VisitSyncController, VisitReviewController`; requests under `Http/Requests/Visits/`; views `my-visits/{today,visit,history,sw}.blade.php`, `review/{index,visit}.blade.php`; Payroll `Support/WeeklyOvertime.php`, HomeCare `Services/VisitPayInput.php`.
- Modify: `HcVisit`, `HcSetting`, `Config/module.php`, `Routes/web.php`, `HomeCareServiceProvider`, `ScheduleSettings`/setup view and `ScheduleSetupController` (A4 settings, caregiver role button), `ScheduleController` (board chips and review count), `AlertEvent`, `app/Console/Kernel.php`, `GrantSchedulePermissions`, `WorkspaceNavigation`, `TimesheetPayInput` (use shared overtime), `SaveGroupRequest` and payroll setup view (basis `visit_hours`), `docs/MODULE_QUICKSTARTS.md`.

---

### Task 1: Schema, models, permissions, settings

**Interfaces:** Produces columns and constants.
- `HcVisit` new constants: `OUTCOME_IN_PROGRESS|COMPLETED|NOT_DELIVERED|MISSED`, `REVIEW_AUTO|NEEDS|APPROVED|ADJUSTED|REJECTED`, `NOT_DELIVERED_REASONS`, `REASONS` (labels for review reasons), relations `tasks(): HasMany<HcVisitTask>`, `incidents()`, `events()`.
- `HcVisitEvent` kinds `check_in|check_out|task|note|incident|not_delivered`; `HcVisitIncident::KINDS`, statuses `open|acknowledged|closed`.
- `HcSetting` gains the seven settings columns with casts.

- [ ] Test `VisitExecutionSchemaTest`: all new tables and columns exist, `homecare.visits.own|review` in module config, unique (`tenant_id`,`client_event_id`) on events rejects a duplicate.
- [ ] Run, expect FAIL; write migration, models, config; run, expect PASS; pint; commit `feat(home-care): visit execution tables and permissions`.

### Task 2: Execution rules (check-in, tasks, check-out, not delivered, incident, note) and the clean-visit test

**Interfaces:**
- `Support/Caregiver::forUser(User $user, string $tenantId): ?Employee` (active `hc_caregivers` employee whose `user_id` is the user).
- `CleanVisitTest::evaluate(HcVisit $visit, HcSetting $settings): list<string>` returns failing reason codes (empty = clean).
- `VisitExecutionService::apply(HcVisit $visit, Employee $employee, string $clientEventId, string $kind, CarbonInterface $occurredAt, array $payload, string $source): HcVisitEvent` (transaction + `lockForUpdate`, idempotent on `clientEventId`; returns the stored event with `accepted` and `message`; never throws for business refusals, it stores them as unaccepted events).
- `VisitExecutionService::evaluate(HcVisit $visit): HcVisit` (recomputes system reasons; auto-approves or sets `needs_review` only while `review_status` is null or `needs_review`).

- [ ] Tests `VisitExecutionTest`: check-in window (accepted at start-30min, reason `outside_window` outside); duplicate check-in ignored; non-assigned employee refused as unaccepted event; task snapshot created from the plan recorded on the visit and no tasks without a plan; task ticks; check-out computes `worked_minutes`; not-delivered goes to review with 0 proposed; incident creates a row and reason; note replaces; future clock replaced and flagged; 8-day-old event rejected; same `clientEventId` twice leaves one event; reassigned visit event stored unaccepted.
- [ ] Tests `CleanVisitTestTest` (dataset): each reason alone (`late_start`, `short_visit`, `long_visit`, `tasks_incomplete`, `no_location` only when mode required, `incident`, `not_delivered`, `outside_window`, `clock_adjusted`) and a clean visit passes; 20% boundary exact; location off ignores locations.
- [ ] Run, expect FAIL; implement; run, expect PASS; pint; commit `feat(home-care): visit execution rules and clean-visit test`.

### Task 3: Caregiver area and offline sync

**Interfaces:**
- Routes (name prefix `home-care.my.`): `today` GET `/my-visits`, `visit` GET `/my-visits/visits/{visit}`, `history` GET `/my-visits/history`, `sync` POST `/my-visits/sync`, `token` GET `/my-visits/token`, `sw` GET `/my-visits/sw.js`.
- `POST sync` body `{events: [{id, visit, kind, occurred_at, payload}]}` (max 100); response `{results: [{id, ok, message}]}`; each event goes through `VisitExecutionService::apply` with `source = offline` when flagged by the client.
- Today and Visit pages embed a JSON cache of the caregiver's next 7 days (see spec) and the Alpine queue in local storage key `udw-hc-events-{userUuid}`; cleared on sign-out via a visible "Clear this phone" button and on user change.
- Access instructions rendered server-side only in the 2h-before to 1h-after window, with a Beneficiaries access-log entry.

- [ ] Tests `CaregiverVisitTest`: caregiver sees only own visits (another caregiver's uuid 404, another tenant 404); user with no caregiver profile 403 message; Today/History render; sync batch applies check-in then check-out; duplicate batch changes nothing; stale and reassigned events return `ok=false` and are stored unaccepted; door codes appear inside the window, not outside, never in the embedded JSON, and are logged; permission `homecare.visits.own` required on every route; caregiver cannot open the schedule or client pages.
- [ ] Run, expect FAIL; implement controllers, requests, views, service worker; run, expect PASS; pint; commit `feat(home-care): caregiver visits area with offline sync`.

### Task 4: Watcher, alerts, retention

**Interfaces:**
- `AlertEvent` new: `HOMECARE_VISIT_LATE`, `HOMECARE_VISIT_MISSED`, `HOMECARE_VISIT_NOT_CLOSED`, `HOMECARE_VISIT_INCIDENT`, `HOMECARE_VISIT_REVIEW`.
- `VisitWatcher::run(?CarbonInterface $now = null): int` (via `HomeCareTenants`), scheduled `everyFiveMinutes` as `homecare:watch-visits`; `LocationRetention::purge(?CarbonInterface $now = null): int` scheduled daily `homecare:purge-locations`.

- [ ] Tests `VisitWatcherTest`: late alert once at 15 minutes, missed at 60 sets `outcome=missed` and needs review, later check-in recovers; not-closed once, late check-out clears it; approved/rejected visits untouched; incident and unmatched event alert once; cancelled and unassigned visits ignored. `LocationRetentionTest`: coordinates cleared after the setting, event payload lat/lng keys removed, other payload and timestamps kept, nothing newer touched.
- [ ] Run, expect FAIL; implement; Kernel schedule entries; run, expect PASS; pint; commit `feat(home-care): visit watcher, alerts and location retention`.

### Task 5: Coordinator review, incidents, setup and board

**Interfaces:**
- `VisitReviewService`: `approve(HcVisit, ?string $note, string $reviewerEmployeeIdOrNull...)` signatures: `approve(HcVisit, ?Employee $reviewer, ?string $actorUuid, ?string $note = null)`, `adjust(HcVisit, ?Employee, ?string, int $minutes, string $note)`, `reject(HcVisit, ?Employee, ?string, string $note)`, `reopen(HcVisit, ?Employee, ?string)`, `recordByHand(HcVisit, ?Employee, ?string, CarbonInterface $in, CarbonInterface $out, string $reason)`, `acknowledgeIncident`/`closeIncident(HcVisitIncident, ?Employee, ?string, string $note)`. Each throws `DomainException` when the reviewer is the visit's caregiver and writes a Beneficiaries access-log entry.
- Routes `home-care.review.index|show|approve|adjust|reject|reopen|manual`, `home-care.incidents.index|acknowledge|close`; unmatched events listed on the review index.
- Setup: A4 settings form (extend `ManageScheduleRequest` form `visit_settings`) and per-caregiver "App access" row showing linked user and Caregiver role with grant/remove (`form=caregiver_access`); `Caregiver` role created per tenant on first grant.
- Board: chips show state; "N visits need review" link when the user holds `review`.

- [ ] Tests `VisitReviewTest`: list shows reasons, only reviewers; approve/adjust/reject set minutes and status; own-visit rule for every action; reopen returns to needs_review; record by hand approves with reason and `manual_entry`; unmatched events shown; incident acknowledge/close; settings save and validation; role grant gives a linked user the permission and refuses an unlinked caregiver; board shows review count and states.
- [ ] Run, expect FAIL; implement; run, expect PASS; pint; commit `feat(home-care): visit review, incidents and caregiver access`.

### Task 6: Payroll visit hours

**Interfaces:**
- Payroll: `Support/WeeklyOvertime::split(Collection $entries, CarbonInterface $from, CarbonInterface $to, ?int $threshold): array{0: int, 1: int}` (entries have `work_date` and `minutes`, already ordered; counts days outside the period toward the threshold but pays only days inside); `TimesheetPayInput` uses it, behaviour unchanged. `SaveGroupRequest` accepts basis `visit_hours`; payroll setup labels it "Approved visit hours (Home Care)".
- HomeCare: `VisitPayInput implements PayInputProvider`, tagged `payroll.pay-inputs` in `HomeCareServiceProvider`; basis `visit_hours` and regular runs only; sums `approved_minutes` of `auto_approved|approved|adjusted` visits by local start date in the period at `PayProfile.hourly_rate`; same `HRS` and `OT` line codes as timesheets, `source = 'visits'`; warnings for missing rate and for visits still `needs_review` in the period.

- [ ] Run the existing `PayrollTimeTest` first, expect PASS (baseline). Tests `VisitPayrollTest`: hours paid at the rate, overtime after the group threshold across a week split between periods, rejected and needs-review excluded with warning, no rate warning, salaried and hourly groups ignore visits, visits of another employee/tenant ignored, local-date boundary near midnight in a non-UTC timezone.
- [ ] Implement shared overtime; rerun `PayrollTimeTest` and new tests, expect PASS; pint; commit `feat(payroll): pay visit hours from Home Care`.

### Task 7: Navigation, guide, regression, browser test, certification

- [ ] Sidebar entries (My visits for `homecare.visits.own`, Review for `homecare.visits.review`), help guide section updates in `docs/MODULE_QUICKSTARTS.md`, grant command extended to all Home Care permissions, plan and memory status.
- [ ] Run whole `tests/Feature/Modules/HomeCare`, Payroll, Tenancy, Billing, Livewire, navigation and NoDatabase (nvm Node) sets; fix failures.
- [ ] `npx vite build`, local browser test on the demo tenant (caregiver check-in, offline queue and sync, review list), certify from a clean worktree last, commit, then ask the owner before pushing.

## Self-review
Spec coverage: data and settings (T1), rules, clean test, idempotency, clock handling, unmatched events (T2, T3), caregiver screens, offline cache and door-code rule (T3), watcher and alerts and retention (T4), review, own-visit rule, incidents, access role, setup (T5), payroll (T6), privacy and guide (T3, T4, T7). Names are consistent between tasks. No task contains code its signature and tests do not already fix.
