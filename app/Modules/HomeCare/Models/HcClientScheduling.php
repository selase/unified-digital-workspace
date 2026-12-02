<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * Scheduling preferences that belong to the client rather than a caregiver.
 */
final class HcClientScheduling extends Model
{
    use BelongsToTenant;
    use HasUuid;

    protected $table = 'hc_client_scheduling';

    protected $fillable = ['tenant_id', 'client_id', 'preferred_caregiver_gender'];
}
