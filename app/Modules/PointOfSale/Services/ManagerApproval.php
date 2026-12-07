<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\PointOfSale\Models\PosStaffPin;
use DomainException;
use Illuminate\Support\Facades\Hash;

/**
 * A manager approves an action on a cashier's screen by typing their PIN. Five wrong PINs lock it for
 * 15 minutes. Call verify() outside any transaction so a failed attempt is still counted.
 */
final class ManagerApproval
{
    public const MAX_ATTEMPTS = 5;

    public const LOCK_MINUTES = 15;

    public function setPin(string $tenantId, User $user, string $pin): PosStaffPin
    {
        if (preg_match('/^\d{4,6}$/', $pin) !== 1) {
            throw new DomainException('Use a PIN of 4 to 6 digits.');
        }

        return PosStaffPin::query()->updateOrCreate(
            ['tenant_id' => $tenantId, 'user_id' => (string) $user->uuid],
            ['pin_hash' => Hash::make($pin), 'failed_attempts' => 0, 'locked_until' => null],
        );
    }

    public function verify(string $tenantId, string $userId, string $pin, string $action): User
    {
        $manager = User::query()->where('uuid', $userId)->first();
        $record = PosStaffPin::query()->where('tenant_id', $tenantId)->where('user_id', $userId)->first();
        if (! $manager instanceof User || ! $record instanceof PosStaffPin) {
            throw new DomainException('That manager has not set a PIN.');
        }
        if ($record->locked_until !== null && $record->locked_until->isFuture()) {
            throw new DomainException('Too many wrong PINs. Try again after '.$record->locked_until->format('H:i').'.');
        }
        if (! Hash::check($pin, (string) $record->pin_hash)) {
            $attempts = (int) $record->failed_attempts + 1;
            $record->update($attempts >= self::MAX_ATTEMPTS
                ? ['failed_attempts' => 0, 'locked_until' => now()->addMinutes(self::LOCK_MINUTES)]
                : ['failed_attempts' => $attempts]);

            throw new DomainException('Wrong PIN.');
        }
        if (! $manager->can('pos.approve')) {
            throw new DomainException($manager->name.' cannot approve this.');
        }

        $record->update(['failed_attempts' => 0, 'locked_until' => null]);
        activity('point-of-sale')->causedBy($manager)->withProperties(['tenant_id' => $tenantId, 'action' => $action])->log('Approved '.str_replace('_', ' ', $action).' at the till');

        return $manager;
    }
}
