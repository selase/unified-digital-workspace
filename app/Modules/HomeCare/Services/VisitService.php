<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Services;

use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HrmsCore\Models\Employees\Employee;

/** Changes to individual visits: one-offs, moves, cancellations, and what happens to visits when people or clients change. */
final class VisitService
{
    /** Puts a caregiver's future assigned visits back in the open list, for example when they leave or stop being schedulable. */
    public function reopenFutureFor(Employee $employee): int
    {
        return HcVisit::query()->where('tenant_id', $employee->tenant_id)->where('employee_id', $employee->id)
            ->where('status', HcVisit::ASSIGNED)->where('starts_at', '>', now())
            ->update(['status' => HcVisit::OPEN, 'employee_id' => null, 'needs_attention' => null]);
    }
}
