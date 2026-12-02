<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Services;

use App\Modules\HomeCare\Models\HcAvailability;
use App\Modules\HomeCare\Models\HcAvailabilityException;
use App\Modules\HomeCare\Models\HcCaregiver;
use App\Modules\HomeCare\Models\HcClientPreference;
use App\Modules\HomeCare\Models\HcClientScheduling;
use App\Modules\HomeCare\Models\HcEmployeeSkill;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Support\Eligibility;
use App\Modules\HrmsCore\Enums\LeaveStatus;
use App\Modules\HrmsCore\Models\Credentials\EmployeeCredential;
use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Modules\HrmsCore\Models\Leave\LeaveRequest;
use App\Modules\HrmsCore\Services\CredentialService;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Decides who may be sent to a visit. Blocks are rules nobody can override; warnings can be overridden with a reason.
 * Suggestions rank the eligible caregivers so the coordinator starts from the best fit and sees why.
 */
final class SchedulingService
{
    public function __construct(private readonly ScheduleSettings $settings, private readonly CredentialService $credentials) {}

    public function check(HcVisit $visit, Employee $employee): Eligibility
    {
        $visit->loadMissing('type', 'client');
        $timezone = $this->settings->timezoneOrFail($visit->tenant_id);
        $start = CarbonImmutable::instance($visit->starts_at)->setTimezone($timezone);
        $end = CarbonImmutable::instance($visit->ends_at)->setTimezone($timezone);
        $result = new Eligibility;

        $this->blocks($visit, $employee, $start, $result);
        $this->warnings($visit, $employee, $start, $end, $result);

        return $result;
    }

    /** @return Collection<int, array{employee: Employee, eligibility: Eligibility}> Eligible caregivers best first, then those who are blocked. */
    public function suggest(HcVisit $visit): Collection
    {
        $employees = Employee::query()->where('tenant_id', $visit->tenant_id)->where('is_active', true)
            ->whereIn('id', HcCaregiver::query()->where('tenant_id', $visit->tenant_id)->where('is_active', true)->select('employee_id'))->get();

        return $employees->map(fn (Employee $employee): array => ['employee' => $employee, 'eligibility' => $this->check($visit, $employee)])
            ->sortBy(fn (array $row): array => [
                $row['eligibility']->eligible() ? 0 : 1, $row['eligibility']->preferred ? 0 : 1, count($row['eligibility']->warnings),
                -$row['eligibility']->priorVisits, $row['eligibility']->weekMinutes, $row['employee']->first_name,
            ])->values();
    }

    /** @throws DomainException when the caregiver is blocked, or has warnings that were not acknowledged with a reason. */
    public function assign(HcVisit $visit, Employee $employee, ?string $actorId, bool $override = false, ?string $reason = null): HcVisit
    {
        return DB::transaction(function () use ($visit, $employee, $actorId, $override, $reason): HcVisit {
            Employee::query()->whereKey($employee->id)->lockForUpdate()->first();
            $visit = HcVisit::query()->whereKey($visit->id)->lockForUpdate()->firstOrFail();

            if ($visit->isCancelled()) {
                throw new DomainException('A cancelled visit cannot be assigned. Reopen it first.');
            }
            if ($visit->starts_at->isPast()) {
                throw new DomainException('Visits that have already started cannot be assigned.');
            }

            $eligibility = $this->check($visit, $employee);
            if (! $eligibility->eligible()) {
                throw new DomainException($eligibility->blocks[0]);
            }
            if ($eligibility->warnings !== [] && (! $override || mb_trim((string) $reason) === '')) {
                throw new DomainException('Confirm the warnings and give a reason.');
            }

            $visit->forceFill([
                'status' => HcVisit::ASSIGNED, 'employee_id' => $employee->id, 'needs_attention' => null,
                'override_warnings' => $eligibility->warnings === [] ? null : $eligibility->warnings,
                'override_reason' => $eligibility->warnings === [] ? null : mb_trim((string) $reason),
                'overridden_by' => $eligibility->warnings === [] ? null : $actorId,
                'overridden_at' => $eligibility->warnings === [] ? null : now(),
            ])->save();

            return $visit;
        });
    }

    public function unassign(HcVisit $visit): HcVisit
    {
        $visit->forceFill([
            'status' => HcVisit::OPEN, 'employee_id' => null, 'needs_attention' => null,
            'override_warnings' => null, 'override_reason' => null, 'overridden_by' => null, 'overridden_at' => null,
        ])->save();

        return $visit;
    }

    private function blocks(HcVisit $visit, Employee $employee, CarbonImmutable $start, Eligibility $result): void
    {
        $tenantId = $visit->tenant_id;

        $caregiver = HcCaregiver::query()->where('tenant_id', $tenantId)->where('employee_id', $employee->id)->where('is_active', true)->exists();
        if (! $caregiver || ! $employee->is_active) {
            $result->blocks[] = 'Not an active caregiver.';

            return;
        }

        if (HcClientPreference::query()->where('client_id', $visit->client_id)->where('employee_id', $employee->id)->where('kind', HcClientPreference::AVOID)->exists()) {
            $result->blocks[] = 'The client asked not to be sent this caregiver.';
        }

        $type = $visit->type;
        if ($type->required_skill_id !== null && ! HcEmployeeSkill::query()->where('employee_id', $employee->id)->where('skill_id', $type->required_skill_id)->exists()) {
            $result->blocks[] = 'Missing the skill this visit type needs.';
        }

        $day = CarbonImmutable::parse($start->toDateString());
        if ($type->required_credential_type_id !== null) {
            $held = EmployeeCredential::query()->where('tenant_id', $tenantId)->where('employee_id', $employee->id)->where('credential_type_id', $type->required_credential_type_id)->get()
                ->contains(fn (EmployeeCredential $credential): bool => $credential->statusOn($day) !== EmployeeCredential::STATUS_EXPIRED);
            if (! $held) {
                $result->blocks[] = 'Missing a valid credential this visit type needs.';
            }
        }

        foreach ($this->credentials->missingRequired($employee, $day) as $missing) {
            $result->blocks[] = 'Required credential not valid on this date: '.$missing->name.'.';
        }

        $onLeave = LeaveRequest::query()->where('tenant_id', $tenantId)->where('employee_id', $employee->id)->where('status', LeaveStatus::Approved)
            ->whereDate('approved_start_date', '<=', $day->toDateString())->whereDate('approved_end_date', '>=', $day->toDateString())->exists();
        if ($onLeave) {
            $result->blocks[] = 'On approved leave on this date.';
        }

        $overlap = HcVisit::query()->where('tenant_id', $tenantId)->where('employee_id', $employee->id)->where('status', '!=', HcVisit::CANCELLED)
            ->whereKeyNot($visit->id)->where('starts_at', '<', $visit->ends_at)->where('ends_at', '>', $visit->starts_at)->exists();
        if ($overlap) {
            $result->blocks[] = 'Already has another visit at this time.';
        }
    }

    private function warnings(HcVisit $visit, Employee $employee, CarbonImmutable $start, CarbonImmutable $end, Eligibility $result): void
    {
        $this->availabilityWarning($visit, $employee, $start, $end, $result);

        $setting = $this->settings->for($visit->tenant_id);
        [$weekStart, $weekEnd] = $this->settings->localWeekBounds($visit->tenant_id, $visit->starts_at);
        $scheduled = HcVisit::query()->where('tenant_id', $visit->tenant_id)->where('employee_id', $employee->id)->where('status', '!=', HcVisit::CANCELLED)
            ->whereKeyNot($visit->id)->where('starts_at', '>=', $weekStart)->where('starts_at', '<', $weekEnd)->get(['starts_at', 'ends_at'])
            ->sum(fn (HcVisit $other): int => (int) $other->starts_at->diffInMinutes($other->ends_at));
        $result->weekMinutes = $scheduled;
        $thisVisit = (int) $visit->starts_at->diffInMinutes($visit->ends_at);
        if ($setting->weekly_overtime_minutes !== null && $scheduled + $thisVisit > $setting->weekly_overtime_minutes) {
            $result->warnings[] = 'Would take them over '.intdiv($setting->weekly_overtime_minutes, 60).' hours this week.';
        }

        $preferences = HcClientPreference::query()->where('client_id', $visit->client_id)->where('kind', HcClientPreference::PREFERRED)->pluck('employee_id');
        $result->preferred = $preferences->contains($employee->id);
        if ($preferences->isNotEmpty() && ! $result->preferred) {
            $result->warnings[] = 'Not one of the client\'s preferred caregivers.';
        }

        $gender = HcClientScheduling::query()->where('client_id', $visit->client_id)->value('preferred_caregiver_gender');
        if ($gender !== null && $gender !== '') {
            $has = $employee->gender?->value;
            if ($has === null) {
                $result->warnings[] = 'The client prefers a '.$gender.' caregiver, which cannot be checked because no gender is recorded.';
            } elseif ($has !== $gender) {
                $result->warnings[] = 'The client prefers a '.$gender.' caregiver.';
            }
        }

        $result->priorVisits = HcVisit::query()->where('client_id', $visit->client_id)->where('employee_id', $employee->id)->where('status', HcVisit::ASSIGNED)
            ->where('starts_at', '<', $visit->starts_at)->count();
    }

    private function availabilityWarning(HcVisit $visit, Employee $employee, CarbonImmutable $start, CarbonImmutable $end, Eligibility $result): void
    {
        $date = $start->toDateString();
        $from = $start->format('H:i:s');
        $to = $end->format('H:i:s');
        $crossesMidnight = $end->toDateString() !== $date;

        $exception = HcAvailabilityException::query()->where('employee_id', $employee->id)->whereDate('on_date', $date)->first();
        if ($exception instanceof HcAvailabilityException) {
            if (! $exception->is_available) {
                $result->warnings[] = 'Marked unavailable on this date'.($exception->reason ? ' ('.$exception->reason.')' : '').'.';

                return;
            }
            if ($crossesMidnight || $from < $exception->starts_at || $to > $exception->ends_at) {
                $result->warnings[] = 'Outside the hours they are available on this date.';
            }

            return;
        }

        $all = HcAvailability::query()->where('employee_id', $employee->id)->get();
        if ($all->isEmpty()) {
            $result->warnings[] = 'No weekly availability has been set up for this caregiver.';

            return;
        }

        $windows = $all->where('weekday', $start->dayOfWeek);
        $fits = ! $crossesMidnight && $windows->contains(fn (HcAvailability $window): bool => $from >= $window->starts_at && $to <= $window->ends_at);
        if (! $fits) {
            $result->warnings[] = 'Outside their weekly availability.';
        }
    }
}
