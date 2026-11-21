<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Services;

use App\Modules\Beneficiaries\Services\BeneficiaryService;
use App\Modules\HomeCare\Models\HcCarePlan;
use App\Modules\HomeCare\Models\HcCarePlanTask;
use App\Modules\HomeCare\Models\HcClient;
use Carbon\CarbonInterface;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Care plans are versioned. A draft is edited freely; approving it makes it the active plan and retires the previous one. */
final class CarePlanService
{
    public function __construct(private readonly BeneficiaryService $beneficiaries) {}

    /** Starts a draft. When the client already has an active plan, the draft begins as a copy of it. */
    public function draft(HcClient $client, ?string $actor): HcCarePlan
    {
        if (HcCarePlan::query()->where('client_id', $client->id)->where('status', HcCarePlan::DRAFT)->exists()) {
            throw new DomainException('There is already a draft care plan. Finish or approve it first.');
        }

        return DB::transaction(function () use ($client, $actor): HcCarePlan {
            $active = HcCarePlan::query()->where('client_id', $client->id)->where('status', HcCarePlan::ACTIVE)->with('tasks')->first();
            $plan = HcCarePlan::query()->create([
                'tenant_id' => $client->tenant_id, 'client_id' => $client->id, 'status' => HcCarePlan::DRAFT,
                'version' => (int) HcCarePlan::query()->where('client_id', $client->id)->max('version') + 1,
                'goals' => $active?->goals,
            ]);
            foreach ($active?->tasks ?? [] as $task) {
                $this->copyTask($plan, $task);
            }
            $this->beneficiaries->log($client->tenant_id, $actor, 'care_plan_drafted', $client->beneficiary, 'version '.$plan->version);

            return $plan;
        });
    }

    public function update(HcCarePlan $plan, ?string $goals, ?CarbonInterface $startOn, ?CarbonInterface $reviewOn): HcCarePlan
    {
        $this->assertDraft($plan);
        if ($startOn !== null && $reviewOn !== null && $reviewOn->lt($startOn)) {
            throw new DomainException('The review date cannot be before the plan starts.');
        }
        $plan->update(['goals' => $goals, 'start_on' => $startOn?->toDateString(), 'review_on' => $reviewOn?->toDateString()]);

        return $plan;
    }

    public function addTask(HcCarePlan $plan, string $category, string $title, ?string $instructions, string $frequency): HcCarePlanTask
    {
        $this->assertDraft($plan);
        if (! array_key_exists($category, HcCarePlanTask::CATEGORIES)) {
            throw new DomainException('Choose a task category from the list.');
        }

        return HcCarePlanTask::query()->create([
            'tenant_id' => $plan->tenant_id, 'plan_id' => $plan->id, 'category' => $category, 'title' => $title,
            'instructions' => $instructions, 'frequency' => $frequency !== '' ? $frequency : 'Every visit',
            'sort' => (int) HcCarePlanTask::query()->where('plan_id', $plan->id)->max('sort') + 1,
        ]);
    }

    public function removeTask(HcCarePlan $plan, HcCarePlanTask $task): void
    {
        $this->assertDraft($plan);
        if ($task->plan_id !== $plan->id) {
            throw new DomainException('That task belongs to another plan.');
        }
        $task->delete();
    }

    public function approve(HcCarePlan $plan, ?string $actor): HcCarePlan
    {
        $this->assertDraft($plan);
        if (! $plan->tasks()->exists()) {
            throw new DomainException('Add at least one task before approving the plan.');
        }
        if ($plan->start_on === null || $plan->review_on === null) {
            throw new DomainException('Set when the plan starts and when it is next reviewed.');
        }

        return DB::transaction(function () use ($plan, $actor): HcCarePlan {
            HcCarePlan::query()->where('client_id', $plan->client_id)->where('status', HcCarePlan::ACTIVE)->update(['status' => HcCarePlan::SUPERSEDED]);
            $plan->update(['status' => HcCarePlan::ACTIVE, 'approved_by' => $actor, 'approved_at' => now()]);

            $client = HcClient::query()->with('beneficiary')->findOrFail($plan->client_id);
            if (in_array($client->status, ['enquiry', 'assessed'], true)) {
                $client->update(['status' => 'active']);
            }
            $this->beneficiaries->log($client->tenant_id, $actor, 'care_plan_approved', $client->beneficiary, 'version '.$plan->version);

            return $plan->refresh();
        });
    }

    private function copyTask(HcCarePlan $plan, HcCarePlanTask $task): void
    {
        HcCarePlanTask::query()->create([
            'tenant_id' => $plan->tenant_id, 'plan_id' => $plan->id, 'category' => $task->category, 'title' => $task->title,
            'instructions' => $task->instructions, 'frequency' => $task->frequency, 'sort' => $task->sort,
        ]);
    }

    private function assertDraft(HcCarePlan $plan): void
    {
        if ($plan->status !== HcCarePlan::DRAFT) {
            throw new DomainException('Only a draft care plan can be changed. Start a new version to make changes.');
        }
    }
}
