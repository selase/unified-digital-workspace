@php
    use App\Modules\Payroll\Support\Money;
    $fmt = fn (int $minor): string => Money::format($minor, $run->currency);
    $groups = ['earning' => 'Earnings', 'deduction' => 'Deductions', 'employer_contribution' => 'Employer contributions (not deducted from pay)'];
@endphp
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 12px; color: #1f2937; }
    h1 { font-size: 18px; margin: 0 0 2px; } h2 { font-size: 13px; margin: 16px 0 4px; }
    .muted { color: #6b7280; font-size: 11px; }
    table { width: 100%; border-collapse: collapse; } td { padding: 5px 0; border-top: 1px solid #e5e7eb; } td.r { text-align: right; }
    .total td { font-weight: bold; font-size: 14px; border-top: 2px solid #1f2937; }
</style></head>
<body>
    <div class="muted">{{ $organisation }} · Payslip{{ $run->kind === 'adjustment' ? ' (adjustment)' : '' }}</div>
    <h1>{{ $line->employee_name }}</h1>
    <div class="muted">@if($line->employee_staff_id)Staff ID {{ $line->employee_staff_id }} · @endif{{ $run->group->name }} · {{ $run->period_start->format('d M') }} – {{ $run->period_end->format('d M Y') }} · paid {{ $run->pay_date->format('d M Y') }}</div>
    @foreach($groups as $kind => $heading)
        @php($rows = $line->items->where('kind', $kind))
        @if($rows->isNotEmpty())
            <h2>{{ $heading }}</h2>
            <table>@foreach($rows as $row)<tr><td>{{ $row->name }}</td><td class="r">{{ $fmt($row->amount) }}</td></tr>@endforeach</table>
        @endif
    @endforeach
    <h2>Summary</h2>
    <table>
        <tr><td>Gross pay</td><td class="r">{{ $fmt($line->gross) }}</td></tr>
        <tr><td>Total deductions</td><td class="r">{{ $fmt($line->deductions) }}</td></tr>
        <tr class="total"><td>Net pay</td><td class="r">{{ $fmt($line->net) }}</td></tr>
    </table>
</body></html>
