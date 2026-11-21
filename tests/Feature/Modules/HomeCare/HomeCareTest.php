<?php

declare(strict_types=1);

use App\Models\AlertRule;
use App\Models\Tenant;
use App\Models\TenantFeature;
use App\Models\User;
use App\Modules\Beneficiaries\Models\BenAccessLog;
use App\Modules\HomeCare\Models\HcAssessment;
use App\Modules\HomeCare\Models\HcCarePlan;
use App\Modules\HomeCare\Models\HcClient;
use App\Modules\HomeCare\Services\AssessmentService;
use App\Modules\HomeCare\Services\CarePlanService;
use App\Modules\HomeCare\Services\ClientService;
use App\Modules\HomeCare\Services\ReviewAlerts;
use App\Modules\HrmsCore\Models\Employees\Employee;
use App\Services\Alerts\AlertEvent;
use App\Services\ModuleManager;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantDatabaseManager;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;

/**
 * @param  list<string>|null  $only
 * @return array{0: User, 1: Tenant}
 */
function createHomeCareContext(?array $only = null): array
{
    $user = User::factory()->create();
    $tenant = setActiveTenantForTest($user);
    Session::put('active_tenant_id', $tenant->id);
    setPermissionsTeamId($tenant->id);
    app(TenantContext::class)->setTenant($tenant);

    $permissions = config('modules.home-care.permissions');
    foreach ($permissions as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web'], ['category' => 'home-care', 'uuid' => (string) Str::uuid()]);
    }
    $user->givePermissionTo($only ?? $permissions);

    app(TenantDatabaseManager::class)->configure($tenant);
    foreach (['beneficiaries', 'hrms-core', 'home-care'] as $slug) {
        TenantFeature::query()->create(['tenant_id' => $tenant->id, 'feature_key' => 'module-'.$slug, 'enabled' => true, 'meta' => ['source' => 'complimentary']]);
        app(ModuleManager::class)->enableForTenant($slug, $tenant);
    }
    Artisan::call('migrate', ['--database' => 'tenant', '--path' => app_path('Modules/Beneficiaries/Database/Migrations'), '--realpath' => true, '--force' => true]);

    return [$user, $tenant];
}

function homeCareClient(Tenant $tenant, string $name = 'Esi Boateng'): HcClient
{
    return app(ClientService::class)->create($tenant->id, $name, ['phone' => '0244000000'], ['address_line1' => '12 Palm Road', 'area' => 'Osu', 'city' => 'Accra', 'care_needs' => 'Help with washing'], null);
}

function finalAssessment(HcClient $client, string $reviewOn = '2027-05-01'): HcAssessment
{
    $service = app(AssessmentService::class);
    $assessment = $service->start($client, 'initial', Carbon::parse('2026-11-22'), null, null);
    $service->save($assessment, ['personal_care' => ['level' => 'some_help', 'notes' => 'Needs help in the shower']], 'Needs morning support.', Carbon::parse($reviewOn));

    return $service->finalise($assessment->refresh(), null);
}

describe('Clients', function (): void {
    test('adding a client registers a Beneficiaries record and logs it', function (): void {
        [$user, $tenant] = createHomeCareContext();

        $this->actingAs($user)->post(route('home-care.clients.store'), [
            'full_name' => 'Esi Boateng', 'phone' => '0244000000', 'date_of_birth' => '1942-03-02', 'address_line1' => '12 Palm Road', 'area' => 'Osu', 'hazards' => ['pets', 'stairs'],
        ])->assertRedirect();

        $client = HcClient::query()->with('beneficiary')->firstOrFail();
        expect($client->status)->toBe('enquiry')->and($client->hazards)->toBe(['pets', 'stairs'])
            ->and($client->beneficiary->full_name)->toBe('Esi Boateng')->and($client->beneficiary->reference)->toStartWith('BEN-')->and($client->beneficiary->programme)->toBe('Home care')
            ->and(BenAccessLog::query()->where('beneficiary_id', $client->beneficiary_id)->where('action', 'registered')->exists())->toBeTrue();
        $this->actingAs($user)->get(route('home-care.index'))->assertSee('Esi Boateng');
    });

    test('screens need the right permission', function (): void {
        [$user, $tenant] = createHomeCareContext(['homecare.view']);
        $client = homeCareClient($tenant);

        $this->actingAs($user)->get(route('home-care.index'))->assertOk();
        $this->actingAs($user)->post(route('home-care.clients.store'), ['full_name' => 'X'])->assertForbidden();
        $this->actingAs($user)->put(route('home-care.clients.update', $client->uuid), ['area' => 'Cantonments'])->assertForbidden();
        $this->actingAs($user)->post(route('home-care.clients.contacts.store', $client->uuid), ['name' => 'A', 'phone' => '1'])->assertForbidden();
        $this->actingAs($user)->post(route('home-care.plans.draft', $client->uuid))->assertForbidden();
        $this->actingAs($user)->post(route('home-care.assessments.start', $client->uuid), ['type' => 'initial', 'assessed_on' => '2026-11-22'])->assertForbidden();
    });

    test('opening a client is logged and clinical sections are hidden without the clinical permission', function (): void {
        [$user, $tenant] = createHomeCareContext(['homecare.view', 'homecare.manage']);
        $client = homeCareClient($tenant);

        $this->actingAs($user)->get(route('home-care.clients.show', $client->uuid))->assertOk()->assertSee('Esi Boateng')->assertDontSee('Start assessment')->assertDontSee('Start a care plan');
        expect(BenAccessLog::query()->where('beneficiary_id', $client->beneficiary_id)->where('action', 'viewed')->count())->toBe(1);

        $user->givePermissionTo('homecare.clinical');
        $this->actingAs($user)->get(route('home-care.clients.show', $client->uuid))->assertSee('Start assessment')->assertSee('Start a care plan');
    });

    test('access codes are encrypted and only people with the sensitive permission can change or see them', function (): void {
        [$user, $tenant] = createHomeCareContext(['homecare.view', 'homecare.manage']);
        $client = homeCareClient($tenant);

        $this->actingAs($user)->put(route('home-care.clients.update', $client->uuid), ['area' => 'Cantonments', 'access_instructions' => 'Gate code 4455'])->assertSessionHas('success');
        expect($client->refresh()->access_instructions)->toBeNull()->and($client->area)->toBe('Cantonments');

        $user->givePermissionTo('homecare.sensitive');
        $this->actingAs($user)->put(route('home-care.clients.update', $client->uuid), ['access_instructions' => 'Gate code 4455'])->assertSessionHas('success');
        expect($client->refresh()->access_instructions)->toBe('Gate code 4455')
            ->and(DB::table('hc_clients')->where('id', $client->id)->value('access_instructions'))->not->toContain('4455');
        $this->actingAs($user)->get(route('home-care.clients.show', $client->uuid))->assertSee('Gate code 4455');

        $user->revokePermissionTo('homecare.sensitive');
        app(Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();
        $this->actingAs($user->fresh())->get(route('home-care.clients.show', $client->uuid))->assertDontSee('Gate code 4455');
    });

    test('contacts need a phone or email, and only the client\'s own contact can be removed', function (): void {
        [$user, $tenant] = createHomeCareContext();
        $client = homeCareClient($tenant);
        $other = homeCareClient($tenant, 'Kofi Asare');

        $this->actingAs($user)->post(route('home-care.clients.contacts.store', $client->uuid), ['name' => 'Ama'])->assertSessionHasErrors('phone');
        $this->actingAs($user)->post(route('home-care.clients.contacts.store', $client->uuid), ['name' => 'Ama', 'relationship' => 'Daughter', 'phone' => '0200000000', 'is_emergency' => 1, 'may_receive_updates' => 1])->assertSessionHas('success');
        $contact = $client->contacts()->firstOrFail();
        expect($contact->is_emergency)->toBeTrue()->and($contact->may_receive_updates)->toBeTrue();

        $this->actingAs($user)->delete(route('home-care.clients.contacts.destroy', [$other->uuid, $contact->uuid]))->assertSessionHas('error');
        expect($client->contacts()->count())->toBe(1);
        $this->actingAs($user)->delete(route('home-care.clients.contacts.destroy', [$client->uuid, $contact->uuid]))->assertSessionHas('success');
        expect($client->contacts()->count())->toBe(0);
    });

    test('another organisation\'s client is not reachable', function (): void {
        [$user] = createHomeCareContext();
        $other = Tenant::factory()->create();
        $foreign = HcClient::query()->create(['tenant_id' => $other->id, 'beneficiary_id' => 999999, 'status' => 'enquiry']);

        $this->actingAs($user)->get(route('home-care.clients.show', $foreign->uuid))->assertNotFound();
        $this->actingAs($user)->put(route('home-care.clients.update', $foreign->uuid), ['area' => 'X'])->assertNotFound();
    });
});

describe('Assessments', function (): void {
    test('an assessment is drafted, validated, finalised and then frozen, and a review is a new version', function (): void {
        [$user, $tenant] = createHomeCareContext();
        $client = homeCareClient($tenant);
        $employee = Employee::factory()->forTenant($tenant->id)->create(['is_active' => true]);

        $this->actingAs($user)->post(route('home-care.assessments.start', $client->uuid), ['type' => 'initial', 'assessed_on' => '2026-11-22', 'assessor_id' => $employee->id])->assertSessionHas('success');
        $assessment = HcAssessment::query()->firstOrFail();
        $this->actingAs($user)->post(route('home-care.assessments.start', $client->uuid), ['type' => 'review', 'assessed_on' => '2026-11-23'])->assertSessionHas('error');

        $this->actingAs($user)->post(route('home-care.assessments.finalise', $assessment->uuid))->assertSessionHas('error');
        $this->actingAs($user)->put(route('home-care.assessments.save', $assessment->uuid), ['answers' => ['mobility' => ['level' => 'floating']]])->assertSessionHasErrors('answers.mobility.level');
        $this->actingAs($user)->put(route('home-care.assessments.save', $assessment->uuid), [
            'answers' => ['mobility' => ['level' => 'full_help', 'notes' => 'Hoist'], 'nutrition' => ['level' => '']], 'summary' => 'Needs full support.', 'next_review_on' => '2027-05-01',
        ])->assertSessionHas('success');
        expect($assessment->refresh()->answers)->toBe(['mobility' => ['level' => 'full_help', 'notes' => 'Hoist']]);

        $this->actingAs($user)->post(route('home-care.assessments.finalise', $assessment->uuid))->assertSessionHas('success');
        expect($assessment->refresh()->isFinal())->toBeTrue()->and($client->refresh()->status)->toBe('assessed');
        $this->actingAs($user)->put(route('home-care.assessments.save', $assessment->uuid), ['summary' => 'Changed'])->assertSessionHas('error');
        expect($assessment->refresh()->summary)->toBe('Needs full support.');

        $this->actingAs($user)->post(route('home-care.assessments.start', $client->uuid), ['type' => 'review', 'assessed_on' => '2027-05-01'])->assertSessionHas('success');
        expect(HcAssessment::query()->where('client_id', $client->id)->pluck('version')->sort()->values()->all())->toBe([1, 2]);
    });

    test('finalising needs a review date, and an assessor from another organisation is refused', function (): void {
        [$user, $tenant] = createHomeCareContext();
        $client = homeCareClient($tenant);
        $service = app(AssessmentService::class);
        $assessment = $service->start($client, 'initial', today(), null, null);
        $service->save($assessment, ['mobility' => ['level' => 'independent']], 'Fine.', null);

        expect(fn () => $service->finalise($assessment->refresh(), null))->toThrow(DomainException::class, 'next be reviewed');

        $stranger = Employee::factory()->forTenant(Tenant::factory()->create()->id)->create();
        $this->actingAs($user)->post(route('home-care.assessments.start', homeCareClient($tenant, 'Kofi')->uuid), ['type' => 'initial', 'assessed_on' => '2026-11-22', 'assessor_id' => $stranger->id])->assertNotFound();
    });
});

describe('Care plans', function (): void {
    test('a plan needs tasks and dates before approval, then becomes the active plan', function (): void {
        [$user, $tenant] = createHomeCareContext();
        $client = homeCareClient($tenant);

        $this->actingAs($user)->post(route('home-care.plans.draft', $client->uuid))->assertSessionHas('success');
        $this->actingAs($user)->post(route('home-care.plans.draft', $client->uuid))->assertSessionHas('error');
        $plan = HcCarePlan::query()->firstOrFail();

        $this->actingAs($user)->post(route('home-care.plans.approve', $plan->uuid))->assertSessionHas('error');
        $this->actingAs($user)->post(route('home-care.plans.tasks.store', $plan->uuid), ['category' => 'personal_care', 'title' => 'Help with washing and dressing', 'instructions' => 'Check skin', 'frequency' => ''])->assertSessionHas('success');
        $this->actingAs($user)->post(route('home-care.plans.tasks.store', $plan->uuid), ['category' => 'nonsense', 'title' => 'X'])->assertSessionHasErrors('category');
        $this->actingAs($user)->post(route('home-care.plans.approve', $plan->uuid))->assertSessionHas('error');
        $this->actingAs($user)->put(route('home-care.plans.update', $plan->uuid), ['goals' => 'Stay at home safely', 'start_on' => '2026-11-23', 'review_on' => '2026-11-01'])->assertSessionHasErrors('review_on');
        $this->actingAs($user)->put(route('home-care.plans.update', $plan->uuid), ['goals' => 'Stay at home safely', 'start_on' => '2026-11-23', 'review_on' => '2027-02-23'])->assertSessionHas('success');

        $this->actingAs($user)->post(route('home-care.plans.approve', $plan->uuid))->assertSessionHas('success');
        expect($plan->refresh()->status)->toBe('active')->and($plan->tasks()->firstOrFail()->frequency)->toBe('Every visit')->and($client->refresh()->status)->toBe('active');
        $this->actingAs($user)->post(route('home-care.plans.tasks.store', $plan->uuid), ['category' => 'meals', 'title' => 'Late'])->assertSessionHas('error');
        $this->actingAs($user)->get(route('home-care.clients.show', $client->uuid))->assertSee('Help with washing and dressing')->assertSee('Stay at home safely');
    });

    test('a new version starts as a copy, and approving it retires the old plan', function (): void {
        [, $tenant] = createHomeCareContext();
        $client = homeCareClient($tenant);
        $service = app(CarePlanService::class);
        $first = $service->draft($client, null);
        $service->addTask($first, 'meals', 'Prepare lunch', null, 'Weekdays');
        $service->update($first, 'Goal', Carbon::parse('2026-11-23'), Carbon::parse('2027-02-23'));
        $service->approve($first, null);

        $second = $service->draft($client->refresh(), null);
        expect($second->version)->toBe(2)->and($second->goals)->toBe('Goal')->and($second->tasks()->pluck('title')->all())->toBe(['Prepare lunch']);

        $service->addTask($second, 'mobility', 'Walk to the garden', null, 'Daily');
        $service->update($second, 'Goal', Carbon::parse('2027-02-23'), Carbon::parse('2027-05-23'));
        $service->approve($second, null);

        expect($first->refresh()->status)->toBe('superseded')->and($second->refresh()->status)->toBe('active')
            ->and(HcCarePlan::query()->where('client_id', $client->id)->where('status', 'active')->count())->toBe(1)
            ->and($first->tasks()->count())->toBe(1);
    });

    test('a task belonging to another plan cannot be removed through this one', function (): void {
        [$user, $tenant] = createHomeCareContext();
        $service = app(CarePlanService::class);
        $a = $service->draft(homeCareClient($tenant), null);
        $b = $service->draft(homeCareClient($tenant, 'Kofi'), null);
        $task = $service->addTask($b, 'meals', 'Lunch', null, '');

        $this->actingAs($user)->delete(route('home-care.plans.tasks.destroy', [$a->uuid, $task->uuid]))->assertSessionHas('error');
        expect($b->tasks()->count())->toBe(1);
    });
});

describe('Review alerts', function (): void {
    test('a plan and an assessment each alert once when due and once more when overdue', function (): void {
        [$user, $tenant] = createHomeCareContext();
        if (! Illuminate\Support\Facades\Schema::hasTable('alert_rules')) {
            $this->markTestSkipped('Alert tables are not available in this environment.');
        }
        AlertRule::query()->create(['tenant_id' => $tenant->id, 'name' => 'Reviews', 'event' => AlertEvent::HOMECARE_REVIEW_DUE, 'is_active' => true, 'channels' => ['database'], 'recipients' => []]);
        $client = homeCareClient($tenant);
        finalAssessment($client, '2026-12-20');
        $plans = app(CarePlanService::class);
        $plan = $plans->draft($client->refresh(), null);
        $plans->addTask($plan, 'meals', 'Lunch', null, '');
        $plans->update($plan, 'Goal', Carbon::parse('2026-11-23'), Carbon::parse('2026-12-20'));
        $plans->approve($plan, null);
        $alerts = app(ReviewAlerts::class);

        $alerts->run(Carbon::parse('2026-11-30'));
        expect($user->notifications()->count())->toBe(0);

        $alerts->run(Carbon::parse('2026-12-10'));
        $alerts->run(Carbon::parse('2026-12-11'));
        expect($user->notifications()->count())->toBe(2);

        $alerts->run(Carbon::parse('2026-12-22'));
        $alerts->run(Carbon::parse('2026-12-23'));
        expect($user->notifications()->count())->toBe(4);
    });

    test('the nightly command is registered', function (): void {
        expect(array_keys(Illuminate\Support\Facades\Artisan::all()))->toContain('homecare:alert-reviews');
    });
});

describe('Packaging', function (): void {
    test('Home Care needs HR and is a free starter pick on Managed Business', function (): void {
        $pricing = app(App\Services\Tenancy\HybridPricingService::class);

        expect(fn () => $pricing->quote(0, 0, ['home_care'], 'GHS'))->toThrow(Illuminate\Validation\ValidationException::class, 'Home Care needs HR Management');
        $essentials = $pricing->quote(0, 0, ['hr', 'home_care'], 'GHS');
        $managed = $pricing->quote(0, 0, ['hr', 'home_care'], 'GHS', ['websitePlan' => 'managed_business']);

        expect($essentials['packages_total'])->toBe(1650.0)->and($managed['packages_total'])->toBe(1000.0)
            ->and($managed['modules'])->toContain('beneficiaries', 'home-care', 'hrms-core');
    });
});
