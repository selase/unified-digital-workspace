<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Services;

use App\Models\Tenant;
use App\Models\TenantModule;
use App\Modules\Finance\Support\Money;
use App\Modules\PointOfSale\Models\PosPayment;
use App\Modules\PointOfSale\Models\PosShift;
use App\Services\Alerts\AlertDispatcher;
use App\Services\Alerts\AlertEvent;
use App\Services\Tenancy\TenantContext;
use App\Services\Tenancy\TenantDatabaseManager;
use Carbon\CarbonInterface;
use Throwable;

/**
 * Runs every 15 minutes for each organisation using Point of Sale. Tells managers once about a shift
 * closed over or short, a shift left open, and a mobile money prompt nobody answered.
 */
final class PosWatcher
{
    public const OPEN_HOURS = 16;

    public const MOMO_MINUTES = 10;

    /** Only recent events are reported, so switching alerts on does not replay old shifts. */
    private const LOOKBACK_DAYS = 7;

    public function __construct(private readonly AlertDispatcher $alerts, private readonly PosSettings $settings) {}

    /** Returns how many alerts were raised. */
    public function run(?CarbonInterface $now = null): int
    {
        $now ??= now();
        $raised = 0;
        $tenantIds = TenantModule::query()->where('module_slug', 'point-of-sale')->where('is_enabled', true)->pluck('tenant_id');

        foreach (Tenant::query()->whereIn('id', $tenantIds)->get() as $tenant) {
            try {
                app(TenantContext::class)->setTenant($tenant);
                setPermissionsTeamId($tenant->id);
                $tenant->requiresDedicatedDb() ? app(TenantDatabaseManager::class)->configure($tenant) : app(TenantDatabaseManager::class)->configureShared();
                $raised += $this->differences($tenant, $now) + $this->openShifts($tenant, $now) + $this->pendingPrompts($tenant, $now);
            } catch (Throwable $error) {
                report($error);
            }
        }

        return $raised;
    }

    private function differences(Tenant $tenant, CarbonInterface $now): int
    {
        $threshold = (int) $this->settings->for((string) $tenant->id)->difference_alert;
        $shifts = PosShift::query()->where('tenant_id', $tenant->id)->whereIn('status', [PosShift::STATUS_CLOSED, PosShift::STATUS_POSTED])
            ->whereNull('difference_alerted_at')->where('closed_at', '>=', $now->copy()->subDays(self::LOOKBACK_DAYS))
            ->whereRaw('abs(difference) > ?', [$threshold])->with('register')->get();

        foreach ($shifts as $shift) {
            $shift->forceFill(['difference_alerted_at' => $now])->save();
            $this->alerts->dispatchSafely(
                $tenant, AlertEvent::POS_SHIFT_DIFFERENCE, 'Till cash '.($shift->difference < 0 ? 'short' : 'over'),
                $shift->register?->name.' closed '.Money::format(abs((int) $shift->difference)).' '.($shift->difference < 0 ? 'short' : 'over').' on '.$shift->closed_at?->format('j M, H:i').'.',
                'pos-shift-diff-'.$shift->id, '/point-of-sale/shifts/'.$shift->uuid,
            );
        }

        return $shifts->count();
    }

    private function openShifts(Tenant $tenant, CarbonInterface $now): int
    {
        $shifts = PosShift::query()->where('tenant_id', $tenant->id)->where('status', PosShift::STATUS_OPEN)->whereNull('open_alerted_at')
            ->where('opened_at', '<=', $now->copy()->subHours(self::OPEN_HOURS))->with('register')->get();

        foreach ($shifts as $shift) {
            $shift->forceFill(['open_alerted_at' => $now])->save();
            $this->alerts->dispatchSafely(
                $tenant, AlertEvent::POS_SHIFT_OPEN_LONG, 'Till shift left open',
                'The shift on '.$shift->register?->name.' has been open since '.$shift->opened_at->format('j M, H:i').'. Count the cash and close it.',
                'pos-shift-open-'.$shift->id, '/point-of-sale/shifts/'.$shift->uuid,
            );
        }

        return $shifts->count();
    }

    private function pendingPrompts(Tenant $tenant, CarbonInterface $now): int
    {
        $payments = PosPayment::query()->where('tenant_id', $tenant->id)->where('method', 'momo_prompt')->where('status', PosPayment::PENDING)
            ->where('created_at', '<=', $now->copy()->subMinutes(self::MOMO_MINUTES))->where('created_at', '>=', $now->copy()->subDays(self::LOOKBACK_DAYS))
            ->with('sale')->get();
        $raised = 0;

        foreach ($payments as $payment) {
            $raised += $this->alerts->dispatchSafely(
                $tenant, AlertEvent::POS_MOMO_PENDING, 'Mobile money payment waiting',
                'Sale '.$payment->sale?->number.' for '.Money::format((int) $payment->amount).' has waited '.self::MOMO_MINUTES.' minutes for the customer. Check it or take another payment.',
                'pos-momo-'.$payment->id, $payment->sale ? '/point-of-sale/sales/'.$payment->sale->uuid : null,
            ) > 0 ? 1 : 0;
        }

        return $raised;
    }
}
