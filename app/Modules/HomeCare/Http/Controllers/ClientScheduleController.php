<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\HomeCare\Models\HcClientPreference;
use App\Modules\HomeCare\Models\HcClientScheduling;
use App\Modules\HomeCare\Services\ScheduleSetup;
use App\Modules\HomeCare\Support\ResolvesHomeCareTenant;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class ClientScheduleController extends Controller
{
    use ResolvesHomeCareTenant;

    public function preferences(Request $request, string $client, ScheduleSetup $setup): RedirectResponse
    {
        $tenantId = $this->allow($request, 'homecare.schedule.manage');
        $model = $this->clientFor($tenantId, $client);
        $data = $request->validate([
            'pref' => ['nullable', 'array'], 'pref.*' => ['nullable', 'in:,preferred,avoid'],
            'preferred_caregiver_gender' => ['nullable', 'in:male,female'],
        ]);

        $choices = collect($data['pref'] ?? [])->filter()->mapWithKeys(fn (string $kind, int|string $id): array => [$setup->employee($tenantId, (int) $id)->id => $kind]);
        $preferred = $choices->filter(fn (string $kind): bool => $kind === HcClientPreference::PREFERRED)->keys();
        $avoid = $choices->filter(fn (string $kind): bool => $kind === HcClientPreference::AVOID)->keys();

        HcClientPreference::query()->where('client_id', $model->id)->delete();
        foreach ($preferred as $employeeId) {
            HcClientPreference::query()->create(['tenant_id' => $tenantId, 'client_id' => $model->id, 'employee_id' => $employeeId, 'kind' => HcClientPreference::PREFERRED]);
        }
        foreach ($avoid as $employeeId) {
            HcClientPreference::query()->create(['tenant_id' => $tenantId, 'client_id' => $model->id, 'employee_id' => $employeeId, 'kind' => HcClientPreference::AVOID]);
        }
        HcClientScheduling::query()->updateOrCreate(['tenant_id' => $tenantId, 'client_id' => $model->id], ['preferred_caregiver_gender' => $data['preferred_caregiver_gender'] ?? null]);

        return back()->with('success', 'Scheduling preferences saved.');
    }
}
