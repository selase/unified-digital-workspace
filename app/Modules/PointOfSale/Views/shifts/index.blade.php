@extends('layouts.metronic.app')

@section('title', 'Shifts')

@php use App\Modules\Finance\Support\Money; @endphp

@section('content')
<div class="flex flex-col gap-6">
    <div>
        <a href="{{ route('point-of-sale.index') }}" class="text-xs text-muted-foreground">← Point of Sale</a>
        <h1 class="text-xl font-bold text-foreground">Shifts</h1>
        <p class="text-xs text-muted-foreground">Open a shift with the cash in the drawer, then count it at the end. Each till has one open shift at a time.</p>
    </div>

    @include('point-of-sale::partials-alerts')

    <div class="grid gap-3 sm:grid-cols-2">
        @forelse($registers as $register)
            <div class="kt-card"><div class="kt-card-content grid gap-2 text-sm">
                <h2 class="font-semibold">{{ $register->name }}</h2>
                @if($shift = $open->get($register->id))
                    <p class="text-muted-foreground">Open since {{ $shift->opened_at->format('j M, H:i') }}</p>
                    <a href="{{ route('point-of-sale.shifts.show', $shift->uuid) }}" class="kt-btn kt-btn-sm kt-btn-outline w-fit">View shift</a>
                @else
                    @can('pos.shift.own')
                        <form method="POST" action="{{ route('point-of-sale.shifts.store') }}" class="flex flex-wrap items-end gap-2">
                            @csrf
                            <input type="hidden" name="register_id" value="{{ $register->id }}">
                            <label class="grid gap-1 text-xs">Cash in the drawer<input name="opening_float" type="number" step="0.01" min="0" value="0" required class="kt-input"></label>
                            <button type="submit" class="kt-btn kt-btn-sm kt-btn-primary">Open shift</button>
                        </form>
                    @else
                        <p class="text-muted-foreground">No open shift.</p>
                    @endcan
                @endif
            </div></div>
        @empty
            <p class="text-sm text-muted-foreground">No active tills. Add one under Tills.</p>
        @endforelse
    </div>

    <div class="kt-card"><div class="kt-card-content overflow-x-auto">
        <h2 class="mb-3 text-sm font-semibold">Recent shifts</h2>
        <table class="w-full text-left text-sm">
            <thead><tr class="text-muted-foreground"><th class="py-2 pr-4">Till</th><th class="py-2 pr-4">Closed</th><th class="py-2 pr-4">Expected</th><th class="py-2 pr-4">Counted</th><th class="py-2 pr-4">Difference</th><th class="py-2 pr-4">Status</th><th></th></tr></thead>
            <tbody>
            @forelse($recent as $shift)
                <tr class="border-t border-border/40">
                    <td class="py-2 pr-4">{{ $shift->register?->name }}</td>
                    <td class="py-2 pr-4">{{ $shift->closed_at?->format('j M, H:i') }}</td>
                    <td class="py-2 pr-4">{{ Money::format((int) $shift->expected_cash) }}</td>
                    <td class="py-2 pr-4">{{ Money::format((int) $shift->counted_cash) }}</td>
                    <td class="py-2 pr-4 {{ $shift->difference < 0 ? 'text-red-600' : '' }}">{{ Money::format((int) $shift->difference) }}</td>
                    <td class="py-2 pr-4">{{ $shift->status === 'posted' ? 'Approved' : 'Waiting for approval' }}</td>
                    <td class="py-2 text-right"><a href="{{ route('point-of-sale.shifts.show', $shift->uuid) }}" class="kt-btn kt-btn-xs kt-btn-outline">View</a></td>
                </tr>
            @empty
                <tr><td colspan="7" class="py-4 text-muted-foreground">No closed shifts yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div></div>
</div>
@endsection
