<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Services;

use App\Modules\Beneficiaries\Services\BeneficiaryService;
use App\Modules\HomeCare\Models\HcClient;
use App\Modules\HomeCare\Models\HcContact;
use DomainException;
use Illuminate\Support\Facades\DB;

/**
 * Registers and maintains home care clients. The person is a Beneficiaries record, so consent, anonymisation and the
 * access log work exactly as they do elsewhere; this adds where they live, how to get in and what they need.
 */
final class ClientService
{
    public function __construct(private readonly BeneficiaryService $beneficiaries) {}

    /**
     * @param  array{date_of_birth?: string|null, gender?: string|null, phone?: string|null}  $person
     * @param  array<string, mixed>  $profile
     */
    public function create(string $tenantId, string $fullName, array $person, array $profile, ?string $actor): HcClient
    {
        return DB::connection('tenant')->transaction(function () use ($tenantId, $fullName, $person, $profile, $actor): HcClient {
            $beneficiary = $this->beneficiaries->register($tenantId, $fullName, [...$person, 'programme' => 'Home care'], $actor);

            return HcClient::query()->create([...$profile, 'tenant_id' => $tenantId, 'beneficiary_id' => $beneficiary->id, 'status' => 'enquiry']);
        });
    }

    /**
     * @param  array<string, mixed>  $profile
     */
    public function updateProfile(HcClient $client, array $profile, bool $mayChangeAccessCodes, ?string $actor): HcClient
    {
        if (! $mayChangeAccessCodes) {
            unset($profile['access_instructions']);
        }
        $client->update($profile);
        $this->beneficiaries->log($client->tenant_id, $actor, 'updated', $client->beneficiary, 'home care profile');

        return $client;
    }

    public function setStatus(HcClient $client, string $status, ?string $actor): HcClient
    {
        if (! array_key_exists($status, HcClient::STATUSES)) {
            throw new DomainException('Choose a status from the list.');
        }
        $client->update(['status' => $status]);
        $this->beneficiaries->log($client->tenant_id, $actor, 'status_changed', $client->beneficiary, $status);
        if (in_array($status, ['paused', 'ended'], true)) {
            app(VisitService::class)->pauseClient($client);
        }
        if ($status === 'active') {
            app(ScheduleGenerator::class)->generateForClient($client->refresh());
        }

        return $client;
    }

    /**
     * @param  array{name: string, relationship?: string|null, phone?: string|null, email?: string|null, is_emergency?: bool, may_receive_updates?: bool}  $data
     */
    public function addContact(HcClient $client, array $data): HcContact
    {
        return HcContact::query()->create([...$data, 'tenant_id' => $client->tenant_id, 'client_id' => $client->id]);
    }

    public function removeContact(HcClient $client, HcContact $contact): void
    {
        if ($contact->client_id !== $client->id) {
            throw new DomainException('That contact belongs to another client.');
        }
        $contact->delete();
    }
}
