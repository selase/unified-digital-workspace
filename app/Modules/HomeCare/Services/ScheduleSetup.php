<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Services;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Modules\HomeCare\Models\HcAvailability;
use App\Modules\HomeCare\Models\HcAvailabilityException;
use App\Modules\HomeCare\Models\HcCaregiver;
use App\Modules\HomeCare\Models\HcEmployeeSkill;
use App\Modules\HomeCare\Models\HcSetting;
use App\Modules\HomeCare\Models\HcSkill;
use App\Modules\HomeCare\Models\HcVisitType;
use App\Modules\HrmsCore\Models\Employees\Employee;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\PermissionRegistrar;

/** Maintains the lists scheduling depends on: visit types, skills, who can be scheduled and when they are free. */
final class ScheduleSetup
{
    /** @param array{timezone?: string|null, weekly_overtime_minutes?: int|null, window_weeks?: int} $data */
    public function saveSettings(string $tenantId, array $data): HcSetting
    {
        $setting = app(ScheduleSettings::class)->for($tenantId);
        $setting->update([
            'timezone' => $data['timezone'] ?? $setting->timezone,
            'weekly_overtime_minutes' => array_key_exists('weekly_overtime_minutes', $data) ? $data['weekly_overtime_minutes'] : $setting->weekly_overtime_minutes,
            'window_weeks' => $data['window_weeks'] ?? $setting->window_weeks,
        ]);

        return $setting;
    }

    /** @param array<string, mixed> $data */
    public function saveVisitSettings(string $tenantId, array $data): HcSetting
    {
        $setting = app(ScheduleSettings::class)->for($tenantId);
        $setting->update(collect($data)->only(['location_mode', 'late_after_minutes', 'missed_after_minutes', 'duration_tolerance_percent', 'early_checkin_minutes', 'checkout_grace_minutes', 'location_retention_days'])->all());

        return $setting;
    }

    /** Gives or removes the phone-app role for the user linked to a caregiver's HR record. */
    public function setCaregiverAccess(string $tenantId, int $employeeId, bool $grant): void
    {
        $employee = $this->employee($tenantId, $employeeId);
        $user = $employee->user_id === null ? null : User::query()->find($employee->user_id);
        if (! $user instanceof User) {
            throw ValidationException::withMessages(['employee_id' => 'Link a user account to this employee in HR first, then give app access.']);
        }

        $registrar = app(PermissionRegistrar::class);
        $previous = $registrar->getPermissionsTeamId();
        setPermissionsTeamId($tenantId);

        try {
            Permission::query()->firstOrCreate(['name' => 'homecare.visits.own', 'guard_name' => 'web'], ['category' => 'home-care', 'uuid' => (string) Str::uuid()]);
            $role = Role::query()->firstOrCreate(['tenant_id' => $tenantId, 'guard_name' => 'web', 'name' => 'Caregiver'], ['slug' => 'caregiver']);
            $role->givePermissionTo('homecare.visits.own');

            if ($grant) {
                $user->tenants()->syncWithoutDetaching([$tenantId]);
                $user->assignRole($role);
            } else {
                $user->removeRole($role);
            }
        } finally {
            $registrar->setPermissionsTeamId($previous);
            $registrar->forgetCachedPermissions();
        }
    }

    /** @param array{name: string, default_minutes: int, required_skill_id?: int|null, required_credential_type_id?: int|null, is_active?: bool} $data */
    public function saveVisitType(string $tenantId, array $data, ?HcVisitType $type = null): HcVisitType
    {
        $payload = [
            'name' => $data['name'], 'default_minutes' => $data['default_minutes'],
            'required_skill_id' => $data['required_skill_id'] ?? null, 'required_credential_type_id' => $data['required_credential_type_id'] ?? null,
            'is_active' => $data['is_active'] ?? true,
        ];

        return $type instanceof HcVisitType ? tap($type)->update($payload) : HcVisitType::query()->create(['tenant_id' => $tenantId, ...$payload]);
    }

    public function addSkill(string $tenantId, string $name): HcSkill
    {
        return HcSkill::query()->firstOrCreate(['tenant_id' => $tenantId, 'name' => mb_trim($name)]);
    }

    public function removeSkill(HcSkill $skill): void
    {
        HcEmployeeSkill::query()->where('skill_id', $skill->id)->delete();
        HcVisitType::query()->where('required_skill_id', $skill->id)->update(['required_skill_id' => null]);
        $skill->delete();
    }

    public function employee(string $tenantId, int $employeeId): Employee
    {
        $employee = Employee::query()->where('tenant_id', $tenantId)->where('is_active', true)->whereKey($employeeId)->first();
        if (! $employee instanceof Employee) {
            throw ValidationException::withMessages(['employee_id' => 'Choose an active employee of this organisation.']);
        }

        return $employee;
    }

    public function setCaregiver(string $tenantId, int $employeeId, bool $active): HcCaregiver
    {
        $employee = $this->employee($tenantId, $employeeId);
        $caregiver = HcCaregiver::query()->updateOrCreate(['tenant_id' => $tenantId, 'employee_id' => $employee->id], ['is_active' => $active]);

        if (! $active) {
            app(VisitService::class)->reopenFutureFor($employee);
        }

        return $caregiver;
    }

    /** @param list<int> $skillIds */
    public function setEmployeeSkills(string $tenantId, int $employeeId, array $skillIds): void
    {
        $employee = $this->employee($tenantId, $employeeId);
        $valid = HcSkill::query()->where('tenant_id', $tenantId)->whereIn('id', $skillIds)->pluck('id');

        HcEmployeeSkill::query()->where('employee_id', $employee->id)->whereNotIn('skill_id', $valid)->delete();
        foreach ($valid as $skillId) {
            HcEmployeeSkill::query()->firstOrCreate(['tenant_id' => $tenantId, 'employee_id' => $employee->id, 'skill_id' => $skillId]);
        }
    }

    public function addAvailability(string $tenantId, int $employeeId, int $weekday, string $startsAt, string $endsAt): HcAvailability
    {
        $employee = $this->employee($tenantId, $employeeId);

        return HcAvailability::query()->create(['tenant_id' => $tenantId, 'employee_id' => $employee->id, 'weekday' => $weekday, 'starts_at' => $startsAt, 'ends_at' => $endsAt]);
    }

    public function addException(string $tenantId, int $employeeId, string $onDate, bool $available, ?string $startsAt, ?string $endsAt, ?string $reason): HcAvailabilityException
    {
        $employee = $this->employee($tenantId, $employeeId);

        return HcAvailabilityException::query()->create([
            'tenant_id' => $tenantId, 'employee_id' => $employee->id, 'on_date' => $onDate, 'is_available' => $available,
            'starts_at' => $available ? $startsAt : null, 'ends_at' => $available ? $endsAt : null, 'reason' => $reason,
        ]);
    }
}
