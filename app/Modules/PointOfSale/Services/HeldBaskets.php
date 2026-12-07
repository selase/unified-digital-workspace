<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Services;

use App\Models\User;
use App\Modules\PointOfSale\Models\PosHeldBasket;
use App\Modules\PointOfSale\Models\PosRegister;
use DomainException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Baskets parked on a till while the cashier serves someone else. Taking one back removes it. */
final class HeldBaskets
{
    public const MAX_PER_REGISTER = 20;

    /** @param  array<string, mixed>  $payload */
    public function hold(PosRegister $register, User $user, string $label, array $payload): PosHeldBasket
    {
        if (PosHeldBasket::query()->where('register_id', $register->id)->count() >= self::MAX_PER_REGISTER) {
            throw new DomainException('This till already has '.self::MAX_PER_REGISTER.' baskets on hold. Finish or clear one first.');
        }

        return PosHeldBasket::query()->create([
            'tenant_id' => $register->tenant_id,
            'register_id' => $register->id,
            'user_id' => (string) $user->uuid,
            'label' => mb_trim($label) !== '' ? mb_substr(mb_trim($label), 0, 80) : 'Basket '.now()->format('H:i'),
            'payload' => $payload,
        ]);
    }

    /** @return Collection<int, PosHeldBasket> */
    public function list(PosRegister $register): Collection
    {
        return PosHeldBasket::query()->where('register_id', $register->id)->latest('id')->get();
    }

    /** Returns the parked basket and removes it, so two cashiers cannot both take it. */
    public function take(PosRegister $register, string $uuid): ?PosHeldBasket
    {
        return DB::connection('tenant')->transaction(function () use ($register, $uuid): ?PosHeldBasket {
            $held = PosHeldBasket::query()->where('register_id', $register->id)->where('uuid', $uuid)->lockForUpdate()->first();
            $held?->delete();

            return $held;
        });
    }
}
