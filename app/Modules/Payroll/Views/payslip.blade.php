@extends('layouts.metronic.app')

@section('title', 'Payslip')

@php
    use App\Modules\Payroll\Support\Money;
    $fmt = fn (int $minor): string => Money::format($minor, $run->currency);
    $groups = ['earning' => 'Earnings', 'deduction' => 'Deductions', 'employer_contribution' => 'Employer contributions (not deducted from pay)'];
@endphp

@section('content')
<div class="mx-auto flex max-w-3xl flex-col gap-6">
    <div class="flex items-center justify-between gap-4 print:hidden">
        <a href="{{ url()->previous() }}" class="text-xs text-muted-foreground">← Back</a>
        <div class="flex gap-2"><a class="kt-btn kt-btn-sm kt-btn-outline" href="{{ route('payroll.payslips.pdf', [$run->uuid, $line->uuid]) }}">Download PDF</a><button type="button" onclick="window.print()" class="kt-btn kt-btn-sm kt-btn-outline">Print</button></div>
    </div>
    <div class="kt-card">
        <div class="kt-card-content grid gap-4">
            <div>
                <div class="text-xs text-muted-foreground">Payslip{{ $run->kind === 'adjustment' ? ' (adjustment)' : '' }}</div>
                <h1 class="text-lg font-bold">{{ $line->employee_name }}</h1>
                <div class="text-xs text-muted-foreground">@if($line->employee_staff_id)Staff ID {{ $line->employee_staff_id }} · @endif{{ $run->group->name }} · {{ $run->period_start->format('d M') }} – {{ $run->period_end->format('d M Y') }} · paid {{ $run->pay_date->format('d M Y') }}</div>
            </div>
            @foreach($groups as $kind => $heading)
                @php($rows = $line->items->where('kind', $kind))
                @if($rows->isNotEmpty())
                    <div>
                        <h2 class="mb-1 text-sm font-semibold">{{ $heading }}</h2>
                        <table class="w-full text-sm"><tbody>
                            @foreach($rows as $row)<tr class="border-t border-border/40"><td class="py-1.5">{{ $row->name }}</td><td class="py-1.5 text-right">{{ $fmt($row->amount) }}</td></tr>@endforeach
                        </tbody></table>
                    </div>
                @endif
            @endforeach
            <div class="grid gap-1 border-t border-border pt-3 text-sm">
                <div class="flex justify-between"><span>Gross pay</span><span>{{ $fmt($line->gross) }}</span></div>
                <div class="flex justify-between"><span>Total deductions</span><span>{{ $fmt($line->deductions) }}</span></div>
                <div class="flex justify-between text-base font-bold"><span>Net pay</span><span>{{ $fmt($line->net) }}</span></div>
            </div>
        </div>
    </div>
</div>
@endsection
