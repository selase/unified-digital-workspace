@extends('layouts.metronic.app')

@section('title', 'Set up Point of Sale')

@php use App\Modules\PointOfSale\Support\Presets; @endphp

@section('content')
<div class="mx-auto flex max-w-2xl flex-col gap-6">
    <div>
        <h1 class="text-xl font-bold text-foreground">Set up Point of Sale</h1>
        <p class="text-xs text-muted-foreground">Two questions and you can start selling. You can change both later under Settings.</p>
    </div>

    @include('point-of-sale::partials-alerts')

    @can('pos.manage')
        <form method="POST" action="{{ route('point-of-sale.setup') }}" class="kt-card"><div class="kt-card-content grid gap-5">
            @csrf
            <fieldset class="grid gap-2">
                <legend class="mb-2 text-sm font-semibold">What kind of business is this?</legend>
                @foreach(Presets::LABELS as $type => $label)
                    @php $on = array_keys(array_filter(Presets::defaults($type))); @endphp
                    <label class="flex cursor-pointer items-start gap-3 rounded-lg bg-muted/30 p-3 text-sm hover:bg-muted/50">
                        <input type="radio" name="preset" value="{{ $type }}" @checked(old('preset', 'shop') === $type) class="mt-1">
                        <span><span class="font-medium">{{ $label }}</span>
                            <span class="block text-xs text-muted-foreground">Switches on: {{ collect($on)->map(fn ($f) => str_replace('_', ' ', $f))->implode(', ') }}</span></span>
                    </label>
                @endforeach
            </fieldset>
            <label class="grid gap-1 text-sm">Name your first till
                <input name="register_name" value="{{ old('register_name', 'Front counter') }}" required maxlength="80" class="kt-input">
            </label>
            <div><button type="submit" class="kt-btn kt-btn-primary">Start selling</button></div>
        </div></form>
    @else
        <div class="rounded-lg bg-muted/30 p-4 text-sm text-muted-foreground">Point of Sale has not been set up yet. Ask a manager to open this page and set it up.</div>
    @endcan
</div>
@endsection
