<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Models;

use App\Modules\Beneficiaries\Models\BenBeneficiary;
use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The home care side of a client. The person, consent and audit trail live on the linked Beneficiaries record.
 *
 * @property int $id
 * @property string $uuid
 * @property string $tenant_id
 * @property int $beneficiary_id
 * @property string|null $address_line1
 * @property string|null $address_line2
 * @property string|null $area
 * @property string|null $city
 * @property string|null $directions
 * @property string|null $access_instructions Door or gate codes and key safe details; stored encrypted.
 * @property string|null $language
 * @property string|null $care_needs
 * @property list<string>|null $hazards
 * @property string $status
 */
final class HcClient extends Model
{
    use BelongsToTenant;
    use HasUuid;

    public const STATUSES = ['enquiry' => 'Enquiry', 'assessed' => 'Assessed', 'active' => 'Active', 'paused' => 'Paused', 'ended' => 'Ended'];

    public const HAZARDS = [
        'pets' => 'Pets in the home', 'stairs' => 'Stairs or steps', 'smoking' => 'Smoking in the home', 'oxygen' => 'Oxygen in use',
        'no_parking' => 'No parking nearby', 'lone_working' => 'Lone-working risk', 'other' => 'Other hazard (see care needs)',
    ];

    protected $table = 'hc_clients';

    protected $fillable = [
        'tenant_id', 'beneficiary_id', 'address_line1', 'address_line2', 'area', 'city', 'directions', 'access_instructions',
        'language', 'care_needs', 'hazards', 'status',
    ];

    public function fullAddress(): string
    {
        return collect([$this->address_line1, $this->address_line2, $this->area, $this->city])->filter()->implode(', ');
    }

    /** @return BelongsTo<BenBeneficiary, $this> */
    public function beneficiary(): BelongsTo
    {
        return $this->belongsTo(BenBeneficiary::class, 'beneficiary_id');
    }

    /** @return HasMany<HcContact, $this> */
    public function contacts(): HasMany
    {
        return $this->hasMany(HcContact::class, 'client_id');
    }

    /** @return HasMany<HcAssessment, $this> */
    public function assessments(): HasMany
    {
        return $this->hasMany(HcAssessment::class, 'client_id');
    }

    /** @return HasMany<HcCarePlan, $this> */
    public function plans(): HasMany
    {
        return $this->hasMany(HcCarePlan::class, 'client_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['access_instructions' => 'encrypted', 'hazards' => 'array'];
    }
}
