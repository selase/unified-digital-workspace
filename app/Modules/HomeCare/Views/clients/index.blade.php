@extends('layouts.metronic.app')

@section('title', 'Home care clients')

@php use App\Modules\HomeCare\Models\HcClient; @endphp

@section('content')
<div class="flex flex-col gap-6">
    <div>
        <h1 class="text-xl font-bold text-foreground">Clients</h1>
        <p class="text-xs text-muted-foreground">People you provide care to at home. Each client is also a Beneficiaries record, so consent and access logging apply.</p>
        @if($canManage)<a class="mt-2 inline-block text-xs underline" href="{{ route('home-care.clients.import') }}">Import clients from a spreadsheet</a>@endif
    </div>

    @include('home-care::partials-alerts')

    <form method="GET" class="flex flex-wrap items-end gap-2 text-sm">
        <input name="q" value="{{ $search }}" class="kt-input" placeholder="Search by name">
        <select name="status" class="kt-input"><option value="">All statuses</option>@foreach(HcClient::STATUSES as $key => $label)<option value="{{ $key }}" @selected($status === $key)>{{ $label }}</option>@endforeach</select>
        <button class="kt-btn kt-btn-outline kt-btn-sm" type="submit">Filter</button>
    </form>

    <div class="kt-card"><div class="kt-card-content overflow-x-auto">
        <table class="w-full text-left text-sm">
            <thead><tr class="text-muted-foreground"><th class="py-2 pr-4">Client</th><th class="py-2 pr-4">Area</th><th class="py-2 pr-4">Status</th><th class="py-2 pr-4">Care plan review</th><th class="py-2"></th></tr></thead>
            <tbody>
            @forelse($clients as $client)
                @php($plan = $plans->get($client->id))
                <tr class="border-t border-border/40">
                    <td class="py-2 pr-4">{{ $client->beneficiary->full_name }} <span class="text-xs text-muted-foreground">{{ $client->beneficiary->reference }}</span></td>
                    <td class="py-2 pr-4">{{ $client->area ?: ($client->city ?: '—') }}</td>
                    <td class="py-2 pr-4">{{ HcClient::STATUSES[$client->status] }}</td>
                    <td class="py-2 pr-4">@if($plan?->review_on)<span class="{{ $plan->review_on->isPast() ? 'text-red-700' : '' }}">{{ $plan->review_on->format('d M Y') }}</span>@else — @endif</td>
                    <td class="py-2 text-right"><a class="kt-btn kt-btn-xs kt-btn-outline" href="{{ route('home-care.clients.show', $client->uuid) }}">Open</a></td>
                </tr>
            @empty
                <tr><td colspan="5" class="py-6 text-center text-muted-foreground">No clients yet.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div></div>

    @if($canManage)
        <div class="kt-card"><div class="kt-card-content">
            <h2 class="mb-3 text-sm font-semibold">Add a client</h2>
            <form method="POST" action="{{ route('home-care.clients.store') }}" class="grid gap-3 text-sm sm:grid-cols-3">
                @csrf
                <input name="full_name" required class="kt-input sm:col-span-2" placeholder="Full name" value="{{ old('full_name') }}">
                <input name="phone" class="kt-input" placeholder="Phone">
                <label class="grid gap-1 text-xs">Date of birth<input type="date" name="date_of_birth" class="kt-input"></label>
                <input name="gender" class="kt-input self-end" placeholder="Gender (optional)">
                <input name="language" class="kt-input self-end" placeholder="Preferred language">
                <input name="address_line1" class="kt-input sm:col-span-2" placeholder="Address line 1"><input name="address_line2" class="kt-input" placeholder="Address line 2">
                <input name="area" class="kt-input" placeholder="Area or neighbourhood"><input name="city" class="kt-input" placeholder="Town or city">
                <textarea name="care_needs" rows="2" class="kt-input sm:col-span-3" placeholder="What care is needed? (a summary; the full assessment comes later)"></textarea>
                <button class="kt-btn kt-btn-primary sm:col-span-3" type="submit">Add client</button>
            </form>
        </div></div>
    @endif
</div>
@endsection
