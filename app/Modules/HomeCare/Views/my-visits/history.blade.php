@extends('layouts.metronic.app')

@section('title', 'My visit history')

@section('content')
<div class="flex flex-col gap-4">
    <div class="flex items-end justify-between gap-2">
        <div><h1 class="text-xl font-bold text-foreground">My visit history</h1><p class="text-xs text-muted-foreground">Your visits over the last 30 days.</p></div>
        <a class="kt-btn kt-btn-outline kt-btn-sm" href="{{ route('home-care.my.today') }}">My visits</a>
    </div>
    @forelse($cards as $card)
        <div class="rounded-lg bg-muted/30 p-3 text-sm">
            <div class="flex items-center justify-between gap-2"><strong>{{ $card['date_label'] }} · {{ $card['time_label'] }}</strong>
                <span class="text-xs">{{ ['done' => 'Done', 'not_delivered' => 'Not delivered', 'in_progress' => 'Not checked out', 'due' => 'No check-in'][$card['state']] ?? $card['state'] }}</span></div>
            <div>{{ $card['client'] }} · <span class="text-muted-foreground">{{ $card['type'] }}</span></div>
            @if($card['checked_in_at'])<div class="text-xs text-muted-foreground">In {{ \Carbon\CarbonImmutable::parse($card['checked_in_at'])->timezone($timezone)->format('H:i') }}@if($card['checked_out_at']), out {{ \Carbon\CarbonImmutable::parse($card['checked_out_at'])->timezone($timezone)->format('H:i') }}@endif</div>@endif
        </div>
    @empty
        <p class="rounded-lg bg-muted/30 p-3 text-sm text-muted-foreground">No visits in the last 30 days.</p>
    @endforelse
</div>
@endsection
