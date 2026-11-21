<?php

declare(strict_types=1);

namespace App\Modules\HrmsCore\Services;

use App\Modules\HrmsCore\Models\Credentials\CredentialType;
use App\Modules\HrmsCore\Models\Credentials\EmployeeCredential;
use App\Modules\HrmsCore\Models\Employees\Employee;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

/** Answers "is this person cleared to work?" from the credentials they hold. */
final class CredentialService
{
    /**
     * The required credential types the employee does not currently hold in date.
     *
     * @return Collection<int, CredentialType>
     */
    public function missingRequired(Employee $employee, ?CarbonInterface $day = null): Collection
    {
        $day ??= today();
        $held = EmployeeCredential::query()
            ->where('tenant_id', $employee->tenant_id)->where('employee_id', $employee->id)
            ->get()
            ->filter(fn (EmployeeCredential $credential): bool => $credential->statusOn($day) !== EmployeeCredential::STATUS_EXPIRED)
            ->pluck('credential_type_id')->unique();

        return CredentialType::query()
            ->where('tenant_id', $employee->tenant_id)->where('is_active', true)->where('is_required', true)
            ->whereNotIn('id', $held)->orderBy('name')->get();
    }

    public function isCleared(Employee $employee, ?CarbonInterface $day = null): bool
    {
        return $this->missingRequired($employee, $day)->isEmpty();
    }

    /**
     * Credentials that lapse within the window, soonest first, including ones already lapsed.
     *
     * @return Collection<int, EmployeeCredential>
     */
    public function expiringSoon(string $tenantId, int $days = EmployeeCredential::EXPIRING_WITHIN_DAYS, ?CarbonInterface $day = null): Collection
    {
        $day ??= today();

        return EmployeeCredential::query()
            ->where('tenant_id', $tenantId)->whereNotNull('expires_on')
            ->whereDate('expires_on', '<=', $day->copy()->addDays($days)->toDateString())
            ->whereHas('employee')->whereHas('type', fn ($query) => $query->where('is_active', true))
            ->with(['employee:id,first_name,last_name,employee_staff_id', 'type:id,name,is_required'])
            ->orderBy('expires_on')->get();
    }
}
