<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Beneficiaries\Services\BeneficiaryService;
use App\Modules\HomeCare\Models\HcCaregiver;
use App\Modules\HomeCare\Models\HcClient;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Models\HcVisitType;
use App\Modules\HomeCare\Services\ScheduleSettings;
use App\Modules\HomeCare\Services\SchedulingService;
use App\Modules\HomeCare\Support\ResolvesHomeCareTenant;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

final class ScheduleController extends Controller
{
    use ResolvesHomeCareTenant;

    public function board(Request $request, ScheduleSettings $settings): View
    {
        $tenantId = $this->allow($request, 'homecare.schedule.view');
        $setting = $settings->for($tenantId);
        $base = ['timezone' => $setting->timezone, 'canManage' => (bool) $request->user()?->can('homecare.schedule.manage')];
        if ($setting->timezone === null) {
            return view('home-care::schedule.board', [...$base, 'rows' => [], 'days' => [], 'open' => collect(), 'reviewCount' => 0, 'week' => null, 'mode' => 'caregivers', 'area' => '', 'type' => '', 'types' => collect(), 'beyondWindow' => false]);
        }

        $timezone = $setting->timezone;
        $week = $request->filled('week') ? CarbonImmutable::parse((string) $request->query('week'), $timezone) : CarbonImmutable::now($timezone);
        $monday = $week->startOfWeek(CarbonInterface::MONDAY)->startOfDay();
        $mode = $request->query('mode') === 'clients' ? 'clients' : 'caregivers';
        $area = mb_trim((string) $request->query('area', ''));
        $type = (string) $request->query('type', '');

        $visits = HcVisit::query()->where('tenant_id', $tenantId)->where('status', '!=', HcVisit::CANCELLED)
            ->where('starts_at', '>=', $monday->utc())->where('starts_at', '<', $monday->addWeek()->utc())
            ->when($area !== '', fn ($query) => $query->whereHas('client', fn ($inner) => $inner->where('area', $area)))
            ->when($type !== '', fn ($query) => $query->whereHas('type', fn ($inner) => $inner->where('uuid', $type)))
            ->with(['client.beneficiary:id,full_name', 'type:id,name', 'employee:id,tenant_id,first_name,last_name'])->orderBy('starts_at')->get();

        $days = collect(range(0, 6))->map(fn (int $offset): CarbonImmutable => $monday->addDays($offset));
        $cell = fn (HcVisit $visit): string => $visit->starts_at->copy()->timezone($timezone)->toDateString();

        $rows = $mode === 'caregivers'
            ? HcCaregiver::query()->where('tenant_id', $tenantId)->where('is_active', true)->with('employee:id,tenant_id,first_name,last_name')->get()
                ->map(fn (HcCaregiver $caregiver): array => ['label' => mb_trim((string) $caregiver->employee?->first_name.' '.(string) $caregiver->employee?->last_name), 'cells' => $visits->where('employee_id', $caregiver->employee_id)->groupBy($cell)])
                ->sortBy('label')->values()->all()
            : HcClient::query()->where('tenant_id', $tenantId)->where('status', 'active')->with('beneficiary:id,full_name')->get()
                ->map(fn (HcClient $client): array => ['label' => (string) $client->beneficiary?->full_name, 'cells' => $visits->where('client_id', $client->id)->groupBy($cell)])
                ->sortBy('label')->values()->all();

        return view('home-care::schedule.board', [
            ...$base, 'rows' => $rows, 'days' => $days, 'week' => $monday, 'mode' => $mode, 'area' => $area, 'type' => $type,
            'open' => $visits->where('status', HcVisit::OPEN), 'types' => HcVisitType::query()->where('tenant_id', $tenantId)->orderBy('name')->get(),
            'areas' => HcClient::query()->where('tenant_id', $tenantId)->whereNotNull('area')->distinct()->orderBy('area')->pluck('area'),
            'reviewCount' => $request->user()?->can('homecare.visits.review') ? HcVisit::query()->where('tenant_id', $tenantId)->where('review_status', HcVisit::REVIEW_NEEDS)->count() : 0,
            'beyondWindow' => $monday->gt(CarbonImmutable::now($timezone)->addWeeks($setting->window_weeks)),
        ]);
    }

    public function open(Request $request, ScheduleSettings $settings): View
    {
        $tenantId = $this->allow($request, 'homecare.schedule.view');
        $timezone = $settings->for($tenantId)->timezone;

        $visits = $timezone === null ? collect() : HcVisit::query()->where('tenant_id', $tenantId)->where('status', HcVisit::OPEN)
            ->where('starts_at', '>=', now())->where('starts_at', '<', now()->addDays(14))
            ->with(['client.beneficiary:id,full_name', 'type:id,name'])->orderBy('starts_at')->get();

        return view('home-care::schedule.open', [
            'timezone' => $timezone, 'visits' => $visits->groupBy(fn (HcVisit $visit): string => $visit->starts_at->copy()->timezone((string) $timezone)->toDateString()),
            'count' => $visits->count(),
        ]);
    }

    public function show(Request $request, string $visit, SchedulingService $scheduling, ScheduleSettings $settings, BeneficiaryService $beneficiaries): View
    {
        $tenantId = $this->allow($request, 'homecare.schedule.view');
        $model = HcVisit::query()->where('tenant_id', $tenantId)->where('uuid', $visit)->with(['client.beneficiary', 'type', 'employee'])->firstOrFail();
        $beneficiaries->log($tenantId, $this->actorId($request), 'viewed', $model->client->beneficiary, 'scheduled visit');
        $canManage = (bool) $request->user()?->can('homecare.schedule.manage');
        $timezone = $settings->timezoneOrFail($tenantId);

        return view('home-care::schedule.visit', [
            'visit' => $model, 'timezone' => $timezone, 'canManage' => $canManage,
            'suggestions' => $canManage && ! $model->isCancelled() && $model->starts_at->isFuture() ? $scheduling->suggest($model) : collect(),
        ]);
    }
}
