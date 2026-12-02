@extends('layouts.metronic.app')

@section('title', 'Visit')

@php
    use App\Modules\HomeCare\Models\HcVisit;
    $start = $visit->starts_at->copy()->timezone($timezone);
    $end = $visit->ends_at->copy()->timezone($timezone);
    $name = fn ($employee) => trim($employee->first_name.' '.$employee->last_name);
@endphp

@section('content')
<div class="flex flex-col gap-6">
    <div>
        <a class="text-xs text-muted-foreground" href="{{ route('home-care.schedule.board', ['week' => $start->toDateString()]) }}">← Schedule</a>
        <h1 class="text-xl font-bold text-foreground">{{ $visit->client->beneficiary->full_name }} · {{ $visit->type->name }}</h1>
        <p class="text-xs text-muted-foreground">{{ $start->format('l j F Y, H:i') }}–{{ $end->format('H:i') }} ({{ $timezone }}) · {{ $visit->client->area ?: $visit->client->city }}</p>
    </div>

    @include('home-care::partials-alerts')

    <div class="kt-card"><div class="kt-card-content flex flex-col gap-2 text-sm">
        <div><strong>Status:</strong> {{ $visit->isCancelled() ? 'Cancelled ('.(HcVisit::CANCEL_REASONS[$visit->cancel_reason] ?? 'no reason').')' : ($visit->employee ? 'Assigned to '.$name($visit->employee) : 'Open') }}</div>
        @if($visit->differs_from_template)<div class="text-amber-700">This visit no longer matches its recurring template.</div>@endif
        @if($visit->needs_attention)<div class="text-red-700">Needs attention: {{ $visit->needs_attention }}</div>@endif
        @if($visit->override_reason)<div class="rounded-lg bg-muted/30 p-3">Assigned with warnings: {{ implode(' ', $visit->override_warnings ?? []) }} Reason given: {{ $visit->override_reason }}</div>@endif
        @if($visit->notes)<div>{{ $visit->notes }}</div>@endif
    </div></div>

    @if($canManage && ! $visit->isCancelled() && $visit->starts_at->isFuture())
        <div class="kt-card"><div class="kt-card-content flex flex-col gap-3">
            <h2 class="font-semibold">Who can go</h2>
            @forelse($suggestions as $row)
                @php($check = $row['eligibility'])
                <div class="rounded-lg bg-muted/30 p-3 text-sm">
                    <div class="flex items-center justify-between gap-3">
                        <strong>{{ $name($row['employee']) }}@if($check->preferred) <span class="text-green-700">· preferred</span>@endif</strong>
                        @if($visit->employee_id === $row['employee']->id)
                            <span class="text-xs text-muted-foreground">Currently assigned</span>
                        @elseif($check->eligible())
                            <form method="POST" action="{{ route('home-care.visits.assign', $visit->uuid) }}" class="flex flex-wrap items-center gap-2">
                                @csrf <input type="hidden" name="employee_id" value="{{ $row['employee']->id }}">
                                @if($check->warnings !== [])<label class="flex items-center gap-1 text-xs"><input type="checkbox" name="override" value="1" required> Assign anyway</label><input name="override_reason" class="kt-input" placeholder="Reason" required>@endif
                                <button class="kt-btn kt-btn-xs kt-btn-primary" type="submit">Assign</button>
                            </form>
                        @endif
                    </div>
                    @foreach($check->blocks as $reason)<div class="text-red-700">✕ {{ $reason }}</div>@endforeach
                    @foreach($check->warnings as $reason)<div class="text-amber-700">! {{ $reason }}</div>@endforeach
                    @if($check->eligible() && $check->warnings === [])<div class="text-green-700">✓ Free and eligible</div>@endif
                </div>
            @empty
                <p class="text-sm text-muted-foreground">No caregivers yet. Add some in Schedule setup.</p>
            @endforelse
        </div></div>

        <div class="grid gap-4 md:grid-cols-2">
            <div class="kt-card"><div class="kt-card-content flex flex-col gap-2 text-sm">
                <h2 class="font-semibold">Move this visit</h2>
                <form method="POST" action="{{ route('home-care.visits.reschedule', $visit->uuid) }}" class="grid gap-2">
                    @csrf
                    <input type="date" name="date" value="{{ $start->toDateString() }}" class="kt-input" required><input type="time" name="time" value="{{ $start->format('H:i') }}" class="kt-input" required>
                    <input type="number" name="minutes" value="{{ (int) $visit->starts_at->diffInMinutes($visit->ends_at) }}" class="kt-input" required>
                    @if($visit->employee)<label class="flex items-center gap-1 text-xs"><input type="checkbox" name="override" value="1"> Move anyway if warnings appear</label><input name="override_reason" class="kt-input" placeholder="Reason, if overriding">@endif
                    <button class="kt-btn kt-btn-outline" type="submit">Move</button>
                </form>
            </div></div>
            <div class="kt-card"><div class="kt-card-content flex flex-col gap-2 text-sm">
                <h2 class="font-semibold">Other actions</h2>
                @if($visit->employee)<form method="POST" action="{{ route('home-care.visits.unassign', $visit->uuid) }}">@csrf<button class="kt-btn kt-btn-outline" type="submit">Remove caregiver</button></form>@endif
                <form method="POST" action="{{ route('home-care.visits.cancel', $visit->uuid) }}" class="grid gap-2">
                    @csrf
                    <select name="reason" class="kt-input" required><option value="">Why is it cancelled?</option>@foreach(HcVisit::CANCEL_REASONS as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
                    <button class="kt-btn kt-btn-outline" type="submit">Cancel visit</button>
                </form>
            </div></div>
        </div>
    @elseif($canManage && $visit->isCancelled() && $visit->starts_at->isFuture())
        <form method="POST" action="{{ route('home-care.visits.reopen', $visit->uuid) }}">@csrf<button class="kt-btn kt-btn-primary" type="submit">Reopen visit</button></form>
    @endif
</div>
@endsection
