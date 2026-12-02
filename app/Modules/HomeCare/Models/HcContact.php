<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Models;

use App\Traits\BelongsToTenant;
use App\Traits\HasUuid;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A family member, emergency contact or doctor for a client.
 *
 * @property int $id
 * @property int $client_id
 * @property string $name
 * @property string|null $relationship
 * @property string|null $phone
 * @property string|null $email
 * @property bool $is_emergency
 * @property bool $may_receive_updates
 */
final class HcContact extends Model
{
    use BelongsToTenant;
    use HasUuid;

    protected $table = 'hc_contacts';

    protected $fillable = ['tenant_id', 'client_id', 'name', 'relationship', 'phone', 'email', 'is_emergency', 'may_receive_updates'];

    /** @return BelongsTo<HcClient, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(HcClient::class, 'client_id');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_emergency' => 'boolean', 'may_receive_updates' => 'boolean'];
    }
}
