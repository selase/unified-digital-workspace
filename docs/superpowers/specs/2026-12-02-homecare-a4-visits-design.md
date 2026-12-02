# Home Care A4: Visits in the field design (2 Dec 2026)

Status: draft for owner approval, after a builder check (calls marked [call] were settled by me, not the owner). Part of `docs/superpowers/plans/2026-11-21-care-operations-and-payroll.md`. Builds on A1 (credentials), A2 (clients, care plans) and A3 (scheduling, live). A5 (rates and invoicing from visits) and A6 (family portal) are separate slices.

## Intent
A caregiver opens their phone, sees today's visits, checks in at the client's home, ticks off the care tasks, records a note or an incident, and checks out. The office sees in real time which visits are on track, late or missed, and reviews only the odd ones. Clean visits become pay and billing records on their own, so nobody re-keys what happened. It must keep working where phone signal is poor, because that is where care is delivered.

## Goals
- A phone-friendly "My visits" area for caregivers: today and the next 7 days, visit history for 30 days, one visit screen.
- Check-in and check-out with timestamps, optional location, and a task checklist taken from the client's active care plan.
- Offline use: events queue on the phone and sync when there is signal; the server re-checks each one.
- Visit note, "unable to complete" outcome with a reason, and an incident flag that alerts the office at once.
- Late, missed and not-closed alerts to the office.
- Automatic approval of "clean" visits; a coordinator review list for the rest, with approve, adjust minutes, reject, and record-by-hand.
- Approved minutes feed Payroll for a new `visit_hours` pay basis.
- Everything needed for a later US EVV export is captured: service, client, caregiver, date, start and end time, and location when enabled.

## Non-goals
- Billing, rates, invoices and per-visit flat pay (A5). A4 stores approved minutes only.
- Family view of visits (A6).
- State EVV aggregator submission, client signature capture, photos, in-app messaging.
- Creating records in the Incident Management module. An A4 incident flag stays inside Home Care; linking out is a later step.
- Geocoding addresses or checking distance from the home. Coordinates are evidence for the coordinator, not an automatic test.
- Continuous location tracking. Location is read once at check-in and once at check-out.
- Inviting or creating caregiver user accounts. A caregiver's HR employee record must already be linked to a user (`Employee.user_id`).
- Offers, accepts and swaps of visits by caregivers.

## Anti-goals
- A caregiver seeing any other caregiver's visits, other clients, or the full schedule.
- Door codes or client details being kept on a phone after they are needed.
- A visit being blocked from starting because the phone has no signal or refused location.
- Paying or invoicing an odd visit (wrong length, no check-out, incident, not delivered) without a person looking at it.
- A coordinator approving a visit they delivered themselves.

## Approaches considered
1. **Phone page inside the system with offline queueing (chosen by owner).** Caregivers log in with their own account; events are saved on the phone first and sent when online, using the pattern Beneficiaries' field page already uses (service worker for the page shell, queue in local storage, batch sync with idempotency, server re-checks).
2. **Same page, online only first.** Simpler, but a caregiver without signal cannot check in and the visit looks missed. Rejected.
3. **Text-message links with no login.** No real identity or access log for client data, and an SMS cost. Rejected.

## Decisions taken with the owner
- Clean visits are approved automatically; the coordinator reviews the odd ones (owner, 2 Dec 2026).
- Option 1 above.
- Location is optional per organisation; the visit is not blocked without it.

## Design

### Who sees what
- New permission `homecare.visits.own` for caregivers; `homecare.visits.review` for coordinators. Both added to `Config/module.php`; Org Superadmin and Org Admin get `review` on enabling (and via the existing `homecare:grant-schedule-permissions` command, renamed in output only, extended to grant all missing Home Care permissions). `own` is given to a tenant role "Caregiver" created on first use, and to nobody else by default.
- A caregiver is the HR employee whose `user_id` equals the signed-in user, who also has an active `hc_caregivers` row. Every query in the caregiver area is scoped to that employee id; another caregiver's visit uuid returns 404.
- Schedule setup shows per caregiver whether a user is linked and has the Caregiver role, with a button to grant or remove the role. Linking the user to the employee stays on the existing HR employee screen.

### Data (additive migration `2026_12_03_100000_create_home_care_visit_execution_tables.php`)
- Columns added to `hc_visits`: `outcome` (null, `in_progress`, `completed`, `not_delivered`, `missed`), `checked_in_at`, `checked_out_at` (UTC), `check_in_lat`, `check_in_lng`, `check_in_accuracy_m`, `check_out_lat`, `check_out_lng`, `check_out_accuracy_m`, `recorded_offline` bool, `not_delivered_reason` (`client_not_home`, `client_refused`, `unsafe`, `other`), `care_note` text, `worked_minutes`, `approved_minutes`, `review_status` (null, `auto_approved`, `needs_review`, `approved`, `adjusted`, `rejected`), `review_reasons` json, `reviewed_by` uuid, `reviewed_at`, `review_note`, `late_alerted_at`, `missed_alerted_at`, `unclosed_alerted_at`, `manual_entry` bool.
- `hc_visit_tasks`: visit, `plan_task_id` nullable, `category`, `title`, `instructions`, `done` bool, `note`, `done_at`. A snapshot of the plan's tasks, created at check-in (or on first sync that mentions the visit) from the plan recorded in `hc_visits.care_plan_id`. No plan, no tasks.
- `hc_visit_incidents`: visit, `kind` (`injury_or_fall`, `safety_concern`, `safeguarding`, `medication`, `property`, `other`), `note`, `reported_at`, `reported_by_employee_id`, `status` (`open`, `acknowledged`, `closed`), `acknowledged_by`, `acknowledged_at`, `resolution_note`.
- `hc_visit_events`: the audit log of every caregiver action: visit, employee, `client_event_id` (uuid made on the phone, unique per tenant for idempotency), `kind` (`check_in`, `check_out`, `task`, `note`, `incident`, `not_delivered`), `occurred_at` (device clock), `received_at`, `source` (`online`, `offline`), `payload` json, `accepted` bool, `message`.
- New columns on `hc_settings`: `location_mode` (`off`, `optional`, `required`; default `off`), `late_after_minutes` (15), `missed_after_minutes` (60), `duration_tolerance_percent` (20), `early_checkin_minutes` (30), `checkout_grace_minutes` (30), `location_retention_days` (365).

### Caregiver screens (route prefix `/home-care/my-visits`, permission `homecare.visits.own`)
- **Today** (default): list of own visits today and the next 7 days, each with time, client first name and area, visit type, status chip (upcoming, in progress, done, late). Shows the online/offline banner and the "waiting to send" count.
- **Visit**: client name, address, directions and hazards; the visit's tasks as a checklist; buttons Check in, Check out, "Unable to complete", Add note, Report incident. Access instructions (door codes) appear only online, only for the assigned caregiver, from 2 hours before start to 1 hour after end, and each viewing is logged in the Beneficiaries access log; they are never written to the phone.
- **History**: own visits for 30 days with times and outcome. No notes of other people, no incident detail.
- Location consent notice shown before the first check-in when `location_mode` is not `off`; a refused or failed location read never blocks the action, it only records "no location".

### Events and rules (`VisitExecutionService`)
`apply(HcVisit, Employee, kind, occurredAt, payload, source): HcVisitEvent`, all inside a transaction with a row lock on the visit. Idempotent on `client_event_id`.
- **Check in:** only the assigned caregiver, only on an assigned, non-cancelled visit; allowed from `starts_at - early_checkin_minutes` until `ends_at + checkout_grace_minutes`; outside that window it is still recorded and the visit gets review reason `outside_window`. A second check-in is ignored with message "Already checked in". Sets `outcome = in_progress`, creates the task snapshot.
- **Task:** marks a task done (or not done) with an optional note; allowed after check-in.
- **Check out:** needs a check-in; must be after it; computes `worked_minutes`; sets `outcome = completed`; then runs the clean-visit test.
- **Not delivered:** outcome `not_delivered` with a reason; always goes to review with `approved_minutes = 0` proposed.
- **Incident:** creates an `hc_visit_incidents` row, alerts the office immediately, and adds review reason `incident`; allowed at any time on the caregiver's own visit, including before check-in.
- **Note:** replaces `care_note` for the visit (an event is kept for each save).
- **Device clock:** an `occurred_at` more than 5 minutes in the future is replaced by `received_at` and the visit gets reason `clock_adjusted`. An event older than 7 days is rejected with a message telling the caregiver to ask the office to enter it. A reassigned visit rejects the event with "This visit was reassigned".

### Clean-visit test (run on check-out, and by the coordinator's re-run)
Auto-approved (`review_status = auto_approved`, `approved_minutes = worked_minutes`) only if all hold: checked in and out; check-in within `late_after_minutes` after the booked start and not before the early window; `worked_minutes` within `duration_tolerance_percent` of booked length; every task done; no incident; no not-delivered outcome; not an event with `clock_adjusted` or `outside_window`; and, when `location_mode = required`, both locations present. Otherwise `review_status = needs_review` with all failing reasons stored (`late_start`, `short_visit`, `long_visit`, `tasks_incomplete`, `no_location`, `incident`, `not_delivered`, `outside_window`, `clock_adjusted`, `not_closed`, `manual_entry`).

### Watching for late and missed visits (`homecare:watch-visits`, scheduled every 5 minutes)
Across organisations using Home Care with a timezone chosen, for assigned, non-cancelled visits:
- No check-in `late_after_minutes` after start: alert once (`AlertEvent::HOMECARE_VISIT_LATE`).
- No check-in `missed_after_minutes` after start: alert once (`HOMECARE_VISIT_MISSED`), set `outcome = missed`, `review_status = needs_review`, reason `not_started`. A later check-in still works and replaces `missed`.
- Checked in but not out `checkout_grace_minutes` after the booked end: alert once (`HOMECARE_VISIT_NOT_CLOSED`), `needs_review` with reason `not_closed`. A late check-out clears `not_closed` and re-runs the clean test.
- Incident created: alert at once (`HOMECARE_VISIT_INCIDENT`).
Dedup keys are per visit and reason; the `*_alerted_at` columns stop repeats.

### Coordinator review (`homecare.visits.review`)
- **Review list** at `/home-care/visits/review`: visits needing review, oldest first, with reasons, times, locations (as a link to a map using the coordinates), checklist, note and incident. Count shown on the Schedule board.
- Actions: **Approve** (as worked), **Adjust** (set approved minutes and a note), **Reject** (approved minutes 0, note required). **Record by hand** for a visit with no caregiver events (for example a phone call): coordinator enters check-in and check-out times and a reason; stored with `manual_entry` and approved on entry.
- A reviewer cannot approve, adjust or reject a visit they delivered (their linked employee is the visit's caregiver); another reviewer must.
- Incidents have their own small list (open first) where the coordinator acknowledges and closes with a note.
- Every review action writes an entry to the Beneficiaries access log for the client.

### Payroll
- New pay group basis `visit_hours`. `VisitPayInput` (tagged `payroll.pay-inputs`) pays `approved_minutes` of approved or auto-approved visits whose local date falls in the run period at the employee's hourly rate, with the same overtime-by-week rule as `TimesheetPayInput` (the shared calculation is extracted, not copied). It warns the payroll officer about visits still `needs_review` in the period ("N visit(s) awaiting review are not paid yet"). Visits approved after their period's run was locked are not added to it; the payroll officer pays them through an adjustment run.
- Per-visit flat pay and rates per service are A5.

### Privacy and retention
- Coordinates are kept for `location_retention_days` and then cleared by a nightly job; the timestamps and review outcome stay.
- Phone storage holds only: visit uuid, time, client first name, area, directions, hazards, task titles and the queued events. Cleared on sign-out; queued events older than 7 days are dropped with a warning.
- Viewing a client's details, access instructions and review actions are written to the Beneficiaries access log.

### Tests
Feature tests for each event and rule (windows, idempotency, duplicate check-in, reassigned visit, future and stale clocks), the clean test (each failing reason alone and together), caregiver isolation (404 for other caregivers' and other tenants' visits, no schedule access), access-instruction time box and logging, the watcher (late, missed, not closed, once each, clears on late check-in), review actions and the own-visit rule, payroll input (hours, overtime, warning, period boundary, excluded unreviewed visits), location modes, retention purge, sync batch endpoint, and permissions on every route. Browser check on the local demo tenant before deploy, including an offline queue run.

## Settled after the builder check (calls marked [call])
- **Offline events that cannot be applied** [call]: judged against the assignment at the time the event reaches the server. An event for a visit that was reassigned, cancelled, older than 7 days or otherwise refused is never silently dropped: it is stored in `hc_visit_events` with `accepted = false` and a reason, the phone is told, and it appears in a reviewer-only "Unmatched events" section of the review list (caregiver, visit, kind, times, note). A reviewer can open the visit and use Record by hand with that evidence. Unmatched events raise one `HOMECARE_VISIT_REVIEW` alert per event.
- **State machine** [call]:
  - `outcome` moves only forward: null, then `in_progress` (check-in), then `completed` (check-out) or `not_delivered`. The watcher sets `missed` only while `outcome` is null; a later check-in turns it into `in_progress` and the `*_alerted_at` stamps stay as history.
  - `review_status` is null until a visit is evaluated. System evaluations (check-out, late check-out, watcher) only run while `review_status` is null or `needs_review`; they never touch `auto_approved`, `approved`, `adjusted` or `rejected`. Each evaluation recomputes the system reasons from scratch; the reason `manual_entry` and any coordinator note are kept.
  - Coordinator decisions are final until a reviewer uses **Reopen review**, which returns the visit to `needs_review`. Reject sets `approved_minutes = 0` and leaves `outcome` as it was.
- **No care plan, no timezone** [call]: a visit with no plan has no tasks, so the task test passes and it can be auto-approved. A visit cannot exist without a timezone (templates and one-off visits both need it), so nothing is left unwatched. Payroll uses the visit's local start date in the organisation timezone; length is the UTC difference, so midnight and daylight saving changes cannot distort it.
- **Payroll facts**: adjustment runs already exist (`PayrollRun::ADJUSTMENT`). The rate is `PayProfile.hourly_rate`; a missing rate gives the same warning timesheet pay gives. A pay group has one basis, so an employee is paid either from timesheets (`hourly`) or from visits (`visit_hours`), never both in one period.
- **Caregiver identity and role** [call]: tenant roles use the existing Spatie teams mechanism (a `Caregiver` role with `tenant_id`, created like the admin roles in `ModuleManager`). The caregiver area resolves the organisation exactly as the rest of Home Care does (active organisation for the session or host). If the signed-in user has no active `hc_caregivers` employee in that organisation the area answers 403 "No caregiver profile in this organisation". A user who is a caregiver in one organisation and staff in another works in each separately.
- **What the phone stores** [call]: whenever the Today list or a visit is loaded online, the page embeds and saves the next 7 days of the caregiver's own visits (visit uuid, times, client first name, area, directions, hazards, task titles with their plan-task ids). Check-in, check-out, ticking tasks, notes, not-delivered and incident reports all work from this cache without opening anything online. Door codes are never cached.
- **Review conflict** [call]: a reviewer cannot approve, adjust, reject, reopen, record by hand or close an incident on a visit they delivered. If only one person holds the review permission, such visits wait; the review list shows "needs a second reviewer" for them and the owner is told in the guide to grant the permission to another admin. There is no override.
- **Alerts** [call]: all `HOMECARE_VISIT_*` events are new constants. They use the existing alert-rule system exactly as the A3 alerts do (an organisation chooses recipients and channels per rule); nothing new is built for recipients.
- **Retention** [call]: the nightly purge clears coordinates in `hc_visits` and also removes the latitude, longitude and accuracy keys from `hc_visit_events.payload`; everything else in the event log stays.

## Constraints
- Additive migrations only. Home Care is live on one tenant with no client data; Thyroid and other tenants are unaffected.
- Follow module conventions (Form Requests, services, `ResolvesHomeCareTenant`, Pest helpers, no `border` utility on cards).
- HIPAA: before a US tenant stores real client data a business associate agreement with the host is required (not confirmed); noted again for the owner.
- Never store door codes on the device.

## Left to the builder
Column types and indexes, exact route names beyond those listed, the visual design of the mobile screens, how the service worker caches the shell (follow `beneficiaries::field.sw`), the shape of the sync response, the map link format, and how the shared overtime calculation is extracted from `TimesheetPayInput`.

## Known limits after A4
No billing or per-visit pay (A5), no family view (A6), no EVV submission, no photos or signatures, no distance check, no in-app messaging, and caregivers need an existing user account linked to their HR record.
