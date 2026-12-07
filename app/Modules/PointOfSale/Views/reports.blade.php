@extends('layouts.metronic.app')

@section('title', 'Till reports')

@php use App\Modules\Finance\Support\Money; use App\Modules\PointOfSale\Services\PosReports; @endphp

@section('content')
<div class="flex flex-col gap-6">
    <div>
        <a href="{{ route('point-of-sale.index') }}" class="text-xs text-muted-foreground">← Point of Sale</a>
        <h1 class="text-xl font-bold text-foreground">Till reports</h1>
        <p class="text-xs text-muted-foreground">Completed sales less returns. Voided and unpaid sales are left out.</p>
    </div>

    <form method="GET" class="flex flex-wrap items-end gap-2 text-sm">
        <label class="grid gap-1 text-xs">From<input type="date" name="from" value="{{ $from->format('Y-m-d') }}" class="kt-input"></label>
        <label class="grid gap-1 text-xs">To<input type="date" name="to" value="{{ $to->format('Y-m-d') }}" class="kt-input"></label>
        <label class="grid gap-1 text-xs">By<select name="group" class="kt-input">@foreach(PosReports::GROUPS as $key => $label)<option value="{{ $key }}" @selected($group === $key)>{{ $label }}</option>@endforeach</select></label>
        <button type="submit" class="kt-btn kt-btn-sm kt-btn-primary">Show</button>
        <a href="{{ request()->fullUrlWithQuery(['format' => 'csv']) }}" class="kt-btn kt-btn-sm kt-btn-outline">Download CSV</a>
    </form>

    <div class="grid gap-3 sm:grid-cols-3">
        <div class="rounded-lg bg-muted/30 p-4"><div class="text-xs text-muted-foreground">Total</div><div class="text-lg font-semibold">{{ Money::format((int) $rows->sum('total'), $currency) }}</div></div>
        <div class="rounded-lg bg-muted/30 p-4"><div class="text-xs text-muted-foreground">Tax</div><div class="text-lg font-semibold">{{ Money::format((int) $rows->sum('tax'), $currency) }}</div></div>
        <div class="rounded-lg bg-muted/30 p-4"><div class="text-xs text-muted-foreground">Before tax</div><div class="text-lg font-semibold">{{ Money::format((int) $rows->sum('net'), $currency) }}</div></div>
    </div>

    <div class="kt-card"><div class="kt-card-content overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead><tr class="text-muted-foreground"><th class="py-2 pr-4">{{ PosReports::GROUPS[$group] }}</th><th class="py-2 pr-4">Sales</th>@if(in_array($group, ['item', 'category'], true))<th class="py-2 pr-4">Quantity</th>@endif<th class="py-2 pr-4">Before tax</th><th class="py-2 pr-4">Tax</th><th class="py-2 text-right">Total</th></tr></thead>
            <tbody>
            @forelse($rows as $row)
                <tr class="border-t border-border/40">
                    <td class="py-2 pr-4">{{ $row['label'] }}</td><td class="py-2 pr-4">{{ $row['count'] }}</td>
                    @if(in_array($group, ['item', 'category'], true))<td class="py-2 pr-4">{{ rtrim(rtrim(number_format($row['quantity'] / 1000, 3), '0'), '.') }}</td>@endif
                    <td class="py-2 pr-4">{{ $group === 'payment_method' ? '—' : Money::format($row['net'], $currency) }}</td>
                    <td class="py-2 pr-4">{{ $group === 'payment_method' ? '—' : Money::format($row['tax'], $currency) }}</td>
                    <td class="py-2 text-right">{{ Money::format($row['total'], $currency) }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="py-4 text-muted-foreground">No sales in this period.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div></div>

    <div class="kt-card"><div class="kt-card-content">
        <h2 class="mb-1 text-sm font-semibold">Slow sellers</h2>
        <p class="mb-3 text-xs text-muted-foreground">Items in stock that have not sold in the last 30 days.</p>
        <ul class="grid gap-1 text-sm">
            @forelse($slowSellers as $item)
                <li class="flex justify-between rounded-lg bg-muted/30 px-3 py-2"><span>{{ $item['name'] }}</span><span class="text-muted-foreground">{{ rtrim(rtrim(number_format($item['on_hand'] / 1000, 3), '0'), '.') }} in stock</span></li>
            @empty
                <li class="text-muted-foreground">Everything in stock has sold recently.</li>
            @endforelse
        </ul>
    </div></div>
</div>
@endsection
