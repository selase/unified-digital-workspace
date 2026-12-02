<?php

declare(strict_types=1);

namespace App\Modules\HomeCare\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Modules\HomeCare\Http\Requests\Schedule\ManageScheduleRequest;
use App\Modules\HomeCare\Models\HcAvailability;
use App\Modules\HomeCare\Models\HcAvailabilityException;
use App\Modules\HomeCare\Models\HcCaregiver;
use App\Modules\HomeCare\Models\HcEmployeeSkill;
use App\Modules\HomeCare\Models\HcSkill;
use App\Modules\HomeCare\Models\HcVisitType;
use App\Modules\HomeCare\Services\ScheduleSettings;
use App\Modules\HomeCare\Services\ScheduleSetup;
use App\Modules\HomeCare\Support\ResolvesHomeCareTenant;
use App\Modules\HrmsCore\Models\Credentials\CredentialType;
use App\Modules\HrmsCore\Models\Employees\Employee;
use DateTimeZone;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

final class ScheduleSetupController extends Controller
{
    use ResolvesHomeCareTenant;

    public function index(Request $request, ScheduleSettings $settings): View
    {
        $tenantId = $this->allow($request, 'homecare.schedule.view');

        $linkedUsers = User::query()->whereIn('id', Employee::query()->where('tenant_id', $tenantId)->whereNotNull('user_id')->pluck('user_id'))->get()->keyBy('id');

        return view('home-care::schedule.setup', [
            'settings' => $settings->for($tenantId),
            'timezones' => DateTimeZone::listIdentifiers(),
            'types' => HcVisitType::query()->where('tenant_id', $tenantId)->orderBy('name')->get(),
            'skills' => HcSkill::query()->where('tenant_id', $tenantId)->orderBy('name')->get(),
            'credentialTypes' => CredentialType::query()->where('tenant_id', $tenantId)->where('is_active', true)->orderBy('name')->get(),
            'caregivers' => HcCaregiver::query()->where('tenant_id', $tenantId)->with('employee:id,tenant_id,first_name,last_name,user_id')->get(),
            'employees' => Employee::query()->where('tenant_id', $tenantId)->where('is_active', true)->orderBy('first_name')->get(['id', 'tenant_id', 'first_name', 'last_name']),
            'employeeSkills' => HcEmployeeSkill::query()->where('tenant_id', $tenantId)->get()->groupBy('employee_id'),
            'availability' => HcAvailability::query()->where('tenant_id', $tenantId)->orderBy('weekday')->orderBy('starts_at')->get()->groupBy('employee_id'),
            'exceptions' => HcAvailabilityException::query()->where('tenant_id', $tenantId)->whereDate('on_date', '>=', today())->orderBy('on_date')->get()->groupBy('employee_id'),
            'canManage' => (bool) $request->user()?->can('homecare.schedule.manage'),
            'linkedUsers' => $linkedUsers,
            'appRoleUserIds' => $this->usersWithAppRole($tenantId, $linkedUsers),
        ]);
    }

    public function save(ManageScheduleRequest $request, ScheduleSetup $setup): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        $data = $request->validated();

        match ($request->input('form')) {
            'settings' => $setup->saveSettings($tenantId, $data),
            'type' => $this->saveType($request, $setup, $tenantId, $data),
            'skill' => $setup->addSkill($tenantId, $data['name']),
            'caregiver' => $setup->setCaregiver($tenantId, (int) $data['employee_id'], $request->boolean('is_active')),
            'visit_settings' => $setup->saveVisitSettings($tenantId, $data),
            'caregiver_access' => $setup->setCaregiverAccess($tenantId, (int) $data['employee_id'], $request->boolean('grant')),
            'employee_skills' => $setup->setEmployeeSkills($tenantId, (int) $data['employee_id'], array_map('intval', $data['skill_ids'] ?? [])),
            'availability' => $setup->addAvailability($tenantId, (int) $data['employee_id'], (int) $data['weekday'], $data['starts_at'], $data['ends_at']),
            default => $setup->addException($tenantId, (int) $data['employee_id'], $data['on_date'], $request->boolean('is_available'), $data['starts_at'] ?? null, $data['ends_at'] ?? null, $data['reason'] ?? null),
        };

        return back()->with('success', 'Saved.');
    }

    public function destroy(Request $request, string $kind, string $uuid, ScheduleSetup $setup): RedirectResponse
    {
        $tenantId = $this->allow($request, 'homecare.schedule.manage');
        $model = match ($kind) {
            'skill' => HcSkill::class, 'availability' => HcAvailability::class, 'exception' => HcAvailabilityException::class, default => abort(404),
        };
        $record = $model::query()->where('tenant_id', $tenantId)->where('uuid', $uuid)->firstOrFail();
        $record instanceof HcSkill ? $setup->removeSkill($record) : $record->delete();

        return back()->with('success', 'Removed.');
    }

    /**
     * @param  Collection<int, User>  $linkedUsers
     * @return list<int>
     */
    private function usersWithAppRole(string $tenantId, Collection $linkedUsers): array
    {
        setPermissionsTeamId($tenantId);

        return $linkedUsers->filter(fn (User $user): bool => $user->hasRole('Caregiver'))->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();
    }

    /** @param array<string, mixed> $data */
    private function saveType(Request $request, ScheduleSetup $setup, string $tenantId, array $data): void
    {
        $type = $request->filled('type_uuid') ? HcVisitType::query()->where('tenant_id', $tenantId)->where('uuid', (string) $request->input('type_uuid'))->firstOrFail() : null;
        $setup->saveVisitType($tenantId, [...$data, 'is_active' => $request->boolean('is_active', true)], $type);
    }
}
