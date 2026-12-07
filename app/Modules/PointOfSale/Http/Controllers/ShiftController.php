<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Models\FinAccount;
use App\Modules\Finance\Services\FinanceSettings;
use App\Modules\Finance\Support\Money;
use App\Modules\PointOfSale\Http\Controllers\Concerns\ResolvesPosTenant;
use App\Modules\PointOfSale\Http\Requests\CashMovementRequest;
use App\Modules\PointOfSale\Http\Requests\CloseShiftRequest;
use App\Modules\PointOfSale\Http\Requests\OpenShiftRequest;
use App\Modules\PointOfSale\Models\PosRegister;
use App\Modules\PointOfSale\Models\PosShift;
use App\Modules\PointOfSale\Services\ShiftService;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class ShiftController extends Controller
{
    use ResolvesPosTenant;

    /** Notes and coins offered on the close count, by base currency. */
    public const DENOMINATIONS = [
        'GHS' => [20_000, 10_000, 5_000, 2_000, 1_000, 500, 200, 100, 50, 20, 10],
        'USD' => [10_000, 5_000, 2_000, 1_000, 500, 100, 25, 10, 5, 1],
    ];

    public function __construct(private readonly ShiftService $shifts) {}

    public function index(Request $request): View
    {
        $tenantId = $this->allow($request, 'pos.view');

        return view('point-of-sale::shifts.index', [
            'registers' => PosRegister::query()->where('tenant_id', $tenantId)->where('is_active', true)->orderBy('name')->get(),
            'open' => PosShift::query()->where('tenant_id', $tenantId)->where('status', PosShift::STATUS_OPEN)->with('register')->get()->keyBy('register_id'),
            'recent' => PosShift::query()->where('tenant_id', $tenantId)->where('status', '!=', PosShift::STATUS_OPEN)->with('register')->latest('closed_at')->limit(30)->get(),
        ]);
    }

    public function store(OpenShiftRequest $request): RedirectResponse
    {
        $tenantId = $this->tenantId($request);
        $register = PosRegister::query()->where('tenant_id', $tenantId)->findOrFail((int) $request->validated('register_id'));

        try {
            $shift = $this->shifts->open($register, $request->user(), Money::toMinor($request->validated('opening_float')));
        } catch (DomainException $exception) {
            return back()->withErrors(['register_id' => $exception->getMessage()]);
        }

        if ($request->input('return_to') === 'sell') {
            return redirect()->route('point-of-sale.sell.index', ['register' => $register->id])->with('success', 'Shift opened on '.$register->name.'.');
        }

        return redirect()->route('point-of-sale.shifts.show', $shift->uuid)->with('success', 'Shift opened on '.$register->name.'.');
    }

    public function show(Request $request, string $shift, FinanceSettings $finance): View
    {
        $tenantId = $this->allow($request, 'pos.view');
        $model = $this->find($tenantId, $shift);
        $currency = (string) ($finance->for($tenantId)->base_currency ?: 'GHS');

        return view('point-of-sale::shifts.show', [
            'shift' => $model->load(['register', 'cashMovements']),
            'summary' => $this->shifts->summary($model),
            'currency' => $currency,
            'denominations' => self::DENOMINATIONS[$currency] ?? self::DENOMINATIONS['GHS'],
            'canAct' => $this->mayAct($request, $model),
            'expenseAccounts' => FinAccount::query()->where('tenant_id', $tenantId)->where('type', 'expense')->where('is_active', true)->orderBy('code')->get(),
        ]);
    }

    public function cash(CashMovementRequest $request, string $shift): RedirectResponse
    {
        $model = $this->find($this->tenantId($request), $shift);
        abort_unless($this->mayAct($request, $model), 403);

        try {
            $this->shifts->cashMovement($model, $request->user(), (string) $request->validated('kind'), Money::toMinor($request->validated('amount')), (string) $request->validated('reason'), $request->validated('account_id') !== null ? (int) $request->validated('account_id') : null);
        } catch (DomainException $exception) {
            return back()->withErrors(['amount' => $exception->getMessage()]);
        }

        return back()->with('success', 'Cash recorded.');
    }

    public function close(CloseShiftRequest $request, string $shift): RedirectResponse
    {
        $model = $this->find($this->tenantId($request), $shift);
        abort_unless($this->mayAct($request, $model), 403);

        try {
            $closed = $this->shifts->close($model, $request->user(), Money::toMinor($request->validated('counted_cash')), $request->validated('notes'));
        } catch (DomainException $exception) {
            return back()->withErrors(['counted_cash' => $exception->getMessage()]);
        }

        return redirect()->route('point-of-sale.shifts.show', $closed->uuid)->with('success', 'Shift closed.');
    }

    public function approve(Request $request, string $shift): RedirectResponse
    {
        $model = $this->find($this->allow($request, 'pos.approve'), $shift);

        try {
            $this->shifts->approve($model, $request->user());
        } catch (DomainException $exception) {
            return back()->withErrors(['approve' => $exception->getMessage()]);
        }

        return back()->with('success', 'Shift approved and posted to the books.');
    }

    /** A cashier acts on their own shift; someone with pos.approve may act on any. */
    private function mayAct(Request $request, PosShift $shift): bool
    {
        $user = $request->user();

        return (bool) ($user?->can('pos.approve') || ($user?->can('pos.shift.own') && $shift->opened_by === (string) $user->uuid));
    }

    private function find(string $tenantId, string $uuid): PosShift
    {
        return PosShift::query()->where('tenant_id', $tenantId)->where('uuid', $uuid)->firstOrFail();
    }
}
