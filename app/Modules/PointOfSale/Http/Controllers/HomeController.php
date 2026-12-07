<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\PointOfSale\Http\Controllers\Concerns\ResolvesPosTenant;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class HomeController extends Controller
{
    use ResolvesPosTenant;

    public function index(Request $request): View
    {
        $this->allow($request, 'pos.view');

        return view('point-of-sale::home');
    }
}
