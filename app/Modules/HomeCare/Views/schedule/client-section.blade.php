@php
    $days = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 0 => 'Sun'];
    $personName = fn ($employee) => trim($employee->first_name.' '.$employee->last_name);
@endphp
<div class="kt-card"><div class="kt-card-content flex flex-col gap-4">
    <h2 class="font-semibold">Schedule</h2>
    @if(! $schedule['timezone'])<p class="rounded-lg bg-muted/30 p-3 text-sm text-red-700">Choose your timezone in <a class="underline" href="{{ route('home-care.schedule.setup') }}">Schedule setup</a> before scheduling visits.</p>@endif

    <div class="flex flex-col gap-2 text-sm">
        <h3 class="text-xs font-semibold uppercase text-muted-foreground">Recurring visits</h3>
        @forelse($schedule['templates'] as $template)
            <div class="rounded-lg bg-muted/30 p-3">
                <div class="flex items-center justify-between gap-3">
                    <span>{{ $template->type->name }} · {{ collect($template->weekdays)->sort()->map(fn ($d) => $days[$d])->implode(', ') }} at {{ substr($template->starts_at, 0, 5) }} for {{ $template->duration_minutes }} min{{ $template->interval_weeks > 1 ? ', every '.$template->interval_weeks.' weeks' : '' }}{{ $template->defaultEmployee ? ' · usually '.$personName($template->defaultEmployee) : '' }}</span>
                    @if($schedule['canManage'])<form method="POST" action="{{ route('home-care.templates.destroy', $template->uuid) }}">@csrf @method('DELETE')<button class="kt-btn kt-btn-xs kt-btn-outline" type="submit">End</button></form>@endif
                </div>
                @if($schedule['canManage'])
                <details class="mt-2">
                    <summary class="cursor-pointer text-xs text-muted-foreground">Edit</summary>
                    <form method="POST" action="{{ route('home-care.templates.update', $template->uuid) }}" class="mt-2 grid gap-2 md:grid-cols-4">
                        @csrf @method('PUT')
                        <select name="visit_type_uuid" class="kt-input" required>@foreach($schedule['types'] as $type)<option value="{{ $type->uuid }}" @selected($type->id === $template->visit_type_id)>{{ $type->name }}</option>@endforeach</select>
                        <input type="time" name="starts_at" value="{{ substr($template->starts_at, 0, 5) }}" class="kt-input" required><input type="number" name="duration_minutes" value="{{ $template->duration_minutes }}" class="kt-input" required>
                        <input type="number" name="interval_weeks" value="{{ $template->interval_weeks }}" min="1" max="8" class="kt-input" title="Every N weeks">
                        <div class="flex flex-wrap gap-2 md:col-span-4">@foreach($days as $number => $label)<label class="flex items-center gap-1"><input type="checkbox" name="weekdays[]" value="{{ $number }}" @checked(in_array($number, $template->weekdays, true))> {{ $label }}</label>@endforeach</div>
                        <input type="date" name="starts_on" value="{{ $template->starts_on->toDateString() }}" class="kt-input" required><input type="date" name="ends_on" value="{{ $template->ends_on?->toDateString() }}" class="kt-input">
                        <select name="default_employee_id" class="kt-input"><option value="">No usual caregiver</option>@foreach($schedule['caregivers'] as $caregiver)<option value="{{ $caregiver->id }}" @selected($caregiver->id === $template->default_employee_id)>{{ $personName($caregiver) }}</option>@endforeach</select>
                        <button class="kt-btn kt-btn-primary" type="submit">Save changes</button>
                        <p class="text-xs text-muted-foreground md:col-span-4">Open visits are rebuilt from today. Visits that are assigned or were changed by hand are kept and flagged if they no longer match.</p>
                    </form>
                </details>
                @endif
            </div>
        @empty
            <p class="text-muted-foreground">No recurring visits.</p>
        @endforelse
        @if($schedule['canManage'] && $schedule['types']->isNotEmpty())
            <form method="POST" action="{{ route('home-care.clients.templates.store', $client->uuid) }}" class="grid gap-2 md:grid-cols-4">
                @csrf
                <select name="visit_type_uuid" class="kt-input" required>@foreach($schedule['types'] as $type)<option value="{{ $type->uuid }}">{{ $type->name }}</option>@endforeach</select>
                <input type="time" name="starts_at" class="kt-input" required><input type="number" name="duration_minutes" value="60" class="kt-input" required>
                <input type="number" name="interval_weeks" value="1" min="1" max="8" class="kt-input" title="Every N weeks">
                <div class="flex flex-wrap gap-2 md:col-span-4">@foreach($days as $number => $label)<label class="flex items-center gap-1"><input type="checkbox" name="weekdays[]" value="{{ $number }}"> {{ $label }}</label>@endforeach</div>
                <input type="date" name="starts_on" value="{{ today()->toDateString() }}" class="kt-input" required><input type="date" name="ends_on" class="kt-input">
                <select name="default_employee_id" class="kt-input"><option value="">No usual caregiver</option>@foreach($schedule['caregivers'] as $caregiver)<option value="{{ $caregiver->id }}">{{ $personName($caregiver) }}</option>@endforeach</select>
                <button class="kt-btn kt-btn-primary" type="submit">Add recurring visit</button>
            </form>
        @elseif($schedule['canManage'])
            <p class="text-muted-foreground">Add visit types in <a class="underline" href="{{ route('home-care.schedule.setup') }}">Schedule setup</a> to schedule visits.</p>
        @endif
    </div>

    <div class="flex flex-col gap-2 text-sm">
        <h3 class="text-xs font-semibold uppercase text-muted-foreground">Upcoming visits</h3>
        @forelse($schedule['visits'] as $visit)
            <a class="rounded-lg bg-muted/30 p-3 hover:bg-muted/50" href="{{ route('home-care.schedule.visit', $visit->uuid) }}">{{ $visit->starts_at->copy()->timezone($schedule['timezone'] ?: 'UTC')->format('D j M H:i') }} · {{ $visit->type->name }} · {{ $visit->employee ? $personName($visit->employee) : 'Open' }}</a>
        @empty
            <p class="text-muted-foreground">No upcoming visits.</p>
        @endforelse
        @if($schedule['canManage'] && $schedule['types']->isNotEmpty() && $schedule['timezone'])
            <form method="POST" action="{{ route('home-care.visits.store', $client->uuid) }}" class="grid gap-2 md:grid-cols-5">
                @csrf
                <select name="visit_type_uuid" class="kt-input" required>@foreach($schedule['types'] as $type)<option value="{{ $type->uuid }}">{{ $type->name }}</option>@endforeach</select>
                <input type="date" name="date" class="kt-input" required><input type="time" name="time" class="kt-input" required><input type="number" name="minutes" value="60" class="kt-input" required>
                <button class="kt-btn kt-btn-outline" type="submit">Add one-off visit</button>
            </form>
        @endif
    </div>

    @if($schedule['canManage'])
    <form method="POST" action="{{ route('home-care.clients.scheduling', $client->uuid) }}" class="flex flex-col gap-2 text-sm">
        @csrf
        <h3 class="text-xs font-semibold uppercase text-muted-foreground">Caregiver preferences</h3>
        <div class="flex flex-col gap-1">
            @forelse($schedule['caregivers'] as $caregiver)
                @php($current = in_array($caregiver->id, $schedule['preferred'], true) ? 'preferred' : (in_array($caregiver->id, $schedule['avoid'], true) ? 'avoid' : ''))
                <div class="flex flex-wrap items-center justify-between gap-3 rounded-lg bg-muted/30 p-2">
                    <span>{{ $personName($caregiver) }}</span>
                    <span class="flex gap-4 text-xs">
                        <label class="flex items-center gap-1"><input type="radio" name="pref[{{ $caregiver->id }}]" value="" @checked($current === '')> No preference</label>
                        <label class="flex items-center gap-1"><input type="radio" name="pref[{{ $caregiver->id }}]" value="preferred" @checked($current === 'preferred')> Preferred</label>
                        <label class="flex items-center gap-1"><input type="radio" name="pref[{{ $caregiver->id }}]" value="avoid" @checked($current === 'avoid')> Do not send</label>
                    </span>
                </div>
            @empty
                <p class="text-muted-foreground">Add caregivers in Schedule setup first.</p>
            @endforelse
        </div>
        <label class="grid gap-1 text-xs md:max-w-xs">Preferred caregiver gender<select name="preferred_caregiver_gender" class="kt-input"><option value="">No preference</option><option value="female" @selected($schedule['gender'] === 'female')>Female</option><option value="male" @selected($schedule['gender'] === 'male')>Male</option></select></label>
        <button class="kt-btn kt-btn-outline" type="submit">Save preferences</button>
    </form>
    @endif
</div></div>
