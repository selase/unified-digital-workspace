<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Payroll\Models\PayrollRun;
use App\Modules\Payroll\Services\PaymentFile;
use App\Modules\Payroll\Support\ResolvesPayrollTenant;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

final class PayrollExportController extends Controller
{
    use ResolvesPayrollTenant;

    public function payments(Request $request, string $run, PaymentFile $files): Response
    {
        $tenantId = $this->allow($request, 'payroll.approve');
        $model = $this->runFor($tenantId, $run);
        abort_unless(in_array($model->status, [PayrollRun::APPROVED, PayrollRun::LOCKED, PayrollRun::PAID], true), 409, 'Approve the run before exporting payments.');

        return $this->download($files->csv($files->paymentHeader(), $files->payments($model)['rows']), 'payments', $model);
    }

    public function register(Request $request, string $run, PaymentFile $files): Response
    {
        $tenantId = $this->allow($request, 'payroll.view');
        $model = $this->runFor($tenantId, $run);
        abort_unless($model->lines()->exists(), 409, 'Calculate the run before exporting it.');

        return $this->download($files->csv($files->registerHeader(), $files->register($model)), 'register', $model);
    }

    /** Gross pay and hours in a plain layout for an outside payroll provider to import. */
    public function provider(Request $request, string $run, PaymentFile $files): Response
    {
        $tenantId = $this->allow($request, 'payroll.approve');
        $model = $this->runFor($tenantId, $run);
        abort_unless(in_array($model->status, [PayrollRun::APPROVED, PayrollRun::LOCKED, PayrollRun::PAID], true), 409, 'Approve the run before exporting it for a payroll provider.');

        $export = $files->provider($model);

        return $this->download($files->csv($export['header'], $export['rows']), 'provider', $model);
    }

    private function download(string $csv, string $kind, PayrollRun $run): Response
    {
        $name = 'payroll-'.$kind.'-'.$run->period_start->format('Y-m-d').'.csv';

        return response($csv, 200, ['Content-Type' => 'text/csv; charset=UTF-8', 'Content-Disposition' => 'attachment; filename="'.$name.'"']);
    }

    private function runFor(string $tenantId, string $uuid): PayrollRun
    {
        return PayrollRun::query()->where('tenant_id', $tenantId)->where('uuid', $uuid)->firstOrFail();
    }
}
