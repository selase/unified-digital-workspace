<?php

declare(strict_types=1);

namespace App\Modules\Payroll\Models;

use App\Traits\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

/**
 * The audit trail of a run: who did what, and when.
 *
 * @property int $run_id
 * @property string|null $actor_id
 * @property string $action
 * @property string|null $detail
 */
final class RunEvent extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $table = 'payroll_run_events';

    protected $fillable = ['tenant_id', 'run_id', 'actor_id', 'action', 'detail', 'created_at'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }
}
