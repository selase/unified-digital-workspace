@extends('layouts.metronic.app')

@section('title', 'Payroll')

@php
    use App\Modules\Payroll\Support\Money;
    $labels = ['draft' => 'Draft', 'calculated' => 'Calculated', 'approved' => 'Approved', 'locked' => 'Locked', 'paid' => 'Paid', 'cancelled' => 'Cancelled'];
@endphp

@section('content')
<div class="flex flex-col gap-6">
    <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
        <div>
            <h1 class="text-xl font-bold text-foreground">Payroll</h1>
            <p class="text-xs text-muted-foreground">Each run is checked and approved before it is locked. A locked run is never edited; corrections go in an adjustment run.</p>
        </div>
        <div class="flex gap-2">
            <a href="{{ route('payroll.setup.index') }}" class="kt-btn kt-btn-sm kt-btn-outline">Set up pay groups and items</a>
            <a href="{{ route('payroll.payslips.mine') }}" class="kt-btn kt-btn-sm kt-btn-outline">My payslips</a>
        </div>
    </div>

    @include('payroll::partials-alerts')

    @if($canRun)
        <div class="kt-card">
            <div class="kt-card-content">
                <h2 class="mb-3 text-sm font-semibold">Start a payroll run</h2>
                @if($groups->isEmpty())
                    <p class="text-sm text-muted-foreground">Create a pay group first under Set up.</p>
                @else
                    <form method="POST" action="{{ route('payroll.runs.store') }}" class="grid gap-3 text-sm sm:grid-cols-5 sm:items-end">
                        @csrf
                        <label class="grid gap-1 text-xs">Pay group<select name="pay_group_id" required class="kt-input">@foreach($groups as $group)<option value="{{ $group->id }}">{{ $group->name }} ({{ $group->currency }})</option>@endforeach</select></label>
                        <label class="grid gap-1 text-xs">Period starts<input type="date" name="period_start" required class="kt-input" value="{{ old('period_start', now()->startOfMonth()->toDateString()) }}"></label>
                        <label class="grid gap-1 text-xs">Period ends<input type="date" name="period_end" required class="kt-input" value="{{ old('period_end', now()->endOfMonth()->toDateString()) }}"></label>
                        <label class="grid gap-1 text-xs">Pay date<input type="date" name="pay_date" required class="kt-input" value="{{ old('pay_date', now()->endOfMonth()->toDateString()) }}"></label>
                        <button class="kt-btn kt-btn-primary" type="submit">Create run</button>
                    </form>
                @endif
            </div>
        </div>
    @endif

    <div class="kt-card">
        <div class="kt-card-content overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead><tr class="text-muted-foreground"><th class="py-2 pr-4">Period</th><th class="py-2 pr-4">Pay group</th><th class="py-2 pr-4">Type</th><th class="py-2 pr-4">Status</th><th class="py-2 pr-4 text-right">Gross</th><th class="py-2 pr-4 text-right">Net</th><th class="py-2"></th></tr></thead>
                <tbody>
                @forelse($runs as $run)
                    <tr class="border-t border-border/40">
                        <td class="py-2 pr-4">{{ $run->period_start->format('d M') }} – {{ $run->period_end->format('d M Y') }}</td>
                        <td class="py-2 pr-4">{{ $run->group->name }}</td>
                        <td class="py-2 pr-4">{{ $run->kind === 'adjustment' ? 'Adjustment' : 'Regular' }}</td>
                        <td class="py-2 pr-4">{{ $labels[$run->status] }}</td>
                        <td class="py-2 pr-4 text-right">{{ Money::format($run->total_gross, $run->currency) }}</td>
                        <td class="py-2 pr-4 text-right">{{ Money::format($run->total_net, $run->currency) }}</td>
                        <td class="py-2 text-right"><a class="kt-btn kt-btn-xs kt-btn-outline" href="{{ route('payroll.runs.show', $run->uuid) }}">Open</a></td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="py-6 text-center text-muted-foreground">No payroll runs yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection
