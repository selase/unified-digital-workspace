@extends('layouts.metronic.app')

@section('title', 'Home care billing')

@php
    use App\Modules\Finance\Support\Money;
    $reasons = ['no_payer' => 'No billing contact for this client', 'no_rate' => 'No rate for this visit type'];
@endphp

@section('content')
<div class="flex flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div><h1 class="text-xl font-bold text-foreground">Billing</h1><p class="text-xs text-muted-foreground">Turn approved visits into draft invoices in Finance, one per payer.</p></div>
        <a class="kt-btn kt-btn-outline kt-btn-sm" href="{{ route('home-care.billing.rates') }}">Rates</a>
    </div>

    @include('home-care::partials-alerts')
    @foreach((array) session('invoice_links', []) as $link)<a class="text-sm underline" href="{{ $link['url'] }}">Open the draft for {{ $link['label'] }}</a>@endforeach

    @if(! $enabled)
        <div class="rounded-lg bg-muted/30 p-4 text-sm">Billing creates invoices in Finance, which is not switched on for this organisation.</div>
    @elseif($timezone === null)
        <div class="rounded-lg bg-muted/30 p-4 text-sm">Choose your timezone in <a class="underline" href="{{ route('home-care.schedule.setup') }}">Schedule setup</a> first.</div>
    @else
        <form method="GET" class="flex flex-wrap items-end gap-2 text-sm">
            <label class="grid gap-1 text-xs">From<input type="date" name="from" value="{{ $from->toDateString() }}" class="kt-input w-auto"></label>
            <label class="grid gap-1 text-xs">To<input type="date" name="to" value="{{ $to->toDateString() }}" class="kt-input w-auto"></label>
            <button class="kt-btn kt-btn-outline kt-btn-sm" type="submit">Show</button>
        </form>

        @if($preview['waiting'] > 0)<div class="rounded-lg bg-muted/30 p-3 text-sm text-amber-700">{{ $preview['waiting'] }} visit(s) in this period are still waiting for review and are not included. <a class="underline" href="{{ route('home-care.review.index') }}">Review them</a></div>@endif

        <div class="kt-card"><div class="kt-card-content flex flex-col gap-3">
            <h2 class="font-semibold">Ready to bill ({{ $preview['ready']->count() }} visits)</h2>
            @forelse($preview['ready']->groupBy(fn ($row) => $row['payer']->contact_id) as $contactId => $rows)
                <div class="rounded-lg bg-muted/30 p-3 text-sm">
                    <div class="flex items-center justify-between gap-2"><strong>{{ $contacts[$contactId]->name ?? 'Contact #'.$contactId }}</strong><strong>{{ Money::format($rows->sum('amount'), $currency) }}</strong></div>
                    @foreach($rows->groupBy(fn ($row) => $row['visit']->client_id.'-'.$row['rate']->id) as $group)
                        @php($first = $group->first())
                        <div class="text-xs text-muted-foreground">{{ $first['visit']->client->beneficiary->full_name }} · {{ $first['visit']->type->name }} · {{ $group->count() }} visit(s)@if($first['rate']->unit === 'hour'), {{ number_format($group->sum('quantity') / 1000, 2) }} h @endif at {{ Money::format($first['rate']->bill_rate, $currency) }} {{ $first['rate']->unit === 'hour' ? 'an hour' : 'a visit' }}</div>
                    @endforeach
                </div>
            @empty
                <p class="text-sm text-muted-foreground">Nothing is ready to bill for this period.</p>
            @endforelse
            @if($preview['ready']->isNotEmpty())
                <form method="POST" action="{{ route('home-care.billing.drafts') }}">@csrf<input type="hidden" name="from" value="{{ $from->toDateString() }}"><input type="hidden" name="to" value="{{ $to->toDateString() }}"><button class="kt-btn kt-btn-primary" type="submit">Create draft invoices</button></form>
            @endif
        </div></div>

        @if($preview['blocked']->isNotEmpty())
        <div class="kt-card"><div class="kt-card-content flex flex-col gap-2">
            <h2 class="font-semibold">Cannot be billed yet ({{ $preview['blocked']->count() }})</h2>
            @foreach($preview['blocked'] as $row)
                <div class="rounded-lg bg-muted/30 p-3 text-sm"><strong>{{ $row['visit']->client->beneficiary->full_name }}</strong> · {{ $row['visit']->type->name }} · {{ $row['visit']->starts_at->copy()->timezone($timezone)->format('D j M') }} <span class="text-amber-700">· {{ $reasons[$row['reason']] }}</span></div>
            @endforeach
        </div></div>
        @endif
    @endif
</div>
@endsection
