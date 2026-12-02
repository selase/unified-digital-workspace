@extends('layouts.metronic.app')

@section('title', 'Home care rates')

@php use App\Modules\Finance\Support\Money; use App\Modules\HomeCare\Models\HcServiceRate; @endphp

@section('content')
<div class="flex flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div><h1 class="text-xl font-bold text-foreground">Rates</h1><p class="text-xs text-muted-foreground">What you charge for each kind of visit. A rate for one client overrides the standard rate. The newest rate in force on the visit date applies.</p></div>
        <a class="kt-btn kt-btn-outline kt-btn-sm" href="{{ route('home-care.billing.index') }}">Billing</a>
    </div>

    @include('home-care::partials-alerts')

    <div class="kt-card"><div class="kt-card-content flex flex-col gap-2">
        @forelse($rates as $rate)
            <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-muted/30 p-3 text-sm {{ $rate->is_active ? '' : 'opacity-60' }}">
                <span><strong>{{ $types[$rate->visit_type_id]->name ?? 'Visit type' }}</strong> · {{ Money::format($rate->bill_rate, $currency) }} {{ HcServiceRate::UNITS[$rate->unit] }} · from {{ $rate->effective_from->format('j M Y') }} · {{ $rate->client_id ? 'for '.($clients[$rate->client_id]->beneficiary->full_name ?? 'one client') : 'standard' }}</span>
                <form method="POST" action="{{ route('home-care.billing.rates.toggle', $rate->uuid) }}">@csrf<button class="kt-btn kt-btn-xs kt-btn-outline" type="submit">{{ $rate->is_active ? 'Switch off' : 'Switch on' }}</button></form>
            </div>
        @empty
            <p class="text-sm text-muted-foreground">No rates yet.</p>
        @endforelse
    </div></div>

    <div class="kt-card"><div class="kt-card-content flex flex-col gap-3">
        <h2 class="font-semibold">Add a rate</h2>
        <form method="POST" action="{{ route('home-care.billing.rates.store') }}" class="grid gap-2 text-sm md:grid-cols-3">
            @csrf
            <select name="visit_type_uuid" class="kt-input" required><option value="">Visit type</option>@foreach($types as $type)<option value="{{ $type->uuid }}">{{ $type->name }}</option>@endforeach</select>
            <select name="unit" class="kt-input">@foreach(HcServiceRate::UNITS as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
            <input name="bill_rate" type="number" step="0.01" min="0.01" class="kt-input" placeholder="Rate in {{ $currency }}" required>
            <input name="effective_from" type="date" value="{{ today()->toDateString() }}" class="kt-input" required>
            <select name="client_uuid" class="kt-input"><option value="">Standard rate (all clients)</option>@foreach($clients as $client)<option value="{{ $client->uuid }}">Only {{ $client->beneficiary->full_name }}</option>@endforeach</select>
            <button class="kt-btn kt-btn-primary" type="submit">Add rate</button>
        </form>
    </div></div>

    <div class="kt-card"><div class="kt-card-content flex flex-col gap-2">
        <h2 class="font-semibold">Hourly billing step</h2>
        <p class="text-xs text-muted-foreground">Hourly visits are rounded up to this many minutes when billed. Use 1 to bill exact minutes, or 15 to bill in quarter hours.</p>
        <form method="POST" action="{{ route('home-care.billing.settings') }}" class="flex flex-wrap items-center gap-2 text-sm">@csrf<input name="billing_increment_minutes" type="number" min="1" max="60" value="{{ $increment }}" class="kt-input w-auto"><button class="kt-btn kt-btn-outline" type="submit">Save</button></form>
    </div></div>
</div>
@endsection
