<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\HomeCare\Http\Requests\Visits\ReviewActionRequest;
use App\Modules\HomeCare\Models\HcVisit;
use App\Modules\HomeCare\Models\HcVisitEvent;
use App\Modules\HomeCare\Models\HcVisitIncident;
use App\Modules\HomeCare\Services\ScheduleSettings;
use App\Modules\HomeCare\Services\VisitReviewService;
use App\Modules\HomeCare\Services\VisitService;
use App\Modules\HomeCare\Support\ResolvesHomeCareTenant;
use DomainException;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class VisitReviewController extends Controller
{
    use ResolvesHomeCareTenant;

    public function index(Request $request, VisitReviewService $review, ScheduleSettings $settings): View
    {
        $tenantId = $this->allow($request, 'homecare.visits.review');
        $visits = HcVisit::query()->where('tenant_id', $tenantId)->where('review_status', HcVisit::REVIEW_NEEDS)
            ->with('client.beneficiary:id,full_name', 'type:id,name', 'employee:id,tenant_id,first_name,last_name,user_id')->orderBy('starts_at')->get();

        return view('home-care::review.index', [
            'visits' => $visits, 'timezone' => $settings->for($tenantId)->timezone ?? 'UTC',
            'ownIds' => $visits->filter(fn (HcVisit $visit): bool => $review->isOwnVisit($visit, $request->user()))->pluck('id')->all(),
            'unmatched' => HcVisitEvent::query()->where('tenant_id', $tenantId)->where('accepted', false)->where('created_at', '>=', now()->subDays(30))
                ->with('employee:id,tenant_id,first_name,last_name', 'visit.client.beneficiary:id,full_name')->latest('id')->limit(50)->get(),
            'incidents' => HcVisitIncident::query()->where('tenant_id', $tenantId)->whereIn('status', [HcVisitIncident::OPEN, HcVisitIncident::ACKNOWLEDGED])
                ->with('visit.client.beneficiary:id,full_name', 'visit.employee:id,tenant_id,first_name,last_name,user_id')->orderBy('reported_at')->get(),
        ]);
    }

    public function show(Request $request, string $visit, VisitReviewService $review, ScheduleSettings $settings): View
    {
        $tenantId = $this->allow($request, 'homecare.visits.review');
        $model = HcVisit::query()->where('tenant_id', $tenantId)->where('uuid', $visit)->with(['client.beneficiary', 'type', 'employee', 'tasks', 'incidents', 'events.employee'])->firstOrFail();

        return view('home-care::review.show', ['visit' => $model, 'timezone' => $settings->for($tenantId)->timezone ?? 'UTC', 'ownVisit' => $review->isOwnVisit($model, $request->user())]);
    }

    public function approve(ReviewActionRequest $request, string $visit, VisitReviewService $review): RedirectResponse
    {
        return $this->attempt(fn () => $review->approve($this->visitFor($request, $visit), $request->user(), $request->validated('note')), 'Visit approved.');
    }

    public function adjust(ReviewActionRequest $request, string $visit, VisitReviewService $review): RedirectResponse
    {
        return $this->attempt(fn () => $review->adjust($this->visitFor($request, $visit), $request->user(), (int) $request->validated('minutes'), (string) $request->validated('note')), 'Visit adjusted and approved.');
    }

    public function reject(ReviewActionRequest $request, string $visit, VisitReviewService $review): RedirectResponse
    {
        return $this->attempt(fn () => $review->reject($this->visitFor($request, $visit), $request->user(), (string) $request->validated('note')), 'Visit rejected.');
    }

    public function reopen(ReviewActionRequest $request, string $visit, VisitReviewService $review): RedirectResponse
    {
        return $this->attempt(fn () => $review->reopen($this->visitFor($request, $visit), $request->user()), 'Visit reopened for review.');
    }

    public function manual(ReviewActionRequest $request, string $visit, VisitReviewService $review, VisitService $visits): RedirectResponse
    {
        $model = $this->visitFor($request, $visit);
        $date = (string) $request->validated('date');

        return $this->attempt(fn () => $review->recordByHand(
            $model, $request->user(), $visits->localTime($model->tenant_id, $date, (string) $request->validated('in_time')), $visits->localTime($model->tenant_id, $date, (string) $request->validated('out_time')),
            (string) $request->validated('reason'),
        ), 'Visit recorded by hand and approved.');
    }

    public function acknowledgeIncident(ReviewActionRequest $request, string $incident, VisitReviewService $review): RedirectResponse
    {
        return $this->attempt(fn () => $review->acknowledgeIncident($this->incidentFor($request, $incident), $request->user()), 'Incident acknowledged.');
    }

    public function closeIncident(ReviewActionRequest $request, string $incident, VisitReviewService $review): RedirectResponse
    {
        return $this->attempt(fn () => $review->closeIncident($this->incidentFor($request, $incident), $request->user(), (string) $request->validated('note')), 'Incident closed.');
    }

    private function visitFor(Request $request, string $uuid): HcVisit
    {
        return HcVisit::query()->where('tenant_id', $this->tenantId($request))->where('uuid', $uuid)->with('client.beneficiary')->firstOrFail();
    }

    private function incidentFor(Request $request, string $uuid): HcVisitIncident
    {
        return HcVisitIncident::query()->where('tenant_id', $this->tenantId($request))->where('uuid', $uuid)->with('visit.client.beneficiary')->firstOrFail();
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
