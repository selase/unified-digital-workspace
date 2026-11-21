<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Support;

use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Modules\Payroll\Models\PayProfile;
use App\Modules\Payroll\Models\PayrollRun;

/**
 * Something that knows what an employee earned in a period from outside payroll: approved timesheet hours today,
 * delivered care visits in a later module. A provider is tagged `payroll.pay-inputs` and its earnings join the payslip.
 */
interface PayInputProvider
{
    public function inputFor(PayrollRun $run, Employee $employee, PayProfile $profile): PayInput;
}
