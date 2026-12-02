@extends('layouts.metronic.app')

@section('title', 'Review visit')

@php
    use App\Modules\HomeCare\Models\HcVisit;
    use App\Modules\HomeCare\Models\HcVisitIncident;
    $local = fn ($moment) => $moment?->copy()->timezone($timezone)->format('D j M, H:i');
    $who = fn ($employee) => $employee ? trim($employee->first_name.' '.$employee->last_name) : 'No caregiver';
    $status = $visit->review_status;
@endphp

@section('content')
<div class="flex flex-col gap-6">
    <div>
        <a class="text-xs text-muted-foreground" href="{{ route('home-care.review.index') }}">← Visit review</a>
        <h1 class="text-xl font-bold text-foreground">{{ $visit->client->beneficiary->full_name }} · {{ $visit->type->name }}</h1>
        <p class="text-xs text-muted-foreground">Booked {{ $local($visit->starts_at) }} to {{ $visit->ends_at->copy()->timezone($timezone)->format('H:i') }} · {{ $who($visit->employee) }}</p>
    </div>

    @include('home-care::partials-alerts')

    <div class="kt-card"><div class="kt-card-content flex flex-col gap-2 text-sm">
        <div><strong>Review:</strong> {{ ['auto_approved' => 'Approved automatically', 'needs_review' => 'Needs review', 'approved' => 'Approved', 'adjusted' => 'Adjusted and approved', 'rejected' => 'Rejected'][$status] ?? 'Not yet worked' }}@if($visit->approved_minutes !== null) · {{ $visit->approved_minutes }} minutes @endif</div>
        @if($visit->review_reasons)<div class="text-amber-700">{{ collect($visit->review_reasons)->map(fn ($code) => HcVisit::REASONS[$code] ?? $code)->implode(' · ') }}</div>@endif
        <div>Checked in: {{ $local($visit->checked_in_at) ?? '—' }} · Checked out: {{ $local($visit->checked_out_at) ?? '—' }} @if($visit->worked_minutes !== null)· {{ $visit->worked_minutes }} minutes worked @endif @if($visit->recorded_offline)· recorded offline @endif</div>
        @if($visit->check_in_lat !== null)<div>Location at check-in: <a class="underline" target="_blank" rel="noopener" href="https://www.openstreetmap.org/?mlat={{ $visit->check_in_lat }}&mlon={{ $visit->check_in_lng }}#map=18/{{ $visit->check_in_lat }}/{{ $visit->check_in_lng }}">map</a>@if($visit->check_in_accuracy_m) (±{{ $visit->check_in_accuracy_m }} m)@endif</div>@endif
        @if($visit->check_out_lat !== null)<div>Location at check-out: <a class="underline" target="_blank" rel="noopener" href="https://www.openstreetmap.org/?mlat={{ $visit->check_out_lat }}&mlon={{ $visit->check_out_lng }}#map=18/{{ $visit->check_out_lat }}/{{ $visit->check_out_lng }}">map</a>@if($visit->check_out_accuracy_m) (±{{ $visit->check_out_accuracy_m }} m)@endif</div>@endif
        @if($visit->not_delivered_reason)<div>Not delivered: {{ HcVisit::NOT_DELIVERED_REASONS[$visit->not_delivered_reason] ?? $visit->not_delivered_reason }}</div>@endif
        @if($visit->care_note)<div class="rounded-lg bg-muted/30 p-3">{{ $visit->care_note }}</div>@endif
        @if($visit->review_note)<div class="text-muted-foreground">Reviewer note: {{ $visit->review_note }}</div>@endif
    </div></div>

    @if($visit->tasks->isNotEmpty())
    <div class="kt-card"><div class="kt-card-content flex flex-col gap-1 text-sm"><h2 class="font-semibold">Tasks</h2>
        @foreach($visit->tasks as $task)<div class="rounded-lg bg-muted/30 p-2">{{ $task->done ? '✓' : '✕' }} {{ $task->title }}@if($task->note) <span class="text-muted-foreground">— {{ $task->note }}</span>@endif</div>@endforeach
    </div></div>
    @endif

    @if($visit->incidents->isNotEmpty())
    <div class="kt-card"><div class="kt-card-content flex flex-col gap-1 text-sm"><h2 class="font-semibold">Incidents</h2>
        @foreach($visit->incidents as $incident)<div class="rounded-lg bg-muted/30 p-2"><strong>{{ HcVisitIncident::KINDS[$incident->kind] ?? 'Incident' }}</strong> ({{ $incident->status }}): {{ $incident->note }}@if($incident->resolution_note) <span class="text-muted-foreground">Resolved: {{ $incident->resolution_note }}</span>@endif</div>@endforeach
    </div></div>
    @endif

    @if($ownVisit)
        <div class="rounded-lg bg-muted/30 p-3 text-sm text-amber-700">You delivered this visit, so another reviewer must decide it.</div>
    @else
        <div class="grid gap-4 md:grid-cols-2">
            @if($status === 'needs_review')
            <div class="kt-card"><div class="kt-card-content flex flex-col gap-2 text-sm"><h2 class="font-semibold">Decide</h2>
                @if($visit->worked_minutes !== null)<form method="POST" action="{{ route('home-care.review.approve', $visit->uuid) }}" class="grid gap-2">@csrf<input name="note" class="kt-input" placeholder="Note (optional)"><button class="kt-btn kt-btn-primary" type="submit">Approve as worked ({{ $visit->worked_minutes }} min)</button></form>@endif
                <form method="POST" action="{{ route('home-care.review.adjust', $visit->uuid) }}" class="grid gap-2">@csrf<input type="number" name="minutes" class="kt-input" placeholder="Minutes to pay and bill" required><input name="note" class="kt-input" placeholder="Why (required)" required><button class="kt-btn kt-btn-outline" type="submit">Adjust and approve</button></form>
                <form method="POST" action="{{ route('home-care.review.reject', $visit->uuid) }}" class="grid gap-2">@csrf<input name="note" class="kt-input" placeholder="Why (required)" required><button class="kt-btn kt-btn-outline" type="submit">Reject (no pay)</button></form>
            </div></div>
            @endif
            @if(in_array($status, ['auto_approved', 'approved', 'adjusted', 'rejected'], true))
            <div class="kt-card"><div class="kt-card-content text-sm"><form method="POST" action="{{ route('home-care.review.reopen', $visit->uuid) }}">@csrf<button class="kt-btn kt-btn-outline" type="submit">Reopen for review</button></form></div></div>
            @endif
            @if(in_array($status, [null, 'needs_review'], true) && $visit->employee_id && ! $visit->isCancelled())
            <div class="kt-card"><div class="kt-card-content flex flex-col gap-2 text-sm"><h2 class="font-semibold">Record by hand</h2>
                <form method="POST" action="{{ route('home-care.review.manual', $visit->uuid) }}" class="grid gap-2">@csrf
                    <input type="date" name="date" class="kt-input" value="{{ $visit->starts_at->copy()->timezone($timezone)->toDateString() }}" required>
                    <input type="time" name="in_time" class="kt-input" value="{{ $visit->starts_at->copy()->timezone($timezone)->format('H:i') }}" required><input type="time" name="out_time" class="kt-input" value="{{ $visit->ends_at->copy()->timezone($timezone)->format('H:i') }}" required>
                    <input name="reason" class="kt-input" placeholder="Why you are recording this (required)" required><button class="kt-btn kt-btn-outline" type="submit">Record and approve</button></form>
            </div></div>
            @endif
        </div>
    @endif

    <div class="kt-card"><div class="kt-card-content flex flex-col gap-1 text-sm"><h2 class="font-semibold">What the phone sent</h2>
        @forelse($visit->events as $event)<div class="rounded-lg bg-muted/30 p-2">{{ $local($event->occurred_at) }} · {{ $who($event->employee) }} · {{ str_replace('_', ' ', $event->kind) }}@if($event->source === 'offline') (offline)@endif @unless($event->accepted)<span class="text-red-700">— refused: {{ $event->message }}</span>@endunless</div>@empty<p class="text-muted-foreground">Nothing recorded by phone.</p>@endforelse
    </div></div>
</div>
@endsection
