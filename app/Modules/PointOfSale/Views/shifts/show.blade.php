@extends('layouts.metronic.app')

@section('title', 'Shift on '.$shift->register?->name)

@php
    use App\Modules\Finance\Support\Money;
    use App\Modules\PointOfSale\Models\PosCashMovement;
    use App\Modules\PointOfSale\Models\PosPayment;
    $isOpen = $shift->status === 'open';
@endphp

@section('content')
<div class="flex flex-col gap-6">
    <div>
        <a href="{{ route('point-of-sale.shifts.index') }}" class="text-xs text-muted-foreground">← Shifts</a>
        <h1 class="text-xl font-bold text-foreground">Shift on {{ $shift->register?->name }}</h1>
        <p class="text-xs text-muted-foreground">Opened {{ $shift->opened_at->format('j M Y, H:i') }}@if($shift->closed_at) · closed {{ $shift->closed_at->format('j M Y, H:i') }}@endif · {{ $isOpen ? 'Open' : ($shift->status === 'posted' ? 'Approved' : 'Waiting for approval') }}</p>
    </div>

    @include('point-of-sale::partials-alerts')

    <div class="grid gap-3 sm:grid-cols-4">
        <div class="rounded-lg bg-muted/30 p-4"><div class="text-xs text-muted-foreground">Sales</div><div class="text-lg font-semibold">{{ $summary['sales_count'] }} · {{ Money::format($summary['sales_total'], $currency) }}</div></div>
        <div class="rounded-lg bg-muted/30 p-4"><div class="text-xs text-muted-foreground">Refunds</div><div class="text-lg font-semibold">{{ $summary['refunds_count'] }} · {{ Money::format($summary['refunds_total'], $currency) }}</div></div>
        <div class="rounded-lg bg-muted/30 p-4"><div class="text-xs text-muted-foreground">Cash expected in the drawer</div><div class="text-lg font-semibold">{{ Money::format($summary['expected_cash'], $currency) }}</div></div>
        @unless($isOpen)
            <div class="rounded-lg bg-muted/30 p-4"><div class="text-xs text-muted-foreground">Counted · difference</div><div class="text-lg font-semibold {{ $summary['difference'] < 0 ? 'text-red-600' : '' }}">{{ Money::format((int) $summary['counted_cash'], $currency) }} · {{ Money::format((int) $summary['difference'], $currency) }}</div></div>
        @endunless
    </div>

    <div class="kt-card"><div class="kt-card-content grid gap-4 text-sm sm:grid-cols-2">
        <div>
            <h2 class="mb-2 font-semibold">Taken by payment method</h2>
            <p class="mb-2 text-xs text-muted-foreground">Check these against the card machine and the mobile money statement.</p>
            <ul class="grid gap-1">
                <li class="flex justify-between"><span>Opening float</span><span>{{ Money::format((int) $shift->opening_float, $currency) }}</span></li>
                @forelse($summary['by_method'] as $method => $total)
                    <li class="flex justify-between"><span>{{ PosPayment::METHODS[$method] ?? $method }}</span><span>{{ Money::format($total, $currency) }}</span></li>
                @empty
                    <li class="text-muted-foreground">No payments yet.</li>
                @endforelse
            </ul>
        </div>
        <div>
            <h2 class="mb-2 font-semibold">Cash in and out</h2>
            <ul class="grid gap-1">
                @forelse($shift->cashMovements as $movement)
                    <li class="flex justify-between"><span>{{ PosCashMovement::KINDS[$movement->kind] ?? $movement->kind }}: {{ $movement->reason }}</span><span>{{ $movement->kind === 'pay_in' ? '' : '−' }}{{ Money::format($movement->amount, $currency) }}</span></li>
                @empty
                    <li class="text-muted-foreground">None.</li>
                @endforelse
            </ul>
            @if($isOpen && $canAct)
                <form method="POST" action="{{ route('point-of-sale.shifts.cash', $shift->uuid) }}" class="mt-3 grid gap-2 sm:grid-cols-2 sm:items-end" x-data="{ kind: 'pay_in' }">
                    @csrf
                    <select name="kind" x-model="kind" class="kt-input">@foreach(PosCashMovement::KINDS as $kind => $label)<option value="{{ $kind }}">{{ $label }}</option>@endforeach</select>
                    <input name="amount" type="number" step="0.01" min="0.01" required placeholder="Amount" class="kt-input">
                    <input name="reason" required maxlength="255" placeholder="What for" class="kt-input">
                    <select name="account_id" x-show.important="kind === 'pay_out'" class="kt-input"><option value="">Book to cash over and short</option>@foreach($expenseAccounts as $account)<option value="{{ $account->id }}">{{ $account->code }} {{ $account->name }}</option>@endforeach</select>
                    <button type="submit" class="kt-btn kt-btn-sm kt-btn-outline">Record</button>
                </form>
            @endif
        </div>
    </div></div>

    @if($shift->notes)
        <div class="rounded-lg bg-muted/30 p-4 text-sm"><span class="text-xs text-muted-foreground">Notes:</span> {{ $shift->notes }}</div>
    @endif

    @if($shift->status === 'closed')
        @can('pos.approve')
            <form method="POST" action="{{ route('point-of-sale.shifts.approve', $shift->uuid) }}" class="kt-card"><div class="kt-card-content flex flex-wrap items-center justify-between gap-3 text-sm">
                @csrf
                <p class="text-muted-foreground">Check the count and the takings above. Approving posts the shift to the books as one journal.</p>
                <button type="submit" class="kt-btn kt-btn-sm kt-btn-primary">Approve shift</button>
            </div></form>
        @endcan
    @endif

    @if($isOpen && $canAct)
        <form method="POST" action="{{ route('point-of-sale.shifts.close', $shift->uuid) }}" class="kt-card"
              x-data="{ counts: {}, manual: '', get total() { return Object.entries(this.counts).reduce((sum, [minor, n]) => sum + Number(minor) * (Number(n) || 0), 0) } }">
            <div class="kt-card-content grid gap-4 text-sm">
                @csrf
                <h2 class="font-semibold">Close shift</h2>
                <p class="text-xs text-muted-foreground">Count the cash in the drawer. Enter how many of each note and coin, or type the total.</p>
                <div class="grid grid-cols-3 gap-2 sm:grid-cols-6">
                    @foreach($denominations as $minor)
                        <label class="grid gap-1 text-xs">{{ Money::format($minor, $currency) }}<input type="number" min="0" step="1" x-model="counts[{{ $minor }}]" class="kt-input"></label>
                    @endforeach
                </div>
                <label class="grid max-w-xs gap-1">Counted cash
                    <input name="counted_cash" type="number" step="0.01" min="0" required class="kt-input"
                           x-bind:value="total > 0 ? (total / 100).toFixed(2) : manual" x-on:input="manual = $event.target.value; counts = {}">
                </label>
                <label class="grid gap-1">Notes<textarea name="notes" rows="2" maxlength="1000" class="kt-input"></textarea></label>
                <div><button type="submit" class="kt-btn kt-btn-primary">Close shift</button></div>
            </div>
        </form>
    @endif
</div>
@endsection
