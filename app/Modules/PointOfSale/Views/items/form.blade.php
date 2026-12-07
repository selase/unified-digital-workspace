@extends('layouts.metronic.app')

@section('title', $item ? 'Edit item' : 'Add item')

@php
    use App\Modules\Finance\Support\Money;
    $features = $settings->features ?? [];
    $fin = $item?->finItem;
@endphp

@section('content')
<div class="flex max-w-3xl flex-col gap-6">
    <div>
        <a href="{{ route('point-of-sale.items.index') }}" class="text-xs text-muted-foreground">← Items</a>
        <h1 class="text-xl font-bold text-foreground">{{ $item ? 'Edit '.$fin?->name : 'Add item' }}</h1>
    </div>

    @include('point-of-sale::partials-alerts')

    <form method="POST" action="{{ $item ? route('point-of-sale.items.update', $item->uuid) : route('point-of-sale.items.store') }}" class="kt-card">
        <div class="kt-card-content grid gap-4 text-sm sm:grid-cols-2">
            @csrf
            @if($item) @method('PUT') @endif
            <label class="grid gap-1 sm:col-span-2">Name<input name="name" value="{{ old('name', $fin?->name) }}" required maxlength="255" class="kt-input"></label>
            <label class="grid gap-1">SKU<input name="sku" value="{{ old('sku', $fin?->sku) }}" maxlength="64" class="kt-input"></label>
            <label class="grid gap-1">Price at the till {{ $settings->prices_include_tax ? '(including tax)' : '(before tax)' }}
                <input name="price" type="number" step="0.01" min="0" value="{{ old('price', $item ? Money::input($item->shelf_price) : '') }}" required class="kt-input">
            </label>
            <label class="grid gap-1">Tax
                <select name="tax_id" class="kt-input">
                    <option value="">No tax</option>
                    @foreach($taxes as $tax)<option value="{{ $tax->id }}" @selected((int) old('tax_id', $fin?->tax_id) === $tax->id)>{{ $tax->name }}</option>@endforeach
                </select>
            </label>
            <label class="grid gap-1">Category
                <select name="category_id" class="kt-input">
                    <option value="">None</option>
                    @foreach($categories as $category)<option value="{{ $category->id }}" @selected((int) old('category_id', $item?->category_id) === $category->id)>{{ $category->name }}</option>@endforeach
                </select>
            </label>
            @if($features['barcodes'] ?? false)
                <label class="grid gap-1">Barcode<input name="barcode" value="{{ old('barcode', $item?->barcodes->first()?->code) }}" maxlength="64" class="kt-input" autocomplete="off"></label>
            @endif
            @if($features['quick_keys'] ?? false)
                <label class="grid gap-1">Quick key position<input name="quick_key_position" type="number" min="1" max="200" value="{{ old('quick_key_position', $item?->quick_key_position) }}" class="kt-input" placeholder="Not on quick keys"></label>
            @endif
            <div class="grid gap-2 sm:col-span-2">
                @if(! $fin?->track_stock)
                    <label class="flex items-center gap-2"><input type="checkbox" name="track_stock" value="1" @checked(old('track_stock', $item === null))> Track stock</label>
                @else
                    <p class="text-xs text-muted-foreground">Stock is tracked. Record deliveries and counts under Finance → Items.</p>
                @endif
                @if(! $item)
                    <label class="grid max-w-xs gap-1">Opening stock<input name="opening_quantity" type="number" step="0.001" min="0" value="{{ old('opening_quantity') }}" class="kt-input"></label>
                @endif
                @if($features['weighed_items'] ?? false)
                    <label class="flex items-center gap-2"><input type="hidden" name="sold_by_weight" value="0"><input type="checkbox" name="sold_by_weight" value="1" @checked(old('sold_by_weight', $item?->sold_by_weight))> Sold by weight (price is per kg)</label>
                @endif
                @if($features['prescriptions'] ?? false)
                    <label class="flex items-center gap-2"><input type="hidden" name="prescription_only" value="0"><input type="checkbox" name="prescription_only" value="1" @checked(old('prescription_only', $item?->prescription_only))> Prescription only</label>
                @endif
                <label class="flex items-center gap-2"><input type="hidden" name="is_visible" value="0"><input type="checkbox" name="is_visible" value="1" @checked(old('is_visible', $item?->is_visible ?? true))> Show at the till</label>
            </div>
            <div class="sm:col-span-2"><button type="submit" class="kt-btn kt-btn-primary">{{ $item ? 'Save item' : 'Add item' }}</button></div>
        </div>
    </form>
</div>
@endsection
