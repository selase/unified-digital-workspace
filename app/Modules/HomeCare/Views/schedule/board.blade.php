@extends('layouts.metronic.app')

@section('title', 'Schedule')

@php
    $local = fn ($moment) => $moment->copy()->timezone($timezone);
@endphp

@section('content')
<div class="flex flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div>
            <h1 class="text-xl font-bold text-foreground">Schedule</h1>
            <p class="text-xs text-muted-foreground">Who is visiting whom, by week. Times are in {{ $timezone ?: 'your timezone (not chosen yet)' }}.</p>
        </div>
        <div class="flex gap-2 text-sm">
            <a class="kt-btn kt-btn-outline kt-btn-sm" href="{{ route('home-care.schedule.open') }}">Open visits</a>
            <a class="kt-btn kt-btn-outline kt-btn-sm" href="{{ route('home-care.schedule.setup') }}">Schedule setup</a>
        </div>
    </div>

    @include('home-care::partials-alerts')

    @if($timezone === null)
        <div class="rounded-lg bg-muted/30 p-4 text-sm">Choose your timezone in <a class="underline" href="{{ route('home-care.schedule.setup') }}">Schedule setup</a> before scheduling. Visit times are read in it.</div>
    @else
        <form method="GET" class="flex flex-wrap items-end gap-2 text-sm">
            <input type="date" name="week" value="{{ $week->toDateString() }}" class="kt-input w-auto">
            <select name="mode" class="kt-input w-auto"><option value="caregivers" @selected($mode === 'caregivers')>By caregiver</option><option value="clients" @selected($mode === 'clients')>By client</option></select>
            <select name="area" class="kt-input w-auto"><option value="">All areas</option>@foreach($areas as $name)<option value="{{ $name }}" @selected($area === $name)>{{ $name }}</option>@endforeach</select>
            <select name="type" class="kt-input w-auto"><option value="">All visit types</option>@foreach($types as $kind)<option value="{{ $kind->uuid }}" @selected($type === $kind->uuid)>{{ $kind->name }}</option>@endforeach</select>
            <button class="kt-btn kt-btn-outline kt-btn-sm" type="submit">Show</button>
            <a class="kt-btn kt-btn-outline kt-btn-sm" href="{{ route('home-care.schedule.board', ['week' => $week->subWeek()->toDateString(), 'mode' => $mode, 'area' => $area, 'type' => $type]) }}">← Previous</a>
            <a class="kt-btn kt-btn-outline kt-btn-sm" href="{{ route('home-care.schedule.board', ['mode' => $mode, 'area' => $area, 'type' => $type]) }}">This week</a>
            <a class="kt-btn kt-btn-outline kt-btn-sm" href="{{ route('home-care.schedule.board', ['week' => $week->addWeek()->toDateString(), 'mode' => $mode, 'area' => $area, 'type' => $type]) }}">Next →</a>
        </form>

        @if($reviewCount > 0)<a class="rounded-lg bg-muted/30 p-3 text-sm text-amber-700 hover:bg-muted/50" href="{{ route('home-care.review.index') }}">{{ $reviewCount }} visit(s) need review →</a>@endif

        @if($beyondWindow)<div class="rounded-lg bg-muted/30 p-3 text-sm">Recurring visits are only generated a few weeks ahead, so this week shows one-off visits only.</div>@endif

        @if($open->isNotEmpty())
            <div class="kt-card"><div class="kt-card-content flex flex-col gap-2">
                <h2 class="font-semibold text-red-700">{{ $open->count() }} open visit(s) this week</h2>
                <div class="flex flex-wrap gap-2 text-sm">
                    @foreach($open as $visit)<a class="rounded-lg bg-muted/30 px-3 py-1 hover:bg-muted/50" href="{{ route('home-care.schedule.visit', $visit->uuid) }}">{{ $local($visit->starts_at)->format('D H:i') }} · {{ $visit->client->beneficiary->full_name }}</a>@endforeach
                </div>
            </div></div>
        @endif

        <div class="kt-card"><div class="kt-card-content overflow-x-auto">
            <table class="w-full min-w-[56rem] text-left text-sm">
                <thead><tr class="text-muted-foreground"><th class="w-40 py-2 pr-3">{{ $mode === 'caregivers' ? 'Caregiver' : 'Client' }}</th>@foreach($days as $day)<th class="py-2 pr-3">{{ $day->format('D j M') }}</th>@endforeach</tr></thead>
                <tbody>
                @forelse($rows as $row)
                    <tr class="align-top">
                        <td class="py-2 pr-3 font-medium">{{ $row['label'] }}</td>
                        @foreach($days as $day)
                            <td class="py-2 pr-3">
                                @foreach($row['cells'][$day->toDateString()] ?? [] as $visit)
                                    <a href="{{ route('home-care.schedule.visit', $visit->uuid) }}" class="mb-1 block rounded-lg bg-muted/30 p-2 text-xs hover:bg-muted/50">
                                        <strong>{{ $local($visit->starts_at)->format('H:i') }}–{{ $local($visit->ends_at)->format('H:i') }}</strong>
                                        {{ $mode === 'caregivers' ? $visit->client->beneficiary->full_name : ($visit->employee ? trim($visit->employee->first_name.' '.$visit->employee->last_name) : 'Open') }}
                                        <span class="text-muted-foreground">{{ $visit->type->name }}</span>
                                        @if($visit->differs_from_template)<span class="text-amber-700"> · differs from template</span>@endif
                                        @if($visit->outcome)<span class="{{ $visit->review_status === 'needs_review' ? 'text-amber-700' : 'text-green-700' }}"> · {{ ['in_progress' => 'in progress', 'completed' => 'done', 'not_delivered' => 'not delivered', 'missed' => 'missed'][$visit->outcome] ?? $visit->outcome }}@if($visit->review_status === 'needs_review') (review)@endif</span>@endif
                                        @if($visit->needs_attention)<span class="text-red-700"> · needs attention</span>@endif
                                    </a>
                                @endforeach
                            </td>
                        @endforeach
                    </tr>
                @empty
                    <tr><td colspan="8" class="py-6 text-center text-muted-foreground">{{ $mode === 'caregivers' ? 'No caregivers yet. Add some in Schedule setup.' : 'No active clients.' }}</td></tr>
                @endforelse
                </tbody>
            </table>
        </div></div>
    @endif
</div>
@endsection
