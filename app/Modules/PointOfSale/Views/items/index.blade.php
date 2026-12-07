@extends('layouts.metronic.app')

@section('title', 'Till items')

@php use App\Modules\Finance\Support\Money; @endphp

@section('content')
<div class="flex flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <a href="{{ route('point-of-sale.index') }}" class="text-xs text-muted-foreground">← Point of Sale</a>
            <h1 class="text-xl font-bold text-foreground">Items</h1>
            <p class="text-xs text-muted-foreground">Items here are Finance items too, so invoices and the till share one price list and one stock figure.</p>
        </div>
        <a href="{{ route('point-of-sale.items.create') }}" class="kt-btn kt-btn-sm kt-btn-primary">Add item</a>
    </div>

    @include('point-of-sale::partials-alerts')

    <form method="GET" class="flex max-w-md gap-2">
        <input name="q" value="{{ $term }}" placeholder="Name, SKU or barcode" class="kt-input">
        <button type="submit" class="kt-btn kt-btn-sm kt-btn-outline">Search</button>
    </form>

    <div class="kt-card"><div class="kt-card-content overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead><tr class="text-muted-foreground"><th class="py-2 pr-4">Item</th><th class="py-2 pr-4">Category</th><th class="py-2 pr-4">Shelf price</th><th class="py-2 pr-4">In stock</th><th class="py-2"></th></tr></thead>
            <tbody>
            @forelse($items as $item)
                <tr class="border-t border-border/40">
                    <td class="py-2 pr-4">{{ $item->finItem?->name }}@if($item->finItem?->sku) <span class="text-xs text-muted-foreground">{{ $item->finItem->sku }}</span>@endif @unless($item->is_visible)<span class="text-xs text-muted-foreground">(hidden)</span>@endunless</td>
                    <td class="py-2 pr-4">{{ $item->category?->name ?? '—' }}</td>
                    <td class="py-2 pr-4">{{ Money::format($item->shelf_price) }}</td>
                    <td class="py-2 pr-4">{{ $onHand[$item->id] === null ? 'Not tracked' : rtrim(rtrim(number_format($onHand[$item->id] / 1000, 3), '0'), '.') }}</td>
                    <td class="py-2 text-right"><a href="{{ route('point-of-sale.items.edit', $item->uuid) }}" class="kt-btn kt-btn-xs kt-btn-outline">Edit</a></td>
                </tr>
            @empty
                <tr><td colspan="5" class="py-4 text-muted-foreground">No items yet. Add the things you sell.</td></tr>
            @endforelse
            </tbody>
        </table>
        <div class="mt-3">{{ $items->links() }}</div>
    </div></div>

    <div class="kt-card"><div class="kt-card-content">
        <h2 class="mb-3 text-sm font-semibold">Categories</h2>
        <ul class="mb-3 flex flex-wrap gap-2 text-sm">
            @forelse($categories as $category)
                <li class="flex items-center gap-2 rounded-lg bg-muted/30 px-3 py-1">
                    {{ $category->name }}
                    <form method="POST" action="{{ route('point-of-sale.categories.destroy', $category->uuid) }}">@csrf @method('DELETE')<button type="submit" class="text-xs text-muted-foreground" aria-label="Remove {{ $category->name }}">×</button></form>
                </li>
            @empty
                <li class="text-muted-foreground">No categories yet.</li>
            @endforelse
        </ul>
        <form method="POST" action="{{ route('point-of-sale.categories.store') }}" class="flex max-w-md gap-2">
            @csrf
            <input name="name" required maxlength="80" class="kt-input" placeholder="e.g. Drinks">
            <button type="submit" class="kt-btn kt-btn-sm kt-btn-outline">Add</button>
        </form>
    </div></div>
</div>
@endsection
