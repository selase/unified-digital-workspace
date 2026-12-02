<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\HomeCare\Http\Requests\Schedule\SaveTemplateRequest;
use App\Modules\HomeCare\Models\HcVisitTemplate;
use App\Modules\HomeCare\Models\HcVisitType;
use App\Modules\HomeCare\Services\ScheduleGenerator;
use App\Modules\HomeCare\Services\ScheduleSettings;
use App\Modules\HomeCare\Services\ScheduleSetup;
use App\Modules\HomeCare\Support\ResolvesHomeCareTenant;
use Carbon\Carbon;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class VisitTemplateController extends Controller
{
    use ResolvesHomeCareTenant;

    public function store(SaveTemplateRequest $request, string $client, ScheduleGenerator $generator, ScheduleSettings $settings, ScheduleSetup $setup): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        $model = $this->clientFor($tenantId, $client);

        try {
            $settings->timezoneOrFail($tenantId);
        } catch (DomainException $error) {
            return back()->withErrors(['timezone' => $error->getMessage()])->withInput();
        }

        $template = HcVisitTemplate::query()->create([...$this->payload($request, $tenantId, $setup), 'tenant_id' => $tenantId, 'client_id' => $model->id]);
        $created = $generator->generate($template);

        return back()->with('success', 'Recurring visit saved. '.$created.' visit(s) scheduled.'.($model->status === 'active' ? '' : ' Visits are created once the client is active.'));
    }

    public function update(SaveTemplateRequest $request, string $template, ScheduleGenerator $generator, ScheduleSetup $setup): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        $model = $this->templateFor($tenantId, $template);
        $model->update($this->payload($request, $tenantId, $setup));
        $generator->regenerate($model->refresh());

        return back()->with('success', 'Recurring visit updated. Open visits were rebuilt; assigned visits that no longer match are flagged.');
    }

    public function destroy(Request $request, string $template, ScheduleGenerator $generator): RedirectResponse
    {
        $model = $this->templateFor($this->allow($request, 'homecare.schedule.manage'), $template);
        $generator->end($model, Carbon::today());
        $model->forceFill(['is_active' => false])->save();

        return back()->with('success', 'Recurring visit ended. Untouched future visits were cancelled.');
    }

    private function templateFor(string $tenantId, string $uuid): HcVisitTemplate
    {
        return HcVisitTemplate::query()->where('tenant_id', $tenantId)->where('uuid', $uuid)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function payload(SaveTemplateRequest $request, string $tenantId, ScheduleSetup $setup): array
    {
        $type = HcVisitType::query()->where('tenant_id', $tenantId)->where('uuid', $request->validated('visit_type_uuid'))->firstOrFail();
        $employeeId = $request->validated('default_employee_id');

        return [
            'visit_type_id' => $type->id,
            'weekdays' => array_values(array_unique(array_map('intval', $request->validated('weekdays')))),
            'starts_at' => $request->validated('starts_at').':00',
            'duration_minutes' => (int) $request->validated('duration_minutes'),
            'interval_weeks' => (int) $request->validated('interval_weeks'),
            'starts_on' => $request->validated('starts_on'),
            'ends_on' => $request->validated('ends_on'),
            'default_employee_id' => $employeeId ? $setup->employee($tenantId, (int) $employeeId)->id : null,
            'is_active' => true,
        ];
    }
}
