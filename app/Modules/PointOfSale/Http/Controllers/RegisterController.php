<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PointOfSale\Http\Controllers\Concerns\ResolvesPosTenant;
use App\Modules\PointOfSale\Http\Requests\SaveRegisterRequest;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosShift;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class RegisterController extends Controller
{
    use ResolvesPosTenant;

    private const LIMIT_MESSAGE = 'Your plan includes 2 registers.';

    public function index(Request $request): View
    {
        $tenantId = $this->allow($request, 'pos.manage');

        return view('point-of-sale::registers', [
            'registers' => PosRegister::query()->where('tenant_id', $tenantId)->orderByDesc('is_active')->orderBy('name')->get(),
        ]);
    }

    public function store(SaveRegisterRequest $request): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        if ($this->activeCount($tenantId) >= PosRegister::INCLUDED_ACTIVE) {
            return back()->withErrors(['name' => self::LIMIT_MESSAGE])->withInput();
        }
        if (PosRegister::query()->where('tenant_id', $tenantId)->where('name', $request->validated('name'))->exists()) {
            return back()->withErrors(['name' => 'A till with this name already exists.'])->withInput();
        }

        PosRegister::query()->create([
            'tenant_id' => $tenantId,
            'name' => $request->validated('name'),
            'receipt_prefix' => mb_strtoupper((string) $request->validated('receipt_prefix')),
            'is_active' => true,
        ]);

        return back()->with('success', 'Till added.');
    }

    /** Rename a till, change its receipt prefix, or switch it on or off. */
    public function update(SaveRegisterRequest $request, string $register): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        $model = PosRegister::query()->where('tenant_id', $tenantId)->where('uuid', $register)->firstOrFail();
        $activate = $request->boolean('is_active');

        if ($activate && ! $model->is_active && $this->activeCount($tenantId) >= PosRegister::INCLUDED_ACTIVE) {
            return back()->withErrors(['is_active' => self::LIMIT_MESSAGE]);
        }
        if (! $activate && $model->is_active && $model->shifts()->where('status', PosShift::STATUS_OPEN)->exists()) {
            return back()->withErrors(['is_active' => 'Close the open shift on this till before switching it off.']);
        }

        $model->update([
            'name' => $request->validated('name'),
            'receipt_prefix' => mb_strtoupper((string) $request->validated('receipt_prefix')),
            'is_active' => $activate,
        ]);

        return back()->with('success', 'Till saved.');
    }

    private function activeCount(string $tenantId): int
    {
        return PosRegister::query()->where('tenant_id', $tenantId)->where('is_active', true)->count();
    }
}
