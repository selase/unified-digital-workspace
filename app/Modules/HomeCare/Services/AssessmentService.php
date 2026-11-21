<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Services;

use App\Modules\Beneficiaries\Services\BeneficiaryService;
use App\Modules\HomeCare\Models\HcAssessment;
use App\Modules\HomeCare\Models\HcClient;
use Carbon\CarbonInterface;
use DomainException;

/** Assessments are drafted, then finalised. A finalised assessment is never edited; a change is a new version. */
final class AssessmentService
{
    public function __construct(private readonly BeneficiaryService $beneficiaries) {}

    public function start(HcClient $client, string $type, CarbonInterface $on, ?int $assessorId, ?string $actor): HcAssessment
    {
        if (! array_key_exists($type, HcAssessment::TYPES)) {
            throw new DomainException('Choose the type of assessment.');
        }
        if (HcAssessment::query()->where('client_id', $client->id)->whereNull('finalised_at')->exists()) {
            throw new DomainException('Finish or finalise the open assessment first.');
        }
        $version = (int) HcAssessment::query()->where('client_id', $client->id)->max('version') + 1;

        $assessment = HcAssessment::query()->create([
            'tenant_id' => $client->tenant_id, 'client_id' => $client->id, 'version' => $version, 'type' => $type,
            'assessed_on' => $on->toDateString(), 'assessor_id' => $assessorId, 'answers' => [],
        ]);
        $this->beneficiaries->log($client->tenant_id, $actor, 'assessment_started', $client->beneficiary, 'version '.$version);

        return $assessment;
    }

    /**
     * @param  array<string, array{level?: string, notes?: string|null}>  $answers
     */
    public function save(HcAssessment $assessment, array $answers, ?string $summary, ?CarbonInterface $nextReviewOn): HcAssessment
    {
        $this->assertOpen($assessment);
        $clean = [];
        foreach (HcAssessment::AREAS as $area => $label) {
            $level = $answers[$area]['level'] ?? null;
            if ($level === null || $level === '') {
                continue;
            }
            if (! array_key_exists($level, HcAssessment::LEVELS)) {
                throw new DomainException('Choose a level for: '.mb_strtolower($label).'.');
            }
            $clean[$area] = ['level' => $level, 'notes' => mb_substr((string) ($answers[$area]['notes'] ?? ''), 0, 1000)];
        }
        $assessment->update(['answers' => $clean, 'summary' => $summary, 'next_review_on' => $nextReviewOn?->toDateString()]);

        return $assessment;
    }

    public function finalise(HcAssessment $assessment, ?string $actor): HcAssessment
    {
        $this->assertOpen($assessment);
        if (blank($assessment->summary) || empty($assessment->answers)) {
            throw new DomainException('Answer at least one area and write a summary before finalising.');
        }
        if ($assessment->next_review_on === null) {
            throw new DomainException('Set the date this assessment should next be reviewed.');
        }

        $assessment->update(['finalised_at' => now(), 'finalised_by' => $actor]);
        $client = HcClient::query()->with('beneficiary')->findOrFail($assessment->client_id);
        if ($client->status === 'enquiry') {
            $client->update(['status' => 'assessed']);
        }
        $this->beneficiaries->log($client->tenant_id, $actor, 'assessment_finalised', $client->beneficiary, 'version '.$assessment->version);

        return $assessment->refresh();
    }

    private function assertOpen(HcAssessment $assessment): void
    {
        if ($assessment->isFinal()) {
            throw new DomainException('A finalised assessment cannot be changed. Start a review instead.');
        }
    }
}
