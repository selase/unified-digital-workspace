<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Support;

use App\Models\User;
use App\Modules\HomeCare\Models\HcCaregiver;
use App\Modules\HrmsCore\Models\Employees\Employee;

/** Works out which scheduled caregiver, if any, a signed-in user is in an organisation. */
final class Caregiver
{
    public static function forUser(?User $user, string $tenantId): ?Employee
    {
        if (! $user instanceof User) {
            return null;
        }

        return Employee::query()->where('tenant_id', $tenantId)->where('user_id', $user->id)->where('is_active', true)
            ->whereIn('id', HcCaregiver::query()->where('tenant_id', $tenantId)->where('is_active', true)->select('employee_id'))->first();
    }
}
