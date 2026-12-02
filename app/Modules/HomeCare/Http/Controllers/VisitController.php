<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\HomeCare\Http\Requests\Schedule\ManageVisitRequest;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Models\HcVisitType;
use App\Modules\HomeCare\Services\ScheduleSetup;
use App\Modules\HomeCare\Services\SchedulingService;
use App\Modules\HomeCare\Services\VisitService;
use App\Modules\HomeCare\Support\ResolvesHomeCareTenant;
use DomainException;
use Illuminate\Http\RedirectResponse;

final class VisitController extends Controller
{
    use ResolvesHomeCareTenant;

    public function store(ManageVisitRequest $request, string $client, VisitService $visits): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        $model = $this->clientFor($tenantId, $client);
        $type = HcVisitType::query()->where('tenant_id', $tenantId)->where('uuid', $request->validated('visit_type_uuid'))->firstOrFail();

        return $this->attempt(fn () => $visits->createOneOff(
            $model, $type, $visits->localTime($tenantId, $request->validated('date'), $request->validated('time')), (int) $request->validated('minutes'), $request->validated('notes'),
        ), 'Visit added.');
    }

    public function reschedule(ManageVisitRequest $request, string $visit, VisitService $visits): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        $model = $this->visitFor($tenantId, $visit);

        return $this->attempt(fn () => $visits->reschedule(
            $model, $visits->localTime($tenantId, $request->validated('date'), $request->validated('time')), (int) $request->validated('minutes'),
            $this->actorId($request), $request->boolean('override'), $request->validated('override_reason'),
        ), 'Visit moved.');
    }

    public function cancel(ManageVisitRequest $request, string $visit, VisitService $visits): RedirectResponse
    {
        $model = $this->visitFor($this->tenantId($request), $visit);

        return $this->attempt(fn () => $visits->cancel($model, (string) $request->validated('reason'), $this->actorId($request)), 'Visit cancelled.');
    }

    public function reopen(ManageVisitRequest $request, string $visit, VisitService $visits): RedirectResponse
    {
        $model = $this->visitFor($this->tenantId($request), $visit);

        return $this->attempt(fn () => $visits->reopen($model), 'Visit reopened.');
    }

    public function assign(ManageVisitRequest $request, string $visit, SchedulingService $scheduling, ScheduleSetup $setup): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        $model = $this->visitFor($tenantId, $visit);
        $employee = $setup->employee($tenantId, (int) $request->validated('employee_id'));

        return $this->attempt(fn () => $scheduling->assign($model, $employee, $this->actorId($request), $request->boolean('override'), $request->validated('override_reason')), 'Caregiver assigned.');
    }

    public function unassign(ManageVisitRequest $request, string $visit, SchedulingService $scheduling): RedirectResponse
    {
        $model = $this->visitFor($this->tenantId($request), $visit);

        return $this->attempt(fn () => $scheduling->unassign($model), 'Caregiver removed from the visit.');
    }

    private function visitFor(string $tenantId, string $uuid): HcVisit
    {
        return HcVisit::query()->where('tenant_id', $tenantId)->where('uuid', $uuid)->firstOrFail();
    }

    private function attempt(callable $action, string $success): RedirectResponse
    {
        try {
            $action();
        } catch (DomainException $error) {
            return back()->with('error', $error->getMessage())->withInput();
        }

        return back()->with('success', $success);
    }
}
