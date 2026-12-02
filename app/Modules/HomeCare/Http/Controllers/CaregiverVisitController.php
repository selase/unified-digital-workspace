<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Beneficiaries\Services\BeneficiaryService;
use App\Modules\HomeCare\Http\Requests\Visits\SyncEventsRequest;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Models\HcVisitEvent;
use App\Modules\HomeCare\Models\HcVisitIncident;
use App\Modules\HomeCare\Services\ScheduleSettings;
use App\Modules\HomeCare\Services\VisitCards;
use App\Modules\HomeCare\Services\VisitExecutionService;
use App\Modules\HomeCare\Support\Caregiver;
use App\Modules\HomeCare\Support\ResolvesHomeCareTenant;
use App\Modules\HrmsCore\Models\Employees\Employee;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A caregiver's own phone area: today's visits, one visit, history, and the endpoint their phone sends queued actions to.
 * Everything is scoped to the signed-in caregiver's own visits.
 */
final class CaregiverVisitController extends Controller
{
    use ResolvesHomeCareTenant;

    public function today(Request $request, VisitCards $cards, ScheduleSettings $settings): View
    {
        [$tenantId, $employee] = $this->caregiver($request);

        return $this->app($request, $tenantId, $employee, $cards, $settings, null);
    }

    public function visit(Request $request, string $visit, VisitCards $cards, ScheduleSettings $settings, BeneficiaryService $beneficiaries): View
    {
        [$tenantId, $employee] = $this->caregiver($request);
        $model = $this->ownVisit($tenantId, $employee, $visit);

        $access = null;
        $now = now();
        if (! $model->isCancelled() && $now->between($model->starts_at->copy()->subHours(2), $model->ends_at->copy()->addHour())) {
            $access = $model->client->access_instructions;
            $beneficiaries->log($tenantId, $this->actorId($request), 'viewed', $model->client->beneficiary, 'door and access details for a visit');
        }

        return $this->app($request, $tenantId, $employee, $cards, $settings, $model->uuid, $access);
    }

    public function history(Request $request, VisitCards $cards, ScheduleSettings $settings): View
    {
        [$tenantId, $employee] = $this->caregiver($request);
        $timezone = $settings->for($tenantId)->timezone ?? 'UTC';

        $visits = HcVisit::query()->where('tenant_id', $tenantId)->where('employee_id', $employee->id)->where('status', HcVisit::ASSIGNED)
            ->where('starts_at', '>=', now()->subDays(30))->where('starts_at', '<', now())->with('client.beneficiary', 'type', 'tasks', 'incidents')->orderByDesc('starts_at')->get();

        return view('home-care::my-visits.history', ['cards' => $visits->map(fn (HcVisit $visit): array => $cards->card($visit, $timezone)), 'timezone' => $timezone]);
    }

    public function token(Request $request): JsonResponse
    {
        $this->caregiver($request);

        return response()->json(['token' => csrf_token()]);
    }

    public function serviceWorker(): Response
    {
        return response(view('home-care::my-visits.sw')->render(), 200, ['Content-Type' => 'application/javascript', 'Service-Worker-Allowed' => '/home-care/my-visits', 'Cache-Control' => 'no-cache']);
    }

    public function sync(SyncEventsRequest $request, VisitExecutionService $execution, VisitCards $cards, ScheduleSettings $settings): JsonResponse
    {
        [$tenantId, $employee] = $this->caregiver($request);
        $timezone = $settings->for($tenantId)->timezone ?? 'UTC';
        $events = collect($request->validated('events'))->sortBy('occurred_at')->values();

        $results = [];
        $touched = [];
        foreach ($events as $entry) {
            $visit = HcVisit::query()->where('tenant_id', $tenantId)->where('uuid', $entry['visit'])->first();
            if (! $visit instanceof HcVisit) {
                $results[] = ['id' => $entry['id'], 'ok' => false, 'message' => 'That visit no longer exists.'];

                continue;
            }

            $event = $execution->apply($visit, $employee, $entry['id'], $entry['kind'], CarbonImmutable::parse($entry['occurred_at']), (array) ($entry['payload'] ?? []), ($entry['offline'] ?? false) ? 'offline' : 'online');
            $results[] = ['id' => $entry['id'], 'ok' => $event->accepted, 'message' => (string) $event->message];
            if ($visit->employee_id === $employee->id) {
                $touched[$visit->uuid] = $visit;
            }
        }

        return response()->json(['results' => $results, 'visits' => collect($touched)->map(fn (HcVisit $visit): array => $cards->card($visit->refresh(), $timezone))->all()]);
    }

    /**
     * @return array{0: string, 1: Employee}
     */
    private function caregiver(Request $request): array
    {
        $tenantId = $this->allow($request, 'homecare.visits.own');
        $employee = Caregiver::forUser($request->user(), $tenantId);
        abort_unless($employee instanceof Employee, 403, 'No caregiver profile in this organisation.');

        return [$tenantId, $employee];
    }

    private function ownVisit(string $tenantId, Employee $employee, string $uuid): HcVisit
    {
        return HcVisit::query()->where('tenant_id', $tenantId)->where('employee_id', $employee->id)->where('uuid', $uuid)->with('client.beneficiary')->firstOrFail();
    }

    private function app(Request $request, string $tenantId, Employee $employee, VisitCards $cards, ScheduleSettings $settings, ?string $selected, ?string $access = null): View
    {
        $setting = $settings->for($tenantId);
        $timezone = $setting->timezone ?? 'UTC';
        $visits = HcVisit::query()->where('tenant_id', $tenantId)->where('employee_id', $employee->id)->where('status', HcVisit::ASSIGNED)
            ->where('starts_at', '>=', now()->subHours(14))->where('starts_at', '<', now()->addDays(7))
            ->with('client.beneficiary', 'type', 'tasks', 'incidents')->orderBy('starts_at')->get();

        return view('home-care::my-visits.app', [
            'initial' => [
                'visits' => $visits->map(fn (HcVisit $visit): array => $cards->card($visit, $timezone))->all(), 'selected' => $selected,
                'generated_at' => now()->toIso8601String(), 'location_mode' => $setting->location_mode, 'user' => (string) $request->user()?->uuid,
                'incident_kinds' => HcVisitIncident::KINDS, 'not_delivered_reasons' => HcVisit::NOT_DELIVERED_REASONS,
                'urls' => [
                    'sync' => route('home-care.my.sync', [], false), 'token' => route('home-care.my.token', [], false), 'sw' => route('home-care.my.sw', [], false),
                    'visit' => url('/home-care/my-visits/visits'),
                ],
            ],
            'access' => $access, 'caregiverName' => mb_trim($employee->first_name.' '.$employee->last_name), 'pending' => HcVisitEvent::query()->where('employee_id', $employee->id)->where('accepted', false)->count(),
        ]);
    }
}
