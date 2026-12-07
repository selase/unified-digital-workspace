<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;

/** A group of items on the till, shown as a tab. */
final class PosCategory extends Model
{
    use BelongsToTenant;
    use HasUuid;

    protected $table = 'pos_categories';

    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['position' => 'integer'];
    }
}
