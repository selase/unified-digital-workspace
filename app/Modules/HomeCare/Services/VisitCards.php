<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Services;

use App\Modules\HomeCare\Models\HcCarePlan;
use App\Modules\HomeCare\Models\HcCarePlanTask;
use App\Modules\HomeCare\Models\HcClient;
use App\Modules\HomeCare\Models\HcVisit;
use Illuminate\Support\Collection;

/**
 * The small, phone-safe picture of a visit a caregiver is sent: first name, area, directions, hazards and tasks.
 * It never contains door codes, phone numbers, full addresses or clinical detail, because it is saved on the phone.
 */
final class VisitCards
{
    /** @return array<string, mixed> */
    public function card(HcVisit $visit, string $timezone): array
    {
        $visit->loadMissing('client.beneficiary', 'type', 'tasks', 'incidents');
        $client = $visit->client;
        $start = $visit->starts_at->copy()->timezone($timezone);
        $end = $visit->ends_at->copy()->timezone($timezone);

        return [
            'uuid' => $visit->uuid,
            'starts_at' => $visit->starts_at->toIso8601String(), 'ends_at' => $visit->ends_at->toIso8601String(),
            'date_label' => $start->format('D j M'), 'time_label' => $start->format('H:i').'–'.$end->format('H:i'),
            'client' => $this->firstName((string) $client->beneficiary?->full_name), 'area' => $client->area ?: $client->city,
            'directions' => $client->directions, 'hazards' => collect($client->hazards ?? [])->map(fn (string $key): string => HcClient::HAZARDS[$key] ?? $key)->values()->all(),
            'type' => $visit->type->name, 'state' => $this->state($visit),
            'checked_in_at' => $visit->checked_in_at?->toIso8601String(), 'checked_out_at' => $visit->checked_out_at?->toIso8601String(),
            'note' => $visit->care_note, 'incidents' => $visit->incidents->count(), 'tasks' => $this->tasks($visit)->all(),
        ];
    }

    public function state(HcVisit $visit): string
    {
        return match (true) {
            $visit->outcome === HcVisit::OUTCOME_NOT_DELIVERED => 'not_delivered',
            $visit->outcome === HcVisit::OUTCOME_COMPLETED => 'done',
            $visit->outcome === HcVisit::OUTCOME_IN_PROGRESS => 'in_progress',
            $visit->starts_at->isPast() => 'due',
            default => 'upcoming',
        };
    }

    /** @return Collection<int, array<string, mixed>> */
    private function tasks(HcVisit $visit): Collection
    {
        if ($visit->tasks->isNotEmpty()) {
            $uuids = HcCarePlanTask::query()->whereIn('id', $visit->tasks->pluck('plan_task_id')->filter())->pluck('uuid', 'id');

            return $visit->tasks->map(fn ($task): array => [
                'uuid' => (string) ($uuids[$task->plan_task_id] ?? ''), 'title' => $task->title, 'instructions' => $task->instructions, 'done' => $task->done, 'note' => $task->note,
            ])->filter(fn (array $task): bool => $task['uuid'] !== '')->values();
        }

        $planId = $visit->care_plan_id ?? HcCarePlan::query()->where('client_id', $visit->client_id)->where('status', HcCarePlan::ACTIVE)->value('id');

        return $planId === null ? collect() : HcCarePlanTask::query()->where('plan_id', $planId)->orderBy('sort')->orderBy('id')->get()
            ->map(fn (HcCarePlanTask $task): array => ['uuid' => $task->uuid, 'title' => $task->title, 'instructions' => $task->instructions, 'done' => false, 'note' => null]);
    }

    private function firstName(string $fullName): string
    {
        return explode(' ', mb_trim($fullName))[0] ?: 'Client';
    }
}
