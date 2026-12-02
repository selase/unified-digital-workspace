# Home Care A3 Scheduling Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:executing-plans (native, one session). Steps use checkbox syntax.

**Goal:** Coordinators schedule recurring and one-off visits for Home Care clients, assign caregivers with rule checks, and see a week board and open-visit list.

**Architecture:** New `hc_` tables inside `app/Modules/HomeCare` (additive migration). Services hold the rules (`ScheduleGenerator`, `SchedulingService`, `VisitService`); thin controllers and Form Requests; Blade views in the module. Visits are real rows generated from templates on a rolling 8 week window.

**Tech Stack:** Laravel 12, Pest 4, Blade + Tailwind v4 (prebuilt via vite), Spatie permissions, existing `AlertDispatcher`.

**Spec:** `docs/superpowers/specs/2026-12-02-homecare-a3-scheduling-design.md` (read it; it holds every rule and the `[call]` decisions).

## Global Constraints
- Module `app/Modules/HomeCare`, namespace `App\Modules\HomeCare`, table prefix `hc_`, every table has `uuid`, `tenant_id`; models use `BelongsToTenant` and `HasUuid`.
- Additive migration only: `2026_12_02_100000_create_home_care_scheduling_tables.php`, written like `2026_11_22_300000` (guarded with `Schema::hasTable`).
- New permissions `homecare.schedule.view`, `homecare.schedule.manage` in `Config/module.php`. `homecare.view` alone does not show the schedule.
- Visit times stored UTC, generated and displayed in the tenant timezone (`hc_settings.timezone`). Overlap is half-open; cancelled visits never count.
- Block (never overridable): not an active caregiver, missing required skill, missing visit-type credential or tenant-wide required credential (`CredentialService::missingRequired` on the visit's date), approved HR leave (`LeaveStatus::Approved`, whole days `approved_start_date` to `approved_end_date`), overlapping visit, client's avoid list. Warn (override needs `homecare.schedule.manage` plus a typed reason): outside availability, weekly overtime (default 2400 minutes, Monday to Sunday local), not preferred, gender preference unmet or "cannot be checked".
- Follow existing patterns: `ResolvesHomeCareTenant` in controllers, Form Requests with messages, `declare(strict_types=1)`, return types, PHPDoc not inline comments, no `border` utility on cards (use `bg-muted/30` or `kt-card`).
- Tests: Pest feature tests in `tests/Feature/Modules/HomeCare/`, using `createHomeCareContext()` and `homeCareClient()` from `HomeCareTest.php` (move them into a shared `HomeCareTestHelpers.php` first, as Payroll did). Never run test files in parallel. Run `vendor/bin/pint --dirty` before each commit.
- PHP: `"$HOME/Library/Application Support/Herd/bin/php"`; nvm for node. Co-author trailer on every commit.

## Review Focus
- Client in a multi-zone country with no timezone chosen: scheduling must refuse to save a template and say why.
- Daylight saving: a 9:00 template stays 9:00 local across the change.
- Two coordinators assigning one caregiver to overlapping visits: exactly one succeeds.
- Template edited after a visit was reassigned or moved: assigned visit kept and marked "differs from template"; moved or cancelled occurrence never resurrected.
- Caregiver deactivated or credential lapses after assignment: visits reopened or flagged, managers alerted once.

## File map
- Create `Database/Migrations/2026_12_02_100000_create_home_care_scheduling_tables.php`
- Create models in `Models/`: `HcSetting, HcVisitType, HcSkill, HcCaregiver, HcAvailability, HcAvailabilityException, HcClientPreference, HcVisitTemplate, HcVisit`
- Create services in `Services/`: `ScheduleSettings, ScheduleGenerator, SchedulingService, VisitService, ScheduleAlerts`
- Create `Console/GenerateVisits.php` (`homecare:generate-visits`)
- Create controllers `ScheduleController, ScheduleSetupController, VisitController, VisitTemplateController`, requests under `Http/Requests/Schedule/`
- Create views `Views/schedule/{board,open,visit,setup}.blade.php`, modify `Views/clients/show.blade.php` (Schedule section)
- Modify `Config/module.php`, `Routes/web.php`, `Providers/HomeCareServiceProvider.php`, `app/Console/Kernel.php`, `app/Services/Alerts/AlertEvent.php`, `app/Services/Navigation/WorkspaceNavigation.php`, `app/Modules/HomeCare/Services/ClientService.php` (pause hook)
- Tests: `tests/Feature/Modules/HomeCare/{HomeCareTestHelpers,ScheduleSetupTest,ScheduleGenerationTest,SchedulingRulesTest,VisitOperationsTest,ScheduleWebTest,ScheduleAlertsTest}.php`

---

### Task 1: Schema, models, permissions, shared test helpers

**Files:** migration, nine models, `Config/module.php`, `tests/.../HomeCareTestHelpers.php`, `tests/.../ScheduleSetupTest.php`.

**Interfaces:**
- Produces: models with tables `hc_settings(tenant_id unique, timezone nullable, weekly_overtime_minutes default 2400 nullable, window_weeks default 8)`, `hc_visit_types(name, default_minutes, required_skill_id?, required_credential_type_id?, is_active)`, `hc_skills(name)`, `hc_employee_skills(employee_id, skill_id)`, `hc_caregivers(employee_id unique per tenant, is_active)`, `hc_availability(employee_id, weekday 0-6, starts_at time, ends_at time)`, `hc_availability_exceptions(employee_id, on_date, is_available, starts_at?, ends_at?, reason?)`, `hc_client_preferences(client_id, employee_id, kind preferred|avoid)` plus `hc_clients`-independent `preferred_caregiver_gender` stored in `hc_client_scheduling(client_id unique, preferred_caregiver_gender nullable)`, `hc_visit_templates(client_id, visit_type_id, weekdays json, starts_at time, duration_minutes, interval_weeks default 1, starts_on date, ends_on date?, default_employee_id?, is_active, generated_until date?)`, `hc_visits(client_id, visit_type_id, template_id?, original_local_date date?, starts_at ts, ends_at ts, status open|assigned|cancelled, employee_id?, edited_by_hand bool, differs_from_template bool, needs_attention text?, cancel_reason?, cancelled_by?, notes?, care_plan_id?, override_warnings json?, override_reason?, overridden_by?, overridden_at?, entered_late bool)` with unique (`template_id`, `original_local_date`), indexes (tenant, starts_at) and (employee_id, starts_at). Constants `HcVisit::OPEN|ASSIGNED|CANCELLED`, `HcVisit::CANCEL_REASONS` (client_declined, hospital_stay, caregiver_unavailable, client_paused, other).
- Add the two permissions to `config('modules.home-care.permissions')`.

- [ ] Move `createHomeCareContext` and `homeCareClient` out of `HomeCareTest.php` into `HomeCareTestHelpers.php` (required via `require_once` at the top of each HomeCare test file); run `php artisan test --compact tests/Feature/Modules/HomeCare/HomeCareTest.php`, expect 14 passing.
- [ ] Write `ScheduleSetupTest.php::it('creates the scheduling tables and registers the permissions')` asserting `Schema::hasTable` for all ten tables, the unique key on (`template_id`,`original_local_date`) rejects a duplicate, and both permissions are in the module config.
- [ ] Run it, expect FAIL; write migration and models (`php artisan make:model` then adapt to the HcClient style: `$table`, `$fillable`, `casts()`, relationships with return types); run, expect PASS.
- [ ] Pint, commit `feat(home-care): scheduling tables, models and permissions`.

### Task 2: Setup (settings, visit types, skills, caregivers, availability)

**Files:** `Services/ScheduleSettings.php`, `ScheduleSetupController`, requests, `Views/schedule/setup.blade.php`, routes, test additions.

**Interfaces:**
- Produces `ScheduleSettings::for(string $tenantId): HcSetting` (creates the row, defaulting `timezone` to `Africa/Accra` when tenant country is Ghana, else null); `ScheduleSettings::timezoneOrFail(string $tenantId): string` throws `DomainException('Choose the organisation timezone in Schedule setup before scheduling.')` when null; `ScheduleSettings::localWeekBounds(string $tenantId, CarbonInterface $at): array{0: CarbonImmutable, 1: CarbonImmutable}` (Monday 00:00 to next Monday 00:00 local, returned in UTC).
- Routes (names under `home-care.`): `schedule.setup` GET, `schedule.settings` PUT, `schedule.types.store|update`, `schedule.skills.store|destroy`, `schedule.caregivers.store|destroy` (switching off reopens future assigned visits: implemented in Task 5 via `VisitService::reopenFutureFor`; here only toggle `is_active`), `schedule.skills.assign`, `schedule.availability.store|destroy`, `schedule.availability.exceptions.store|destroy`. All need `homecare.schedule.manage`; GET setup needs `.view`.

- [ ] Tests (`ScheduleSetupTest.php`): timezone defaults for Ghana tenant and stays null for United States; `timezoneOrFail` throws when null; `localWeekBounds` for `America/New_York` around a Sunday-night instant; setup endpoints return 403 with only `homecare.view` and 200/redirect with manage; a caregiver must be an active HR employee of the tenant (other tenant's employee rejected with 422); availability rows reject end before start.
- [ ] Run, expect FAIL; implement; run, expect PASS; pint; commit `feat(home-care): schedule setup`.

### Task 3: Template CRUD, ScheduleGenerator and nightly command

**Files:** `Services/ScheduleGenerator.php`, `Http/Controllers/VisitTemplateController.php`, `Console/GenerateVisits.php`, `ServiceProvider`, `app/Console/Kernel.php` (daily 06:30 `homecare:generate-visits`), `ScheduleGenerationTest.php`.

**Interfaces:**
- Consumes `ScheduleSettings`.
- Produces `ScheduleGenerator::generate(HcVisitTemplate $template, ?CarbonInterface $today = null): int` (visits created; idempotent; window = today to today + `window_weeks`; never before today; honours `interval_weeks` counted from `starts_on`'s week; sets `original_local_date`, `care_plan_id` = client's active plan id, `employee_id` null and status open unless `default_employee_id`, in which case assign only if `SchedulingService` passes with no blocks, else leave open); `ScheduleGenerator::regenerate(HcVisitTemplate $template): void` (deletes future open, not `edited_by_hand`, unassigned visits of the template then generates; assigned or edited visits stay, assigned ones get `differs_from_template = true` when their time no longer matches); `ScheduleGenerator::end(HcVisitTemplate $template, CarbonInterface $on): void` (cancels untouched future visits, sets `ends_on`); `ScheduleGenerator::runAll(?CarbonInterface $today = null): int` over tenants with Home Care enabled, as `ReviewAlerts::run` does (tenant context setup identical), skipping inactive clients and tenants with no timezone.
- Routes: `clients.templates.store`, `templates.update`, `templates.destroy`.

- [ ] Tests: weekly Mon/Wed/Fri template generates exactly the dates in an 8 week window and none in the past; second run creates none; a 09:00 `America/New_York` template yields 14:00 UTC before and 13:00 UTC after the March 2027 change; `interval_weeks = 2`; template save refuses with the timezone message when tenant timezone is null (HTTP 422 and nothing saved); editing the time regenerates open visits, leaves an assigned visit and marks `differs_from_template`; a cancelled occurrence is not recreated by `generate`; `end` cancels untouched future visits only; paused client generates nothing; `runAll` skips a tenant without Home Care.
- [ ] Run, expect FAIL; implement; run, expect PASS; pint; commit `feat(home-care): visit templates and generator`.

### Task 4: SchedulingService rules, ranking and assignment

**Files:** `Services/SchedulingService.php`, `SchedulingRulesTest.php`.

**Interfaces:**
- Consumes `CredentialService` (HrmsCore), `ScheduleSettings`.
- Produces value object `Support/Eligibility` (`public bool $eligible`, `public array $blocks`, `public array $warnings`, `public int $score`) and:
  - `SchedulingService::check(HcVisit $visit, Employee $employee, ?HcVisit $ignore = null): Eligibility`
  - `SchedulingService::suggest(HcVisit $visit): Collection` of `['employee' => Employee, 'eligibility' => Eligibility]`, eligible first by: preferred, fewer warnings, prior visits to this client, fewest minutes scheduled that local week; ineligible ones listed after with their blocks
  - `SchedulingService::assign(HcVisit $visit, Employee $employee, ?string $actorId, bool $override = false, ?string $reason = null): HcVisit` inside `DB::transaction` with `lockForUpdate` on the caregiver's visits of that day; throws `DomainException` with the first block; throws `DomainException('Confirm the warnings and give a reason.')` when warnings exist and no override and reason; stores `override_warnings`, `override_reason`, `overridden_by`, `overridden_at`; sets status assigned.
  - `SchedulingService::unassign(HcVisit $visit): HcVisit`.

- [ ] Tests, one per rule: each block (inactive caregiver, missing skill, missing visit-type credential, tenant-wide required credential lapsed on the visit date but valid the day before, approved leave covering the date, rejected leave does not block, overlapping visit blocks, back-to-back does not, cancelled visit does not, avoid list); each warning (availability pattern, availability exception, overtime across a local-week boundary, not preferred, gender mismatch, gender missing shows "cannot be checked"); ranking order (preferred first, continuity, lightest week); assign without override on a warning fails, with override and reason succeeds and records them; blocks cannot be overridden; race: two assigns of overlapping visits to one caregiver in sequence with the second hitting the lock path, exactly one succeeds; past visits cannot be assigned.
- [ ] Run, expect FAIL; implement; run, expect PASS; pint; commit `feat(home-care): eligibility, ranking and assignment`.

### Task 5: Visit operations, client hooks, caregiver deactivation

**Files:** `Services/VisitService.php`, `Http/Controllers/VisitController.php`, requests, `ClientService.php` pause hook, `VisitOperationsTest.php`.

**Interfaces:**
- Produces `VisitService::createOneOff(HcClient $client, HcVisitType $type, CarbonInterface $startsAtLocal, int $minutes, ?string $notes, ?string $actorId): HcVisit` (past dates set `entered_late`); `reschedule(HcVisit, CarbonInterface $startsAtLocal, int $minutes): HcVisit` (sets `edited_by_hand`, re-runs `SchedulingService::check` when assigned; blocked visits throw); `cancel(HcVisit, string $reason, ?string $actorId): HcVisit` (reason must be a key of `HcVisit::CANCEL_REASONS`); `reopen(HcVisit): HcVisit` (cancelled back to open, re-check slot not double generated); `reopenFutureFor(Employee $employee): int`; `pauseClient(HcClient $client): int` (cancels untouched future visits with reason `client_paused`).
- `ClientService` status change away from `active` calls `pauseClient`; reactivation does nothing (nightly job regenerates). Setup caregiver switch-off and employee deactivation call `reopenFutureFor` (hook through an `Employee` `updated` listener registered in the provider only when `is_active` becomes false).
- Routes: `visits.store` (one-off), `visits.reschedule`, `visits.cancel`, `visits.reopen`, `visits.assign`, `visits.unassign`.

- [ ] Tests: one-off future and late entry; reschedule sets `edited_by_hand` and respects block rules; cancel requires a valid reason; reopen; client pause cancels untouched future visits but not assigned-and-edited... (spec: untouched only); caregiver deactivation reopens future assigned visits and leaves past ones; permissions 403 on every endpoint with view-only; tenant isolation (another tenant's visit uuid returns 404).
- [ ] Run, expect FAIL; implement; run, expect PASS; pint; commit `feat(home-care): visit operations`.

### Task 6: Schedule screens

**Files:** `ScheduleController`, `Views/schedule/{board,open,visit}.blade.php`, `Views/clients/show.blade.php`, routes `schedule.board` (`/schedule`), `schedule.open`, `schedule.visit.show`, `ScheduleWebTest.php`.

**Interfaces:** Board query params `week` (Y-m-d, local Monday), `mode` (`caregivers`|`clients`), `area`, `type`. Open list shows next 14 days of open visits with count. Visit panel shows `SchedulingService::suggest` with blocks and warnings and the assign form (override checkbox plus reason). Client page gains a Schedule section with templates (add/edit/end form) and upcoming visits, and a preferences form (preferred, avoid, gender). Banner on weeks beyond the window; "differs from template" and "needs attention" badges. Schedule section only for `homecare.schedule.view`. No access instructions shown on schedule screens.

- [ ] Tests: board renders a seeded week for both modes, shows open count, hides the page without `.view`, shows no access instructions, banner appears beyond the window, panel lists a blocked caregiver with its reason, client page schedule section appears only with the permission.
- [ ] Run, expect FAIL; implement; run, expect PASS; pint; commit `feat(home-care): schedule board and visit screens`.

### Task 7: Alerts, nightly re-check, navigation, grants, touchpoints

**Files:** `Services/ScheduleAlerts.php`, `AlertEvent.php` (`HOMECARE_OPEN_VISIT`, `HOMECARE_VISIT_ATTENTION`), `GenerateVisits` (also runs alerts after generation), `WorkspaceNavigation.php` (Schedule, Schedule setup under Home Care), `.env.example` untouched (none), plan and memory updates, `ScheduleAlertsTest.php`.

**Interfaces:** `ScheduleAlerts::run(?CarbonInterface $today = null): int` — alerts users holding `homecare.schedule.manage` once per visit per day for open visits starting within 48 hours (dedup key `hc-open-visit-{id}-{Ymd}`); re-checks assigned future visits in the window with `SchedulingService::check`, sets `needs_attention` text and alerts once (dedup `hc-attention-{id}-{reason hash}`); clears the flag when they pass again. `homecare:grant-schedule-permissions {tenant}` command gives the two permissions to Org Superadmin and Org Admin roles of that tenant (for the production tenant).

- [ ] Tests: open-visit alert fires once per day and not for visits beyond 48 hours; credential lapse flags an assigned visit and alerts once, and clears when a new credential is added; grant command assigns permissions; navigation shows the entries only with permission.
- [ ] Run the whole HomeCare folder plus `PricingTest`-style regression set used for A2 (Tenancy, Billing, Livewire, navigation), expect all green; pint; commit `feat(home-care): schedule alerts, navigation and grants`.
- [ ] Self-review per global rules; update plan status, memory file, `docs/PRICING_SHEET.md` only if packaging text mentions scheduling; vite build, certify from a clean worktree, local browser test (board, assign, override), then ask the owner before deploying.

## Self-review
Spec coverage: data (T1), setup and timezone (T2), generation, DST, template edit, tombstones, pause (T3, T5), rules and ranking and override and race (T4), operations and past/late entry (T5), screens and privacy (T6), alerts, lapse re-check, deactivation, grants (T7, T5). Type names are consistent across tasks (`Eligibility`, `HcVisit` constants, service method names). No task writes code the signatures do not determine.
