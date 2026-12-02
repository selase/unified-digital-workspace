@extends('home-care::family.layout')

@section('title', 'Care visits')

@php use App\Modules\Finance\Support\Money; @endphp

@section('content')
<div class="row"><div><h1>Care for {{ $summary['client'] }}</h1><div class="muted">{{ $organisation }} · signed in as {{ $contact->name }}</div></div>
    <form method="POST" action="{{ route('home-care.family.logout', ['tenant' => $tenant->slug]) }}">@csrf<button class="btn light" type="submit">Sign out</button></form></div>

<div class="card"><h2>Coming up (next {{ \App\Modules\HomeCare\Services\FamilyPortal::UPCOMING_DAYS }} days)</h2>
    @forelse($summary['upcoming'] as $visit)
        <div class="visit"><strong>{{ $visit['date'] }}, {{ $visit['time'] }}</strong> · {{ $visit['type'] }}<small>{{ $visit['status'] }} · {{ $visit['caregiver'] ?: 'Caregiver to be confirmed' }}</small></div>
    @empty
        <p class="muted">No visits are planned in the next {{ \App\Modules\HomeCare\Services\FamilyPortal::UPCOMING_DAYS }} days.</p>
    @endforelse
</div>

<div class="card"><h2>Recent visits (last {{ \App\Modules\HomeCare\Services\FamilyPortal::RECENT_DAYS }} days)</h2>
    @forelse($summary['recent'] as $visit)
        <div class="visit"><strong>{{ $visit['date'] }}, {{ $visit['time'] }}</strong> · {{ $visit['type'] }}<small>{{ $visit['status'] }}@if($visit['caregiver']) · {{ $visit['caregiver'] }}@endif</small>
            @if($visit['tasks'] !== [])<small>Care given: {{ implode(', ', $visit['tasks']) }}</small>@endif</div>
    @empty
        <p class="muted">No visits in the last {{ \App\Modules\HomeCare\Services\FamilyPortal::RECENT_DAYS }} days.</p>
    @endforelse
</div>

@if($summary['invoices']->isNotEmpty())
<div class="card"><h2>Invoices</h2>
    @foreach($summary['invoices'] as $invoice)
        <div class="visit"><div class="row"><span><strong>{{ $invoice->number }}</strong> · {{ $invoice->issue_date->format('j M Y') }}<small>{{ ucfirst(str_replace('_', ' ', $invoice->status)) }}</small></span><strong>{{ Money::format($invoice->total, $currency) }}</strong></div>
            @if($payUrls[$invoice->id] ?? null)<a class="btn" href="{{ $payUrls[$invoice->id] }}">Pay online</a>@endif</div>
    @endforeach
</div>
@endif

<p class="muted" style="margin-top:16px;">For anything else, please contact {{ $organisation }}.</p>
@endsection
