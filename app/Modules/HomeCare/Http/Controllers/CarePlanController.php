<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\HomeCare\Http\Requests\SavePlanRequest;
use App\Modules\HomeCare\Http\Requests\TaskRequest;
use App\Modules\HomeCare\Models\HcCarePlan;
use App\Modules\HomeCare\Models\HcCarePlanTask;
use App\Modules\HomeCare\Services\CarePlanService;
use App\Modules\HomeCare\Support\ResolvesHomeCareTenant;
use Carbon\Carbon;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class CarePlanController extends Controller
{
    use ResolvesHomeCareTenant;

    public function draft(Request $request, string $client, CarePlanService $plans): RedirectResponse
    {
        $tenantId = $this->allow($request, 'homecare.clinical');

        try {
            $plans->draft($this->clientFor($tenantId, $client), $this->actorId($request));
        } catch (DomainException $error) {
            return back()->with('error', $error->getMessage());
        }

        return back()->with('success', 'Draft care plan started.');
    }

    public function update(SavePlanRequest $request, string $plan, CarePlanService $plans): RedirectResponse
    {
        try {
            $plans->update(
                $this->planFor($request, $plan), $request->validated('goals'),
                $request->filled('start_on') ? Carbon::parse($request->validated('start_on')) : null,
                $request->filled('review_on') ? Carbon::parse($request->validated('review_on')) : null,
            );
        } catch (DomainException $error) {
            return back()->withInput()->with('error', $error->getMessage());
        }

        return back()->with('success', 'Care plan saved.');
    }

    public function addTask(TaskRequest $request, string $plan, CarePlanService $plans): RedirectResponse
    {
        try {
            $plans->addTask($this->planFor($request, $plan), $request->validated('category'), $request->validated('title'), $request->validated('instructions'), (string) $request->validated('frequency', ''));
        } catch (DomainException $error) {
            return back()->withInput()->with('error', $error->getMessage());
        }

        return back()->with('success', 'Task added.');
    }

    public function removeTask(Request $request, string $plan, string $task, CarePlanService $plans): RedirectResponse
    {
        $tenantId = $this->allow($request, 'homecare.clinical');
        $model = HcCarePlan::query()->where('tenant_id', $tenantId)->where('uuid', $plan)->firstOrFail();

        try {
            $plans->removeTask($model, HcCarePlanTask::query()->where('tenant_id', $tenantId)->where('uuid', $task)->firstOrFail());
        } catch (DomainException $error) {
            return back()->with('error', $error->getMessage());
        }

        return back()->with('success', 'Task removed.');
    }

    public function approve(Request $request, string $plan, CarePlanService $plans): RedirectResponse
    {
        abort_unless($request->user()?->can('homecare.clinical'), 403);

        try {
            $plans->approve($this->planFor($request, $plan), $this->actorId($request));
        } catch (DomainException $error) {
            return back()->with('error', $error->getMessage());
        }

        return back()->with('success', 'Care plan approved and now active.');
    }

    private function planFor(Request $request, string $uuid): HcCarePlan
    {
        return HcCarePlan::query()->where('tenant_id', $this->tenantId($request))->where('uuid', $uuid)->firstOrFail();
    }
}
