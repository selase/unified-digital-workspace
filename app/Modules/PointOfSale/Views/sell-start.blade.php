@extends('layouts.metronic.app')

@section('title', 'Sell')

@section('content')
<div class="mx-auto flex max-w-xl flex-col gap-6">
    <div>
        <a href="{{ route('point-of-sale.index') }}" class="text-xs text-muted-foreground">← Point of Sale</a>
        <h1 class="text-xl font-bold text-foreground">Sell</h1>
    </div>

    @include('point-of-sale::partials-alerts')

    @if($registers->isEmpty())
        <div class="rounded-lg bg-muted/30 p-4 text-sm text-muted-foreground">There are no active tills. A manager can add one under Tills.</div>
    @elseif(! $register)
        <div class="kt-card"><div class="kt-card-content grid gap-2 text-sm">
            <h2 class="font-semibold">Which till are you on?</h2>
            @foreach($registers as $option)
                <a href="{{ route('point-of-sale.sell.index', ['register' => $option->id]) }}" class="rounded-lg bg-muted/30 p-3 hover:bg-muted/50">{{ $option->name }}</a>
            @endforeach
        </div></div>
    @else
        <div class="kt-card"><div class="kt-card-content grid gap-3 text-sm">
            <h2 class="font-semibold">{{ $register->name }}</h2>
            <p class="text-muted-foreground">Open a shift to start selling. Count the cash in the drawer first.</p>
            @can('pos.shift.own')
                <form method="POST" action="{{ route('point-of-sale.shifts.store') }}" class="flex flex-wrap items-end gap-2">
                    @csrf
                    <input type="hidden" name="register_id" value="{{ $register->id }}">
                    <input type="hidden" name="return_to" value="sell">
                    <label class="grid gap-1 text-xs">Cash in the drawer<input name="opening_float" type="number" step="0.01" min="0" value="0" required class="kt-input"></label>
                    <button type="submit" class="kt-btn kt-btn-primary">Open shift</button>
                </form>
            @else
                <p class="text-muted-foreground">Ask someone who can open shifts to open one on this till.</p>
            @endcan
            @if($registers->count() > 1)<a href="{{ route('point-of-sale.sell.index') }}" class="text-xs text-muted-foreground underline">Choose another till</a>@endif
        </div></div>
    @endif
</div>
@endsection
