<?php

declare(strict_types=1);

namespace App\Modules\HrmsCore\Models\Credentials;

use App\Modules\HrmsCore\Models\Concerns\HasHrmsUuid;
use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Traits\BelongsToTenant;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One credential held by one employee, with its dates and an optional scanned document.
 *
 * @property int $id
 * @property string $uuid
 * @property string $tenant_id
 * @property int $employee_id
 * @property int $credential_type_id
 * @property string|null $reference_number
 * @property CarbonInterface|null $issued_on
 * @property CarbonInterface|null $expires_on
 * @property string|null $document_path
 * @property string|null $document_name
 * @property string|null $verified_by
 * @property CarbonInterface|null $verified_at
 * @property string|null $notes
 */
final class EmployeeCredential extends Model
{
    use BelongsToTenant;
    use HasHrmsUuid;

    public const STATUS_VALID = 'valid';

    public const STATUS_EXPIRING = 'expiring';

    public const STATUS_EXPIRED = 'expired';

    /** Days before expiry when a credential counts as expiring. */
    public const EXPIRING_WITHIN_DAYS = 60;

    protected $table = 'hrms_employee_credentials';

    protected $fillable = [
        'tenant_id', 'employee_id', 'credential_type_id', 'reference_number', 'issued_on', 'expires_on',
        'document_path', 'document_name', 'verified_by', 'verified_at', 'notes',
    ];

    /** @return BelongsTo<Employee, $this> */
    public function employee(): BelongsTo
    {
        return $this->belongsTo(Employee::class);
    }

    /** @return BelongsTo<CredentialType, $this> */
    public function type(): BelongsTo
    {
        return $this->belongsTo(CredentialType::class, 'credential_type_id');
    }

    public function statusOn(?CarbonInterface $day = null): string
    {
        $day = ($day ?? today())->copy()->startOfDay();

        if ($this->expires_on === null) {
            return self::STATUS_VALID;
        }
        if ($this->expires_on->copy()->startOfDay()->lt($day)) {
            return self::STATUS_EXPIRED;
        }

        return $this->expires_on->copy()->startOfDay()->lte($day->copy()->addDays(self::EXPIRING_WITHIN_DAYS))
            ? self::STATUS_EXPIRING
            : self::STATUS_VALID;
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['issued_on' => 'date', 'expires_on' => 'date', 'verified_at' => 'datetime'];
    }
}
