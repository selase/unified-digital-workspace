<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\HomeCare\Http\Requests\SaveAssessmentRequest;
use App\Modules\HomeCare\Http\Requests\StartAssessmentRequest;
use App\Modules\HomeCare\Models\HcAssessment;
use App\Modules\HomeCare\Services\AssessmentService;
use App\Modules\HomeCare\Support\ResolvesHomeCareTenant;
use App\Modules\HrmsCore\Models\Employees\Employee;
use Carbon\Carbon;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class AssessmentController extends Controller
{
    use ResolvesHomeCareTenant;

    public function start(StartAssessmentRequest $request, string $client, AssessmentService $assessments): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        $model = $this->clientFor($tenantId, $client);
        $assessorId = $request->filled('assessor_id') ? Employee::query()->where('tenant_id', $tenantId)->findOrFail($request->integer('assessor_id'))->id : null;

        try {
            $assessments->start($model, $request->validated('type'), Carbon::parse($request->validated('assessed_on')), $assessorId, $this->actorId($request));
        } catch (DomainException $error) {
            return back()->withInput()->with('error', $error->getMessage());
        }

        return back()->with('success', 'Assessment started. Fill in the areas, then finalise it.');
    }

    public function save(SaveAssessmentRequest $request, string $assessment, AssessmentService $assessments): RedirectResponse
    {
        try {
            $assessments->save(
                $this->assessmentFor($request, $assessment), (array) $request->validated('answers', []), $request->validated('summary'),
                $request->filled('next_review_on') ? Carbon::parse($request->validated('next_review_on')) : null,
            );
        } catch (DomainException $error) {
            return back()->withInput()->with('error', $error->getMessage());
        }

        return back()->with('success', 'Assessment saved.');
    }

    public function finalise(Request $request, string $assessment, AssessmentService $assessments): RedirectResponse
    {
        abort_unless($request->user()?->can('homecare.clinical'), 403);

        try {
            $assessments->finalise($this->assessmentFor($request, $assessment), $this->actorId($request));
        } catch (DomainException $error) {
            return back()->with('error', $error->getMessage());
        }

        return back()->with('success', 'Assessment finalised. It can no longer be edited; start a review to record changes.');
    }

    private function assessmentFor(Request $request, string $uuid): HcAssessment
    {
        return HcAssessment::query()->where('tenant_id', $this->tenantId($request))->where('uuid', $uuid)->firstOrFail();
    }
}
