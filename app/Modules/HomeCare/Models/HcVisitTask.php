<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/**
 * One care task to do on one visit, copied from the client's care plan when the caregiver checks in.
 */
final class HcVisitTask extends Model
{
    use BelongsToTenant;
    use HasUuid;

    protected $table = 'hc_visit_tasks';

    protected $fillable = ['tenant_id', 'visit_id', 'plan_task_id', 'category', 'title', 'instructions', 'done', 'note', 'done_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['done' => 'boolean', 'done_at' => 'datetime'];
    }
}
