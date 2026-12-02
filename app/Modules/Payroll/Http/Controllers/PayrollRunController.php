<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Payroll\Http\Requests\AdjustmentRequest;
use App\Modules\Payroll\Http\Requests\CreateRunRequest;
use App\Modules\Payroll\Models\Adjustment;
use App\Modules\Payroll\Models\PayGroup;
use App\Modules\Payroll\Models\PayProfile;
use App\Modules\Payroll\Models\PayrollRun;
use App\Modules\Payroll\Services\PaymentFile;
use App\Modules\Payroll\Services\PayrollLedger;
use App\Modules\Payroll\Services\PayrollRunService;
use App\Modules\Payroll\Services\PayslipNotifier;
use App\Modules\Payroll\Support\Money;
use App\Modules\Payroll\Support\ResolvesPayrollTenant;
use Carbon\Carbon;
use Closure;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class PayrollRunController extends Controller
{
    use ResolvesPayrollTenant;

    public function index(Request $request): View
    {
        $tenantId = $this->allow($request, 'payroll.view');

        return view('payroll::index', [
            'runs' => PayrollRun::query()->where('tenant_id', $tenantId)->with('group:id,name')->orderByDesc('period_start')->orderByDesc('id')->get(),
            'groups' => PayGroup::query()->where('tenant_id', $tenantId)->where('is_active', true)->orderBy('name')->get(),
            'canRun' => (bool) $request->user()?->can('payroll.run'),
        ]);
    }

    public function store(CreateRunRequest $request, PayrollRunService $service): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        $group = PayGroup::query()->where('tenant_id', $tenantId)->where('is_active', true)->findOrFail($request->integer('pay_group_id'));

        try {
            $run = $service->create($group, Carbon::parse($request->input('period_start')), Carbon::parse($request->input('period_end')), Carbon::parse($request->input('pay_date')), $this->actorId($request));
        } catch (DomainException $error) {
            return back()->withInput()->with('error', $error->getMessage());
        }

        return redirect()->route('payroll.runs.show', $run->uuid)->with('success', 'Payroll run created. Calculate it to see the figures.');
    }

    public function show(Request $request, string $run, PayrollLedger $ledger, PaymentFile $files): View
    {
        $tenantId = $this->allow($request, 'payroll.view');
        $model = $this->runFor($tenantId, $run)->load(['group', 'events']);

        return view('payroll::run', [
            'run' => $model,
            'lines' => $model->lines()->orderBy('employee_name')->get(),
            'adjustments' => Adjustment::query()->where('run_id', $model->id)->orderBy('id')->get(),
            'members' => PayProfile::query()->where('tenant_id', $tenantId)->where('pay_group_id', $model->pay_group_id)->with('employee:id,first_name,last_name')->get(),
            'ledgerOn' => $ledger->isAvailable($tenantId),
            'ledgerReady' => $ledger->isAvailable($tenantId) && $ledger->settings($tenantId)->isComplete(),
            'unpayable' => in_array($model->status, [PayrollRun::APPROVED, PayrollRun::LOCKED, PayrollRun::PAID], true) ? $files->payments($model)['missing'] : [],
            'pendingEmails' => $model->status === PayrollRun::PAID ? $model->lines()->whereNull('payslip_emailed_at')->count() : 0,
            'original' => $model->adjusts_run_id ? PayrollRun::query()->find($model->adjusts_run_id) : null,
            'can' => [
                'run' => (bool) $request->user()?->can('payroll.run'),
                'approve' => (bool) $request->user()?->can('payroll.approve'),
            ],
        ]);
    }

    public function calculate(Request $request, string $run, PayrollRunService $service): RedirectResponse
    {
        return $this->transition($request, $run, 'payroll.run', fn (PayrollRun $model) => $service->calculate($model, $this->actorId($request)), 'Calculated.');
    }

    public function approve(Request $request, string $run, PayrollRunService $service): RedirectResponse
    {
        return $this->transition($request, $run, 'payroll.approve', fn (PayrollRun $model) => $service->approve($model, $this->actorId($request)), 'Approved.');
    }

    public function lock(Request $request, string $run, PayrollRunService $service): RedirectResponse
    {
        return $this->transition($request, $run, 'payroll.approve', fn (PayrollRun $model) => $service->lock($model, $this->actorId($request)), 'Locked. This run can no longer be changed.');
    }

    public function pay(Request $request, string $run, PayrollRunService $service): RedirectResponse
    {
        return $this->transition($request, $run, 'payroll.approve', fn (PayrollRun $model) => $service->markPaid($model, $this->actorId($request)), 'Marked as paid.');
    }

    /** Sends the "payslip is ready" email to anyone who has not had it yet. */
    public function emailPayslips(Request $request, string $run, PayslipNotifier $notifier): RedirectResponse
    {
        $tenantId = $this->allow($request, 'payroll.approve');
        $model = $this->runFor($tenantId, $run);
        if ($model->status !== PayrollRun::PAID) {
            return back()->with('error', 'Payslip emails go out once a run is marked as paid.');
        }
        if (! $notifier->enabled($tenantId)) {
            return back()->with('error', 'Payslip emails are switched off in Payroll setup.');
        }

        $sent = $notifier->notifyRun($model);

        return back()->with('success', $sent === 0 ? 'Nobody is waiting for a payslip email. Everyone with an email address has had one.' : $sent.' payslip email(s) sent.');
    }

    public function cancel(Request $request, string $run, PayrollRunService $service): RedirectResponse
    {
        $tenantId = $this->allow($request, 'payroll.run');
        $model = $this->runFor($tenantId, $run);

        try {
            $service->cancel($model, $this->actorId($request));
        } catch (DomainException $error) {
            return back()->with('error', $error->getMessage());
        }

        return redirect()->route('payroll.index')->with('success', 'Run cancelled.');
    }

    public function postLedger(Request $request, string $run, PayrollLedger $ledger): RedirectResponse
    {
        $tenantId = $this->allow($request, 'payroll.approve');
        $model = $this->runFor($tenantId, $run);

        try {
            if ($model->journal_id === null) {
                $ledger->postPay($model, $this->actorId($request));
            } elseif ($model->status === PayrollRun::PAID && $model->payment_journal_id === null) {
                $ledger->postPayment($model, $this->actorId($request));
            } else {
                return back()->with('error', 'Nothing is waiting to be posted for this run.');
            }
        } catch (DomainException $error) {
            return back()->with('error', $error->getMessage());
        }

        return back()->with('success', 'Posted to the ledger.');
    }

    public function adjustmentRun(Request $request, string $run, PayrollRunService $service): RedirectResponse
    {
        $tenantId = $this->allow($request, 'payroll.run');
        $request->validate(['pay_date' => ['required', 'date']], ['pay_date.required' => 'Choose the date the correction is paid.']);

        try {
            $fix = $service->createAdjustmentRun($this->runFor($tenantId, $run), Carbon::parse($request->input('pay_date')), $this->actorId($request));
        } catch (DomainException $error) {
            return back()->with('error', $error->getMessage());
        }

        return redirect()->route('payroll.runs.show', $fix->uuid)->with('success', 'Adjustment run created. Add the corrections, then calculate.');
    }

    public function addAdjustment(AdjustmentRequest $request, string $run, PayrollRunService $service): RedirectResponse
    {
        $model = $this->runFor($this->tenantId($request), $run);

        try {
            $service->addAdjustment($model, $request->integer('employee_id'), $request->validated('name'), $request->validated('kind'), Money::fromDecimal($request->validated('amount')), $request->boolean('is_taxable'), $this->actorId($request));
        } catch (DomainException $error) {
            return back()->withInput()->with('error', $error->getMessage());
        }

        return back()->with('success', 'Adjustment added. Calculate again to apply it.');
    }

    public function removeAdjustment(Request $request, string $run, string $adjustment, PayrollRunService $service): RedirectResponse
    {
        $tenantId = $this->allow($request, 'payroll.run');
        $model = $this->runFor($tenantId, $run);
        $row = Adjustment::query()->where('tenant_id', $tenantId)->where('uuid', $adjustment)->firstOrFail();

        try {
            $service->removeAdjustment($model, $row, $this->actorId($request));
        } catch (DomainException $error) {
            return back()->with('error', $error->getMessage());
        }

        return back()->with('success', 'Adjustment removed. Calculate again to apply it.');
    }

    /** @param Closure(PayrollRun): mixed $action */
    private function transition(Request $request, string $run, string $permission, Closure $action, string $message): RedirectResponse
    {
        $tenantId = $this->allow($request, $permission);

        try {
            $action($this->runFor($tenantId, $run));
        } catch (DomainException $error) {
            return back()->with('error', $error->getMessage());
        }

        return back()->with('success', $message);
    }

    private function runFor(string $tenantId, string $uuid): PayrollRun
    {
        return PayrollRun::query()->where('tenant_id', $tenantId)->where('uuid', $uuid)->firstOrFail();
    }
}
