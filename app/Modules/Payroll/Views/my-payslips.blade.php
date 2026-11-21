@extends('layouts.metronic.app')

@section('title', 'My payslips')

@php use App\Modules\Payroll\Support\Money; @endphp

@section('content')
<div class="flex flex-col gap-6">
    <div>
        <h1 class="text-xl font-bold text-foreground">My payslips</h1>
        <p class="text-xs text-muted-foreground">Payslips appear here once payroll for the period has been approved.</p>
    </div>
    @unless($linked)
        <div class="rounded-lg bg-muted/30 p-4 text-sm text-muted-foreground">Your account is not linked to an employee record. Ask HR to link it.</div>
    @else
        <div class="kt-card"><div class="kt-card-content overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead><tr class="text-muted-foreground"><th class="py-2 pr-4">Period</th><th class="py-2 pr-4 text-right">Net pay</th><th class="py-2"></th></tr></thead>
                <tbody>
                @forelse($lines as $line)
                    <tr class="border-t border-border/40">
                        <td class="py-2 pr-4">{{ $line->run->period_start->format('d M') }} – {{ $line->run->period_end->format('d M Y') }}{{ $line->run->kind === 'adjustment' ? ' (adjustment)' : '' }}</td>
                        <td class="py-2 pr-4 text-right">{{ Money::format($line->net, $line->run->currency) }}</td>
                        <td class="py-2 text-right"><a class="kt-btn kt-btn-xs kt-btn-outline" href="{{ route('payroll.payslips.show', [$line->run->uuid, $line->uuid]) }}">View</a></td>
                    </tr>
                @empty
                    <tr><td colspan="3" class="py-6 text-center text-muted-foreground">No payslips yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div></div>
    @endunless
</div>
@endsection
