<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PointOfSale\Http\Controllers\Concerns\ResolvesPosTenant;
use App\Modules\PointOfSale\Services\PosSettings;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class HomeController extends Controller
{
    use ResolvesPosTenant;

    /** Shows the first-run setup until the organisation has chosen its business type. */
    public function index(Request $request, PosSettings $settings): View
    {
        $tenantId = $this->allow($request, 'pos.view');

        if (! $settings->exists($tenantId)) {
            return view('point-of-sale::setup');
        }

        return view('point-of-sale::home', ['settings' => $settings->for($tenantId)]);
    }
}
