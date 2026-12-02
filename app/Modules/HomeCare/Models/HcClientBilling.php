<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * Who is invoiced for a client's care: a Finance contact, with an optional reference such as a funder's authorisation number.
 */
final class HcClientBilling extends Model
{
    use BelongsToTenant;
    use HasUuid;

    protected $table = 'hc_client_billing';

    protected $fillable = ['tenant_id', 'client_id', 'contact_id', 'reference'];
}
