<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\Tenant;
use App\Modules\Finance\Support\ActivateTenant;
use App\Modules\PointOfSale\Http\Controllers\Concerns\ResolvesPosTenant;
use App\Modules\PointOfSale\Http\Requests\SendReceiptRequest;
use App\Modules\PointOfSale\Models\PosSale;
use App\Modules\PointOfSale\Services\ReceiptSender;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Throwable;

final class ReceiptController extends Controller
{
    use ResolvesPosTenant;

    public function __construct(private readonly ReceiptSender $receipts) {}

    /** The till's print page: sized for the receipt printer and printing itself when it opens. */
    public function print(Request $request, string $sale): View
    {
        $model = $this->find($this->allow($request, 'pos.view'), $sale);

        return view('point-of-sale::receipt', ['receipt' => $this->receipts->data($model)]);
    }

    public function email(SendReceiptRequest $request, string $sale): RedirectResponse
    {
        $model = $this->find($this->tenantId($request), $sale);
        $email = (string) $request->validated('email');
        if ($email === '') {
            return back()->withErrors(['email' => 'Enter the customer\'s email address.']);
        }
        $this->receipts->email($model, $email);

        return back()->with('success', 'Receipt sent to '.$email.'.');
    }

    public function sms(SendReceiptRequest $request, string $sale): RedirectResponse
    {
        $model = $this->find($this->tenantId($request), $sale);
        $phone = (string) $request->validated('phone');
        if ($phone === '') {
            return back()->withErrors(['phone' => 'Enter the customer\'s phone number.']);
        }

        try {
            $this->receipts->sms($model, $phone);
        } catch (DomainException $exception) {
            return back()->withErrors(['phone' => $exception->getMessage()]);
        } catch (Throwable $error) {
            report($error);

            return back()->withErrors(['phone' => 'The text could not be sent. Try again or email the receipt.']);
        }

        return back()->with('success', 'Receipt texted to '.$phone.'.');
    }

    /** The signed web copy: no login, valid for 90 days. */
    public function public(string $tenant, string $sale): View
    {
        $model = Tenant::query()->find($tenant);
        abort_unless($model instanceof Tenant, 404);
        ActivateTenant::for($model);

        return view('point-of-sale::receipt-web', ['receipt' => $this->receipts->data($this->find((string) $model->id, $sale))]);
    }

    private function find(string $tenantId, string $uuid): PosSale
    {
        return PosSale::query()->where('tenant_id', $tenantId)->where('uuid', $uuid)->firstOrFail();
    }
}
