@extends('layouts.metronic.app')

@section('title', 'Visit review')

@php use App\Modules\HomeCare\Models\HcVisit; use App\Modules\HomeCare\Models\HcVisitIncident; @endphp

@section('content')
<div class="flex flex-col gap-6">
    <div>
        <h1 class="text-xl font-bold text-foreground">Visit review</h1>
        <p class="text-xs text-muted-foreground">Visits that did not go exactly to plan. Clean visits are approved automatically and do not appear here.</p>
    </div>

    @include('home-care::partials-alerts')

    <div class="kt-card"><div class="kt-card-content flex flex-col gap-2">
        <h2 class="font-semibold">Waiting for review ({{ $visits->count() }})</h2>
        @forelse($visits as $visit)
            <a class="rounded-lg bg-muted/30 p-3 text-sm hover:bg-muted/50" href="{{ route('home-care.review.show', $visit->uuid) }}">
                <div class="flex items-center justify-between gap-2"><strong>{{ $visit->client->beneficiary->full_name }} · {{ $visit->type->name }}</strong><span class="text-xs text-muted-foreground">{{ $visit->starts_at->copy()->timezone($timezone)->format('D j M, H:i') }}</span></div>
                <div class="text-xs text-muted-foreground">{{ $visit->employee ? trim($visit->employee->first_name.' '.$visit->employee->last_name) : 'No caregiver' }} · {{ collect($visit->review_reasons ?? [])->map(fn ($code) => HcVisit::REASONS[$code] ?? $code)->implode(', ') }}</div>
                @if(in_array($visit->id, $ownIds, true))<div class="text-xs text-amber-700">You delivered this visit, so it needs a second reviewer.</div>@endif
            </a>
        @empty
            <p class="text-sm text-muted-foreground">Nothing is waiting for review.</p>
        @endforelse
    </div></div>

    <div class="kt-card"><div class="kt-card-content flex flex-col gap-2">
        <h2 class="font-semibold">Incidents ({{ $incidents->count() }})</h2>
        @forelse($incidents as $incident)
            <div class="rounded-lg bg-muted/30 p-3 text-sm">
                <div class="flex items-center justify-between gap-2"><strong>{{ HcVisitIncident::KINDS[$incident->kind] ?? 'Incident' }} · {{ $incident->visit->client->beneficiary->full_name }}</strong><span class="text-xs text-muted-foreground">{{ ucfirst($incident->status) }} · {{ $incident->reported_at->copy()->timezone($timezone)->format('D j M, H:i') }}</span></div>
                <p>{{ $incident->note }}</p>
                <div class="mt-2 flex flex-wrap items-center gap-2">
                    @if($incident->status === HcVisitIncident::OPEN)<form method="POST" action="{{ route('home-care.incidents.acknowledge', $incident->uuid) }}">@csrf<button class="kt-btn kt-btn-xs kt-btn-outline" type="submit">Acknowledge</button></form>@endif
                    <form method="POST" action="{{ route('home-care.incidents.close', $incident->uuid) }}" class="flex flex-wrap items-center gap-2">@csrf<input name="note" class="kt-input w-auto" placeholder="How it was resolved" required><button class="kt-btn kt-btn-xs kt-btn-primary" type="submit">Close</button></form>
                    <a class="text-xs underline" href="{{ route('home-care.review.show', $incident->visit->uuid) }}">Open visit</a>
                </div>
            </div>
        @empty
            <p class="text-sm text-muted-foreground">No open incidents.</p>
        @endforelse
    </div></div>

    <div class="kt-card"><div class="kt-card-content flex flex-col gap-2">
        <h2 class="font-semibold">Work that could not be applied ({{ $unmatched->count() }})</h2>
        <p class="text-xs text-muted-foreground">Things a caregiver recorded on their phone that the system refused, for example on a visit that was reassigned. Open the visit and use Record by hand if the work was real.</p>
        @forelse($unmatched as $event)
            <div class="rounded-lg bg-muted/30 p-3 text-sm">
                <strong>{{ trim((string) $event->employee?->first_name.' '.(string) $event->employee?->last_name) }}</strong> · {{ str_replace('_', ' ', $event->kind) }} · {{ $event->occurred_at->copy()->timezone($timezone)->format('D j M, H:i') }}
                <div class="text-xs text-red-700">{{ $event->message }}</div>
                @if($event->visit)<a class="text-xs underline" href="{{ route('home-care.review.show', $event->visit->uuid) }}">{{ $event->visit->client->beneficiary->full_name }}, {{ $event->visit->starts_at->copy()->timezone($timezone)->format('D j M, H:i') }}</a>@endif
            </div>
        @empty
            <p class="text-sm text-muted-foreground">Nothing refused.</p>
        @endforelse
    </div></div>
</div>
@endsection
