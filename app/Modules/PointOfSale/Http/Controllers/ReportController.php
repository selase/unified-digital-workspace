<?php

declare(strict_types=1);

namespace App\Modules\PointOfSale\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Services\FinanceSettings;
use App\Modules\Finance\Services\ReportCsv;
use App\Modules\PointOfSale\Http\Controllers\Concerns\ResolvesPosTenant;
use App\Modules\PointOfSale\Services\PosReports;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

final class ReportController extends Controller
{
    use ResolvesPosTenant;

    public function index(Request $request, PosReports $reports, FinanceSettings $finance, ReportCsv $csv): View|StreamedResponse
    {
        $tenantId = $this->allow($request, 'pos.reports');
        $group = array_key_exists((string) $request->query('group'), PosReports::GROUPS) ? (string) $request->query('group') : 'day';
        $today = CarbonImmutable::now($reports->timezone($tenantId))->startOfDay();
        $from = $this->date($request->query('from')) ?? $today->subDays(6);
        $to = $this->date($request->query('to')) ?? $today;
        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }
        $rows = $reports->sales($tenantId, $from, $to, $group);
        $currency = (string) ($finance->for($tenantId)->base_currency ?: 'GHS');

        if ($request->query('format') === 'csv') {
            $lines = [[PosReports::GROUPS[$group], 'Sales', 'Quantity', 'Net ('.$currency.')', 'Tax ('.$currency.')', 'Total ('.$currency.')']];
            foreach ($rows as $row) {
                $lines[] = [$row['label'], $row['count'], $row['quantity'] / 1000, $row['net'] / 100, $row['tax'] / 100, $row['total'] / 100];
            }

            return $csv->download('till-sales-'.$group.'-'.$from->format('Y-m-d').'-to-'.$to->format('Y-m-d').'.csv', $lines);
        }

        return view('point-of-sale::reports', [
            'rows' => $rows, 'group' => $group, 'from' => $from, 'to' => $to, 'currency' => $currency,
            'slowSellers' => $reports->slowSellers($tenantId),
        ]);
    }

    private function date(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
