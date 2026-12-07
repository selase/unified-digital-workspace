@extends('layouts.metronic.app')

@section('title', 'Point of Sale')

@section('content')
<div class="flex flex-col gap-4">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-xl font-bold text-foreground">Point of Sale</h1>
            <p class="text-xs text-muted-foreground">{{ App\Modules\PointOfSale\Support\Presets::LABELS[$settings->preset] ?? $settings->preset }}</p>
        </div>
        <div class="flex gap-2">
            @can('pos.sell')<a href="{{ route('point-of-sale.sell.index') }}" class="kt-btn kt-btn-sm kt-btn-primary">Start selling</a>@endcan
            @can('pos.manage')<a href="{{ route('point-of-sale.settings.edit') }}" class="kt-btn kt-btn-sm kt-btn-outline">Settings</a>@endcan
        </div>
    </div>

    @include('point-of-sale::partials-alerts')
</div>
@endsection
