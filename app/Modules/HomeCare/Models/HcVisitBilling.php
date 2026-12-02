<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * Records that a visit was put on an invoice, with the quantity and price it was billed at. Voiding the invoice frees the visit.
 */
final class HcVisitBilling extends Model
{
    use BelongsToTenant;
    use HasUuid;

    protected $table = 'hc_visit_billing';

    protected $fillable = ['tenant_id', 'visit_id', 'invoice_id', 'rate_id', 'quantity_thousandths', 'unit_price', 'amount'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['quantity_thousandths' => 'integer', 'unit_price' => 'integer', 'amount' => 'integer'];
    }
}
