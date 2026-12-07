<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Models\FinAccount;
use App\Modules\PointOfSale\Http\Controllers\Concerns\ResolvesPosTenant;
use App\Modules\PointOfSale\Http\Requests\SaveSettingsRequest;
use App\Modules\PointOfSale\Http\Requests\SetPinRequest;
use App\Modules\PointOfSale\Http\Requests\SetupRequest;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosStaffPin;
use App\Modules\PointOfSale\Services\ManagerApproval;
use App\Modules\PointOfSale\Services\PosLedger;
use App\Modules\PointOfSale\Services\PosSettings;
use App\Modules\PointOfSale\Support\Presets;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

final class SettingsController extends Controller
{
    use ResolvesPosTenant;

    /** Ledger accounts the owner may point elsewhere; blank keeps the default. */
    public const ACCOUNT_LABELS = [
        'cash' => 'Cash takings',
        'card' => 'Card and other takings',
        'momo_prompt' => 'Mobile money prompts (Paystack)',
        'momo_manual' => 'Mobile money transfers',
        'income_default' => 'Sales income (items without their own)',
        'tax' => 'Tax collected',
        'over_short' => 'Cash over and short',
        'bank' => 'Cash taken to the bank',
    ];

    public function __construct(private readonly PosSettings $settings) {}

    /** First run: choose the business type and name the first till. */
    public function setup(SetupRequest $request): RedirectResponse
    {
        $tenantId = $this->tenantId($request);

        DB::connection('tenant')->transaction(function () use ($tenantId, $request): void {
            $this->settings->applyPreset($tenantId, (string) $request->validated('preset'));
            PosRegister::query()->firstOrCreate(
                ['tenant_id' => $tenantId, 'name' => (string) $request->validated('register_name')],
                ['receipt_prefix' => 'R1'],
            );
        });

        return redirect()->route('point-of-sale.index')->with('success', 'Point of Sale is ready.');
    }

    /** A manager's PIN, typed on a cashier's screen to approve discounts, voids and refunds. */
    public function pin(SetPinRequest $request, ManagerApproval $approvals): RedirectResponse
    {
        $approvals->setPin($this->tenantId($request), $request->user(), (string) $request->validated('pin'));

        return back()->with('success', 'Your approval PIN is set.');
    }

    /** Managers change the settings; anyone who approves at the till sets their PIN here. */
    public function edit(Request $request): View
    {
        abort_unless($request->user()?->can('pos.manage') || $request->user()?->can('pos.approve'), 403);
        $tenantId = $this->tenantId($request);

        return view('point-of-sale::settings', [
            'settings' => $this->settings->for($tenantId),
            'ledgerAccounts' => FinAccount::query()->where('tenant_id', $tenantId)->where('is_active', true)->orderBy('code')->get(),
            'defaultAccounts' => $request->user()?->can('pos.manage') ? app(PosLedger::class)->accounts($tenantId, withMapping: false) : [],
            'hasPin' => PosStaffPin::query()->where('tenant_id', $tenantId)->where('user_id', (string) $request->user()?->uuid)->exists(),
        ]);
    }

    public function update(SaveSettingsRequest $request): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        $settings = $this->settings->for($tenantId);
        $preset = (string) $request->validated('preset');
        $submitted = (array) $request->validated('features', []);

        $settings->update([
            'preset' => $preset,
            'features' => array_combine(Presets::FEATURES, array_map(fn (string $feature): bool => (bool) ($submitted[$feature] ?? false), Presets::FEATURES)),
            'prices_include_tax' => $request->boolean('prices_include_tax'),
            'cash_rounding' => $request->validated('cash_rounding', $settings->cash_rounding),
            'discount_limit_bp' => (int) round(((float) $request->validated('discount_limit_percent', $settings->discount_limit_bp / 100)) * 100),
            'refunds_need_approval' => $request->boolean('refunds_need_approval'),
            'receipt_header' => $request->validated('receipt_header'),
            'receipt_footer' => $request->validated('receipt_footer'),
            'receipt_width' => (int) $request->validated('receipt_width', $settings->receipt_width),
            'auto_print' => $request->boolean('auto_print'),
            'difference_alert' => $request->has('difference_alert') ? (int) round(((float) $request->validated('difference_alert')) * 100) : $settings->difference_alert,
            'accounts' => collect((array) $request->validated('accounts', $settings->accounts ?? []))
                ->only(array_keys(self::ACCOUNT_LABELS))
                ->map(fn ($id): ?int => $id !== null && FinAccount::query()->where('tenant_id', $tenantId)->whereKey($id)->exists() ? (int) $id : null)
                ->filter()
                ->all(),
        ]);

        return redirect()->route('point-of-sale.settings.edit')->with('success', 'Settings saved.');
    }
}
