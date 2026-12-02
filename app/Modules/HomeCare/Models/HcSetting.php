<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * Per organisation scheduling settings: the one timezone every visit is read in, the weekly overtime warning and how far ahead recurring visits are generated.
 */
final class HcSetting extends Model
{
    use BelongsToTenant;
    use HasUuid;

    protected $table = 'hc_settings';

    protected $fillable = ['tenant_id', 'timezone', 'weekly_overtime_minutes', 'window_weeks'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['weekly_overtime_minutes' => 'integer', 'window_weeks' => 'integer'];
    }
}
