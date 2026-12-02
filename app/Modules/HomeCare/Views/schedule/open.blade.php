@extends('layouts.metronic.app')

@section('title', 'Open visits')

@section('content')
<div class="flex flex-col gap-6">
    <div>
        <h1 class="text-xl font-bold text-foreground">Open visits</h1>
        <p class="text-xs text-muted-foreground">Visits in the next 14 days with nobody assigned. {{ $count }} open.</p>
    </div>

    @include('home-care::partials-alerts')

    @if($timezone === null)
        <div class="rounded-lg bg-muted/30 p-4 text-sm">Choose your timezone in <a class="underline" href="{{ route('home-care.schedule.setup') }}">Schedule setup</a> first.</div>
    @else
        @forelse($visits as $date => $day)
            <div class="kt-card"><div class="kt-card-content flex flex-col gap-2">
                <h2 class="font-semibold">{{ \Carbon\CarbonImmutable::parse($date)->format('l j F') }}</h2>
                @foreach($day as $visit)
                    <a class="flex items-center justify-between rounded-lg bg-muted/30 p-3 text-sm hover:bg-muted/50" href="{{ route('home-care.schedule.visit', $visit->uuid) }}">
                        <span>{{ $visit->starts_at->copy()->timezone($timezone)->format('H:i') }}–{{ $visit->ends_at->copy()->timezone($timezone)->format('H:i') }} · {{ $visit->client->beneficiary->full_name }} · {{ $visit->type->name }}</span>
                        <span class="text-muted-foreground">Assign</span>
                    </a>
                @endforeach
            </div></div>
        @empty
            <div class="rounded-lg bg-muted/30 p-4 text-sm text-muted-foreground">Every visit in the next 14 days has a caregiver.</div>
        @endforelse
    @endif
</div>
@endsection
