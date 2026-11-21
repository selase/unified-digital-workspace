<?php

declare(strict_types=1);

namespace App\Modules\HrmsCore\Models\Credentials;

use App\Modules\HrmsCore\Models\Concerns\HasHrmsUuid;
use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A kind of credential staff can hold: a licence, a background check, a health screening or training.
 *
 * @property int $id
 * @property string $uuid
 * @property string $tenant_id
 * @property string $name
 * @property string $category
 * @property bool $requires_expiry
 * @property bool $is_required Staff without a valid one are not cleared to work.
 * @property bool $is_active
 */
final class CredentialType extends Model
{
    use BelongsToTenant;
    use HasHrmsUuid;

    public const CATEGORIES = [
        'licence' => 'Licence or registration',
        'clearance' => 'Background check or clearance',
        'health' => 'Health screening or vaccination',
        'training' => 'Training or certification',
        'other' => 'Other',
    ];

    /** Common credentials offered as a one-click starting list; none is required until the organisation decides it is. */
    public const STARTER_TYPES = [
        ['name' => 'Professional licence or registration', 'category' => 'licence', 'requires_expiry' => true],
        ['name' => 'Criminal background check', 'category' => 'clearance', 'requires_expiry' => true],
        ['name' => 'TB screening', 'category' => 'health', 'requires_expiry' => true],
        ['name' => 'First aid and CPR', 'category' => 'training', 'requires_expiry' => true],
        ['name' => 'Safeguarding training', 'category' => 'training', 'requires_expiry' => true],
    ];

    protected $table = 'hrms_credential_types';

    protected $fillable = ['tenant_id', 'name', 'category', 'requires_expiry', 'is_required', 'is_active'];

    /** @return HasMany<EmployeeCredential, $this> */
    public function credentials(): HasMany
    {
        return $this->hasMany(EmployeeCredential::class, 'credential_type_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['requires_expiry' => 'boolean', 'is_required' => 'boolean', 'is_active' => 'boolean'];
    }
}
