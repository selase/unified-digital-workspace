<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Services;

use App\Models\Tenant;
use App\Models\TenantModule;
use App\Modules\HomeCare\Models\HcCarePlan;
use App\Modules\HomeCare\Models\HcClient;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Models\HcVisitTemplate;
use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantDatabaseManager;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use DomainException;
use Throwable;

/**
 * Turns repeating templates into real visits for the next few weeks. Generation is idempotent: a template never gets two
 * visits for the same original date, and a moved or cancelled visit keeps its slot so it is not generated again.
 */
final class ScheduleGenerator
{
    public function __construct(private readonly ScheduleSettings $settings, private readonly SchedulingService $scheduling) {}

    /** Creates the missing visits inside the window and returns how many were created. */
    public function generate(HcVisitTemplate $template, ?CarbonInterface $today = null): int
    {
        $template->loadMissing('client');
        if (! $template->is_active || $template->client->status !== 'active') {
            return 0;
        }

        $timezone = $this->settings->timezoneOrFail($template->tenant_id);
        $from = $this->localToday($timezone, $today);
        $windowEnd = $from->addWeeks($this->settings->for($template->tenant_id)->window_weeks);
        $planId = HcCarePlan::query()->where('client_id', $template->client_id)->where('status', HcCarePlan::ACTIVE)->value('id');

        $created = 0;
        $first = $template->starts_on->copy()->startOfDay();
        for ($day = $from->max(CarbonImmutable::parse($first->toDateString(), $timezone)); $day->lt($windowEnd); $day = $day->addDay()) {
            if (! $this->occursOn($template, $day)) {
                continue;
            }

            $date = $day->toDateString();
            $exists = HcVisit::query()->where('template_id', $template->id)->whereDate('original_local_date', $date)->exists();
            if ($exists) {
                continue;
            }

            [$start, $end] = $this->slot($template, $day, $timezone);
            $visit = HcVisit::query()->create([
                'tenant_id' => $template->tenant_id, 'client_id' => $template->client_id, 'visit_type_id' => $template->visit_type_id,
                'template_id' => $template->id, 'original_local_date' => $date, 'starts_at' => $start, 'ends_at' => $end,
                'status' => HcVisit::OPEN, 'care_plan_id' => $planId,
            ]);
            $this->assignDefault($template, $visit);
            $created++;
        }

        $template->forceFill(['generated_until' => $windowEnd->subDay()->toDateString()])->save();

        return $created;
    }

    /** Rebuilds the untouched future visits after a template change, leaving assigned and hand-edited visits for the coordinator. */
    public function regenerate(HcVisitTemplate $template, ?CarbonInterface $today = null): void
    {
        $timezone = $this->settings->timezoneOrFail($template->tenant_id);
        $from = $this->localToday($timezone, $today);

        HcVisit::query()->where('template_id', $template->id)->where('status', HcVisit::OPEN)->where('edited_by_hand', false)
            ->where('starts_at', '>=', $from->utc())->delete();

        $this->flagDifferences($template, $timezone, $from);
        $this->generate($template, $today);
    }

    /** Ends a template: untouched future visits after the date are cancelled and assigned ones are flagged. */
    public function end(HcVisitTemplate $template, CarbonInterface $on, ?CarbonInterface $today = null): void
    {
        $timezone = $this->settings->timezoneOrFail($template->tenant_id);
        $template->forceFill(['ends_on' => $on->toDateString()])->save();
        $after = CarbonImmutable::parse($on->toDateString(), $timezone)->addDay();

        HcVisit::query()->where('template_id', $template->id)->where('status', HcVisit::OPEN)->where('edited_by_hand', false)
            ->where('starts_at', '>=', $after->utc())->update(['status' => HcVisit::CANCELLED, 'cancel_reason' => 'other']);
        $this->flagDifferences($template, $timezone, $this->localToday($timezone, $today));
    }

    /** Tops up every active template for every organisation using Home Care and returns the number of visits created. */
    public function runAll(?CarbonInterface $today = null): int
    {
        $created = 0;
        $tenantIds = TenantModule::query()->where('module_slug', 'home-care')->where('is_enabled', true)->pluck('tenant_id');

        foreach (Tenant::query()->whereIn('id', $tenantIds)->get() as $tenant) {
            try {
                app(TenantContext::class)->setTenant($tenant);
                setPermissionsTeamId($tenant->id);
                $tenant->requiresDedicatedDb() ? app(TenantDatabaseManager::class)->configure($tenant) : app(TenantDatabaseManager::class)->configureShared();
                $this->settings->timezoneOrFail($tenant->id);
            } catch (DomainException) {
                continue;
            } catch (Throwable $error) {
                report($error);

                continue;
            }

            $templates = HcVisitTemplate::query()->where('tenant_id', $tenant->id)->where('is_active', true)
                ->whereIn('client_id', HcClient::query()->where('tenant_id', $tenant->id)->where('status', 'active')->select('id'))->get();
            foreach ($templates as $template) {
                $created += $this->generate($template, $today);
            }
        }

        return $created;
    }

    /** The template's usual caregiver is assigned only when nothing blocks or even warns about it; otherwise the visit stays open. */
    private function assignDefault(HcVisitTemplate $template, HcVisit $visit): void
    {
        $employee = $template->default_employee_id === null ? null : Employee::query()->where('tenant_id', $template->tenant_id)->find($template->default_employee_id);
        if (! $employee instanceof Employee) {
            return;
        }

        try {
            $this->scheduling->assign($visit, $employee, null);
        } catch (DomainException) {
            return;
        }
    }

    private function localToday(string $timezone, ?CarbonInterface $today): CarbonImmutable
    {
        return $today instanceof CarbonInterface ? CarbonImmutable::parse($today->toDateString(), $timezone) : CarbonImmutable::now($timezone)->startOfDay();
    }

    private function occursOn(HcVisitTemplate $template, CarbonImmutable $day): bool
    {
        if (! in_array($day->dayOfWeek, array_map('intval', $template->weekdays), true)) {
            return false;
        }
        if ($template->ends_on !== null && $day->toDateString() > $template->ends_on->toDateString()) {
            return false;
        }

        $startMonday = CarbonImmutable::parse($template->starts_on->toDateString(), 'UTC')->startOfWeek(CarbonInterface::MONDAY);
        $dayMonday = CarbonImmutable::parse($day->toDateString(), 'UTC')->startOfWeek(CarbonInterface::MONDAY);
        $weeksApart = intdiv((int) $startMonday->diffInDays($dayMonday, false), 7);

        return $weeksApart % max(1, $template->interval_weeks) === 0;
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable} */
    private function slot(HcVisitTemplate $template, CarbonImmutable $day, string $timezone): array
    {
        $start = CarbonImmutable::parse($day->toDateString().' '.$template->starts_at, $timezone)->utc();

        return [$start, $start->addMinutes($template->duration_minutes)];
    }

    private function flagDifferences(HcVisitTemplate $template, string $timezone, CarbonImmutable $from): void
    {
        $assigned = HcVisit::query()->where('template_id', $template->id)->where('status', HcVisit::ASSIGNED)->where('starts_at', '>=', $from->utc())->get();
        foreach ($assigned as $visit) {
            $day = CarbonImmutable::parse($visit->original_local_date->toDateString(), $timezone);
            [$start, $end] = $this->slot($template, $day, $timezone);
            $matches = $this->occursOn($template, $day) && $visit->starts_at->equalTo($start) && $visit->ends_at->equalTo($end);
            if ($visit->differs_from_template === $matches) {
                $visit->forceFill(['differs_from_template' => ! $matches])->save();
            }
        }
    }
}
