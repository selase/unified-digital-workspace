@extends('layouts.metronic.app')

@section('title', 'Receipt '.$sale->number)

@php
    use App\Modules\Finance\Support\Money;
    use App\Modules\PointOfSale\Models\PosPayment;
    $methods = ['cash' => 'Cash', 'card' => 'Card', 'momo_manual' => 'Mobile money transfer', 'other' => 'Other'];
    $quantity = fn (int $thousandths): string => rtrim(rtrim(number_format($thousandths / 1000, 3), '0'), '.');
@endphp

@section('content')
<div class="flex max-w-4xl flex-col gap-6">
    <div>
        <a href="{{ route('point-of-sale.sales.index') }}" class="text-xs text-muted-foreground">← Sales</a>
        <h1 class="text-xl font-bold text-foreground">{{ $sale->isRefund() ? 'Return' : 'Receipt' }} {{ $sale->number }}</h1>
        <p class="text-xs text-muted-foreground">
            {{ $sale->register?->name }} · {{ ($sale->completed_at ?? $sale->created_at)?->format('j M Y, H:i') }} · {{ str_replace('_', ' ', ucfirst($sale->status)) }}
            @if($sale->refundOf) · return of <a class="underline" href="{{ route('point-of-sale.sales.show', $sale->refundOf->uuid) }}">{{ $sale->refundOf->number }}</a>@endif
            @if($sale->void_reason) · voided: {{ $sale->void_reason }}@endif
        </p>
    </div>

    @include('point-of-sale::partials-alerts')

    <div class="kt-card"><div class="kt-card-content overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead><tr class="text-muted-foreground"><th class="py-2 pr-4">Item</th><th class="py-2 pr-4">Qty</th><th class="py-2 pr-4">Price</th><th class="py-2 pr-4">Discount</th><th class="py-2 pr-4 text-right">Total</th></tr></thead>
            <tbody>
            @foreach($sale->lines as $line)
                <tr class="border-t border-border/40">
                    <td class="py-2 pr-4">{{ $line->description }}@if($line->returned_thousandths > 0) <span class="text-xs text-muted-foreground">({{ $quantity($line->returned_thousandths) }} returned)</span>@endif @if($sale->isRefund() && ! $line->restock)<span class="text-xs text-muted-foreground">(not restocked)</span>@endif</td>
                    <td class="py-2 pr-4">{{ $quantity($line->quantity_thousandths) }}</td>
                    <td class="py-2 pr-4">{{ Money::format($line->unit_price) }}</td>
                    <td class="py-2 pr-4">{{ $line->discount ? Money::format($line->discount) : '—' }}</td>
                    <td class="py-2 text-right">{{ Money::format($line->line_total) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
        <dl class="mt-4 ml-auto grid max-w-xs grid-cols-2 gap-1 text-sm">
            @if($sale->discount_total)<dt class="text-muted-foreground">Discount</dt><dd class="text-right">{{ Money::format($sale->discount_total) }}</dd>@endif
            <dt class="text-muted-foreground">Tax included</dt><dd class="text-right">{{ Money::format($sale->tax_total) }}</dd>
            @if($sale->rounding)<dt class="text-muted-foreground">Rounding</dt><dd class="text-right">{{ Money::format($sale->rounding) }}</dd>@endif
            <dt class="font-semibold">Total</dt><dd class="text-right font-semibold">{{ Money::format($sale->total + $sale->rounding) }}</dd>
            @foreach($sale->payments as $payment)
                <dt class="text-muted-foreground">{{ PosPayment::METHODS[$payment->method] ?? $payment->method }}@if($payment->status !== 'paid') ({{ $payment->status }})@endif</dt>
                <dd class="text-right">{{ Money::format($payment->amount) }}</dd>
            @endforeach
            @if($sale->change_given)<dt class="text-muted-foreground">Change</dt><dd class="text-right">{{ Money::format($sale->change_given) }}</dd>@endif
        </dl>
    </div></div>

    @can('pos.sell')
        <div class="kt-card"><div class="kt-card-content grid gap-3 text-sm sm:grid-cols-3 sm:items-end">
            <a href="{{ route('point-of-sale.receipts.print', $sale->uuid) }}" target="_blank" class="kt-btn kt-btn-sm kt-btn-outline">Print receipt</a>
            <form method="POST" action="{{ route('point-of-sale.receipts.email', $sale->uuid) }}" class="flex gap-2">@csrf<input name="email" type="email" required placeholder="Email the receipt" class="kt-input"><button type="submit" class="kt-btn kt-btn-sm kt-btn-outline">Send</button></form>
            <form method="POST" action="{{ route('point-of-sale.receipts.sms', $sale->uuid) }}" class="flex gap-2">@csrf<input name="phone" type="tel" required placeholder="Text the receipt" class="kt-input"><button type="submit" class="kt-btn kt-btn-sm kt-btn-outline">Send</button></form>
        </div></div>
    @endcan

    @if($sale->refunds->isNotEmpty())
        <div class="rounded-lg bg-muted/30 p-4 text-sm">Returns:
            @foreach($sale->refunds as $refund)<a class="underline" href="{{ route('point-of-sale.sales.show', $refund->uuid) }}">{{ $refund->number }}</a> ({{ Money::format($refund->total) }})@if(! $loop->last), @endif @endforeach
        </div>
    @endif

    @can('pos.sell')
        @if($canVoid)
            <form method="POST" action="{{ route('point-of-sale.sales.void', $sale->uuid) }}" class="kt-card"><div class="kt-card-content grid gap-3 text-sm sm:grid-cols-4 sm:items-end">
                @csrf
                <div class="sm:col-span-4"><h2 class="font-semibold">Void this sale</h2><p class="text-xs text-muted-foreground">Undoes the whole sale and puts the items back. Your own sale within 5 minutes needs no manager.</p></div>
                <label class="grid gap-1 text-xs sm:col-span-2">Reason<input name="reason" required maxlength="255" class="kt-input"></label>
                @include('point-of-sale::sales.partials-approval')
                <button type="submit" class="kt-btn kt-btn-sm kt-btn-outline">Void sale</button>
            </div></form>
        @endif

        @if($canReturn)
            <form method="POST" action="{{ route('point-of-sale.sales.refund', $sale->uuid) }}" class="kt-card"><div class="kt-card-content grid gap-3 text-sm">
                @csrf
                <h2 class="font-semibold">Return items</h2>
                @foreach($sale->lines as $line)
                    @php $left = $line->quantity_thousandths - $line->returned_thousandths; @endphp
                    @if($left > 0)
                        <div class="grid items-end gap-2 rounded-lg bg-muted/30 p-3 sm:grid-cols-4">
                            <span class="sm:col-span-2">{{ $line->description }} <span class="text-xs text-muted-foreground">({{ $quantity($left) }} can be returned)</span></span>
                            <label class="grid gap-1 text-xs">Quantity<input name="lines[{{ $line->id }}][quantity]" type="number" step="0.001" min="0" max="{{ $left / 1000 }}" value="0" class="kt-input"></label>
                            <label class="flex items-center gap-2 text-xs"><input type="hidden" name="lines[{{ $line->id }}][restock]" value="0"><input type="checkbox" name="lines[{{ $line->id }}][restock]" value="1" checked> Put back in stock</label>
                        </div>
                    @endif
                @endforeach
                <div class="grid gap-2 sm:grid-cols-4 sm:items-end">
                    <label class="grid gap-1 text-xs">Money goes back by<select name="method" class="kt-input">@foreach($methods as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label>
                    <label class="grid gap-1 text-xs">Reference (card or transfer)<input name="reference" maxlength="120" class="kt-input"></label>
                    @include('point-of-sale::sales.partials-approval')
                </div>
                <div><button type="submit" class="kt-btn kt-btn-sm kt-btn-primary">Record return</button></div>
            </div></form>
        @endif
    @endcan
</div>
@endsection
