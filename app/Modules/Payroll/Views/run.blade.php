@extends('layouts.metronic.app')

@section('title', 'Payroll run')

@php
    use App\Modules\Payroll\Support\Money;
    $fmt = fn (int $minor): string => Money::format($minor, $run->currency);
@endphp

@section('content')
<div class="flex flex-col gap-6">
    <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
        <div>
            <a href="{{ route('payroll.index') }}" class="text-xs text-muted-foreground">← All runs</a>
            <h1 class="text-xl font-bold text-foreground">{{ $run->group->name }}: {{ $run->period_start->format('d M') }} – {{ $run->period_end->format('d M Y') }}</h1>
            <p class="text-xs text-muted-foreground">{{ $run->kind === 'adjustment' ? 'Adjustment run' : 'Regular run' }} · status <strong>{{ ucfirst($run->status) }}</strong> · pay date {{ $run->pay_date->format('d M Y') }} · rule pack {{ $run->rule_pack }}@if($original) · corrects <a class="underline" href="{{ route('payroll.runs.show', $original->uuid) }}">{{ $original->period_start->format('d M') }} run</a>@endif</p>
        </div>
        <div class="flex flex-wrap gap-2">
            @if($can['run'] && $run->isEditable())
                <form method="POST" action="{{ route('payroll.runs.calculate', $run->uuid) }}">@csrf<button class="kt-btn kt-btn-primary kt-btn-sm" type="submit">{{ $run->status === 'draft' ? 'Calculate' : 'Recalculate' }}</button></form>
                <form method="POST" action="{{ route('payroll.runs.cancel', $run->uuid) }}" onsubmit="return confirm('Cancel this run?')">@csrf<button class="kt-btn kt-btn-outline kt-btn-sm" type="submit">Cancel run</button></form>
            @endif
            @if($can['approve'] && $run->status === 'calculated')<form method="POST" action="{{ route('payroll.runs.approve', $run->uuid) }}">@csrf<button class="kt-btn kt-btn-primary kt-btn-sm" type="submit">Approve</button></form>@endif
            @if($can['approve'] && $run->status === 'approved')<form method="POST" action="{{ route('payroll.runs.lock', $run->uuid) }}" onsubmit="return confirm('Locking is final. Continue?')">@csrf<button class="kt-btn kt-btn-primary kt-btn-sm" type="submit">Lock</button></form>@endif
            @if($can['approve'] && $run->status === 'locked')<form method="POST" action="{{ route('payroll.runs.pay', $run->uuid) }}">@csrf<button class="kt-btn kt-btn-primary kt-btn-sm" type="submit">Mark as paid</button></form>@endif
        </div>
    </div>

    @include('payroll::partials-alerts')

    <div class="grid gap-4 sm:grid-cols-4">
        @foreach(['Gross' => $run->total_gross, 'Deductions' => $run->total_deductions, 'Net pay' => $run->total_net, 'Employer cost' => $run->total_employer] as $label => $value)
            <div class="rounded-lg bg-muted/30 p-4"><div class="text-xs text-muted-foreground">{{ $label }}</div><div class="text-lg font-semibold">{{ $fmt($value) }}</div></div>
        @endforeach
    </div>

    @if(count($unpayable) > 0)
        <div class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">Payment details are missing for {{ count($unpayable) }} employee(s), so they are left out of the payment file: {{ implode(', ', $unpayable) }}. Add them under Setup.</div>
    @endif

    <div class="flex flex-wrap items-center gap-2 text-sm">
        @if($lines->isNotEmpty())<a class="kt-btn kt-btn-xs kt-btn-outline" href="{{ route('payroll.runs.export.register', $run->uuid) }}">Download pay register (CSV)</a>@endif
        @if($can['approve'] && in_array($run->status, ['approved', 'locked', 'paid'], true))<a class="kt-btn kt-btn-xs kt-btn-outline" href="{{ route('payroll.runs.export.payments', $run->uuid) }}">Download payment file (CSV)</a>@endif
        @if($can['approve'] && in_array($run->status, ['approved', 'locked', 'paid'], true))<a class="kt-btn kt-btn-xs kt-btn-outline" href="{{ route('payroll.runs.export.provider', $run->uuid) }}">Download for an outside payroll provider (CSV)</a>@endif
        @if($can['approve'] && $run->status === 'paid')<form method="POST" action="{{ route('payroll.runs.payslip-emails', $run->uuid) }}" class="inline">@csrf<button class="kt-btn kt-btn-xs kt-btn-outline" type="submit">Send payslip emails{{ $pendingEmails > 0 ? ' ('.$pendingEmails.' waiting)' : '' }}</button></form>@endif
        @if($ledgerOn)
            <span class="text-xs text-muted-foreground">Ledger: {{ $run->journal_id ? 'pay posted' : 'pay not posted' }}@if($run->status === 'paid') · {{ $run->payment_journal_id ? 'payment posted' : 'payment not posted' }}@endif</span>
            @if($can['approve'] && $ledgerReady && in_array($run->status, ['locked', 'paid'], true) && ($run->journal_id === null || ($run->status === 'paid' && $run->payment_journal_id === null)))
                <form method="POST" action="{{ route('payroll.runs.ledger', $run->uuid) }}">@csrf<button class="kt-btn kt-btn-xs kt-btn-outline" type="submit">Post to ledger</button></form>
            @elseif(! $ledgerReady)
                <span class="text-xs text-muted-foreground">Choose the ledger accounts under Setup to post automatically.</span>
            @endif
        @endif
    </div>

    @if($run->status === 'draft' && $lines->isNotEmpty())
        <div class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">This run changed since it was last calculated. Calculate it again before approving.</div>
    @endif

    <div class="kt-card">
        <div class="kt-card-content overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead><tr class="text-muted-foreground"><th class="py-2 pr-4">Employee</th><th class="py-2 pr-4 text-right">Gross</th><th class="py-2 pr-4 text-right">Deductions</th><th class="py-2 pr-4 text-right">Net</th><th class="py-2 pr-4 text-right">Employer</th><th class="py-2"></th></tr></thead>
                <tbody>
                @forelse($lines as $line)
                    <tr class="border-t border-border/40">
                        <td class="py-2 pr-4">{{ $line->employee_name }}@if($line->warning) <span class="ml-2 rounded bg-amber-50 px-2 py-0.5 text-xs text-amber-800">{{ $line->warning }}</span>@endif</td>
                        <td class="py-2 pr-4 text-right">{{ $fmt($line->gross) }}</td>
                        <td class="py-2 pr-4 text-right">{{ $fmt($line->deductions) }}</td>
                        <td class="py-2 pr-4 text-right">{{ $fmt($line->net) }}</td>
                        <td class="py-2 pr-4 text-right">{{ $fmt($line->employer) }}</td>
                        <td class="py-2 text-right"><a class="kt-btn kt-btn-xs kt-btn-outline" href="{{ route('payroll.payslips.show', [$run->uuid, $line->uuid]) }}">Payslip</a></td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="py-6 text-center text-muted-foreground">Not calculated yet. Press Calculate.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="grid gap-6 lg:grid-cols-2">
        <div class="kt-card">
            <div class="kt-card-content">
                <h2 class="mb-3 text-sm font-semibold">One-off adjustments</h2>
                <ul class="mb-4 grid gap-2 text-sm">
                    @forelse($adjustments as $adjustment)
                        <li class="flex items-center justify-between gap-3 rounded-lg bg-muted/30 p-2">
                            <span>{{ $members->firstWhere('employee_id', $adjustment->employee_id)?->employee?->first_name }} {{ $members->firstWhere('employee_id', $adjustment->employee_id)?->employee?->last_name }}: {{ $adjustment->name }} ({{ $adjustment->kind === 'earning' ? '+' : '−' }}{{ $fmt($adjustment->amount) }})</span>
                            @if($can['run'] && $run->isEditable())<form method="POST" action="{{ route('payroll.runs.adjustments.destroy', [$run->uuid, $adjustment->uuid]) }}">@csrf @method('DELETE')<button class="kt-btn kt-btn-xs kt-btn-outline" type="submit">Remove</button></form>@endif
                        </li>
                    @empty
                        <li class="text-muted-foreground">None.</li>
                    @endforelse
                </ul>
                @if($can['run'] && $run->isEditable())
                    <form method="POST" action="{{ route('payroll.runs.adjustments.store', $run->uuid) }}" class="grid gap-3 text-sm">
                        @csrf
                        <select name="employee_id" required class="kt-input"><option value="">Employee…</option>@foreach($members as $member)<option value="{{ $member->employee_id }}">{{ $member->employee?->first_name }} {{ $member->employee?->last_name }}</option>@endforeach</select>
                        <input name="name" required class="kt-input" placeholder="What is it for? e.g. Overtime, Salary advance recovery">
                        <div class="grid grid-cols-2 gap-3">
                            <select name="kind" class="kt-input"><option value="earning">Addition</option><option value="deduction">Deduction</option></select>
                            <input name="amount" type="number" step="0.01" min="0.01" required class="kt-input" placeholder="Amount ({{ $run->currency }})">
                        </div>
                        <label class="text-xs"><input type="checkbox" name="is_taxable" value="1" checked> Counts as taxable pay</label>
                        <button class="kt-btn kt-btn-outline" type="submit">Add adjustment</button>
                    </form>
                @endif
            </div>
        </div>
        <div class="kt-card">
            <div class="kt-card-content">
                <h2 class="mb-3 text-sm font-semibold">History</h2>
                <ul class="grid gap-1 text-sm">
                    @foreach($run->events->sortByDesc('id') as $event)
                        <li class="text-muted-foreground">{{ $event->created_at->format('d M Y H:i') }} · {{ ucfirst($event->action) }}@if($event->detail) ({{ $event->detail }})@endif</li>
                    @endforeach
                </ul>
                @if($can['run'] && in_array($run->status, ['locked', 'paid'], true) && $run->kind === 'regular')
                    <form method="POST" action="{{ route('payroll.runs.adjustment-run', $run->uuid) }}" class="mt-4 grid gap-2 border-t border-border/40 pt-4 text-sm">
                        @csrf
                        <div class="text-xs text-muted-foreground">Found a mistake? A locked run is not edited. Raise an adjustment run to correct it.</div>
                        <input type="date" name="pay_date" required class="kt-input" value="{{ now()->toDateString() }}">
                        <button class="kt-btn kt-btn-outline" type="submit">Raise adjustment run</button>
                    </form>
                @endif
            </div>
        </div>
    </div>
</div>
@endsection
