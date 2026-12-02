<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * A client prefers, or must not be sent, a particular caregiver.
 */
final class HcClientPreference extends Model
{
    use BelongsToTenant;
    use HasUuid;

    public const PREFERRED = 'preferred';

    public const AVOID = 'avoid';

    protected $table = 'hc_client_preferences';

    protected $fillable = ['tenant_id', 'client_id', 'employee_id', 'kind'];
}
