@extends('layouts.metronic.app')

@section('title', 'Sales')

@php use App\Modules\Finance\Support\Money; @endphp

@section('content')
<div class="flex flex-col gap-6">
    <div>
        <a href="{{ route('point-of-sale.index') }}" class="text-xs text-muted-foreground">← Point of Sale</a>
        <h1 class="text-xl font-bold text-foreground">Sales</h1>
        <p class="text-xs text-muted-foreground">Find a receipt to reprint it, void it in the same shift, or take items back.</p>
    </div>

    @include('point-of-sale::partials-alerts')

    <form method="GET" class="flex max-w-md gap-2">
        <input name="q" value="{{ $term }}" placeholder="Receipt number" class="kt-input">
        <button type="submit" class="kt-btn kt-btn-sm kt-btn-outline">Find</button>
    </form>

    <div class="kt-card"><div class="kt-card-content overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead><tr class="text-muted-foreground"><th class="py-2 pr-4">Receipt</th><th class="py-2 pr-4">When</th><th class="py-2 pr-4">Till</th><th class="py-2 pr-4">Total</th><th class="py-2 pr-4">Status</th><th></th></tr></thead>
            <tbody>
            @forelse($sales as $sale)
                <tr class="border-t border-border/40">
                    <td class="py-2 pr-4">{{ $sale->number }}@if($sale->refund_of_sale_id) <span class="text-xs text-muted-foreground">(return)</span>@endif</td>
                    <td class="py-2 pr-4">{{ ($sale->completed_at ?? $sale->created_at)?->format('j M, H:i') }}</td>
                    <td class="py-2 pr-4">{{ $sale->register?->name }}</td>
                    <td class="py-2 pr-4">{{ Money::format((int) $sale->total) }}</td>
                    <td class="py-2 pr-4">{{ str_replace('_', ' ', ucfirst($sale->status)) }}</td>
                    <td class="py-2 text-right"><a href="{{ route('point-of-sale.sales.show', $sale->uuid) }}" class="kt-btn kt-btn-xs kt-btn-outline">Open</a></td>
                </tr>
            @empty
                <tr><td colspan="6" class="py-4 text-muted-foreground">No sales yet.</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="mt-3">{{ $sales->links() }}</div>
    </div></div>
</div>
@endsection
