@extends('layouts.metronic.app')

@section('title', 'Schedule setup')

@php
    $days = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 0 => 'Sun'];
    $name = fn ($employee) => trim($employee->first_name.' '.$employee->last_name);
@endphp

@section('content')
<div class="flex flex-col gap-6">
    <div>
        <h1 class="text-xl font-bold text-foreground">Schedule setup</h1>
        <p class="text-xs text-muted-foreground">The lists the schedule uses: your timezone, visit types, skills, who can be scheduled and when they are free.</p>
    </div>

    @include('home-care::partials-alerts')

    <div class="kt-card"><div class="kt-card-content flex flex-col gap-3">
        <h2 class="font-semibold">Organisation settings</h2>
        @unless($settings->timezone)<p class="rounded-lg bg-muted/30 p-3 text-sm text-red-700">Choose your timezone before scheduling. Visit times are read in it.</p>@endunless
        <form method="POST" action="{{ route('home-care.schedule.setup.save') }}" class="grid gap-2 text-sm md:grid-cols-4">
            @csrf <input type="hidden" name="form" value="settings">
            <select name="timezone" class="kt-input" required @disabled(! $canManage)><option value="">Timezone</option>@foreach($timezones as $zone)<option value="{{ $zone }}" @selected($settings->timezone === $zone)>{{ $zone }}</option>@endforeach</select>
            <input name="weekly_overtime_minutes" type="number" class="kt-input" value="{{ $settings->weekly_overtime_minutes }}" placeholder="Weekly overtime warning (minutes)" @disabled(! $canManage)>
            <input name="window_weeks" type="number" class="kt-input" value="{{ $settings->window_weeks }}" placeholder="Weeks of visits to generate" required @disabled(! $canManage)>
            @if($canManage)<button class="kt-btn kt-btn-primary" type="submit">Save settings</button>@endif
        </form>
    </div></div>

    <div class="kt-card"><div class="kt-card-content flex flex-col gap-3">
        <h2 class="font-semibold">Visit types</h2>
        <ul class="flex flex-col gap-2 text-sm">
            @forelse($types as $type)
                <li class="rounded-lg bg-muted/30 p-3">
                    {{ $type->name }} · {{ $type->default_minutes }} min @unless($type->is_active)<span class="text-muted-foreground">(inactive)</span>@endunless
                    @if($canManage)
                    <details class="mt-2">
                        <summary class="cursor-pointer text-xs text-muted-foreground">Edit</summary>
                        <form method="POST" action="{{ route('home-care.schedule.setup.save') }}" class="mt-2 grid gap-2 md:grid-cols-6">
                            @csrf <input type="hidden" name="form" value="type"><input type="hidden" name="type_uuid" value="{{ $type->uuid }}">
                            <input name="name" class="kt-input" value="{{ $type->name }}" required><input name="default_minutes" type="number" class="kt-input" value="{{ $type->default_minutes }}" required>
                            <select name="required_skill_id" class="kt-input"><option value="">No skill required</option>@foreach($skills as $skill)<option value="{{ $skill->id }}" @selected($type->required_skill_id === $skill->id)>{{ $skill->name }}</option>@endforeach</select>
                            <select name="required_credential_type_id" class="kt-input"><option value="">No credential required</option>@foreach($credentialTypes as $credential)<option value="{{ $credential->id }}" @selected($type->required_credential_type_id === $credential->id)>{{ $credential->name }}</option>@endforeach</select>
                            <label class="flex items-center gap-1 text-xs"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" @checked($type->is_active)> Active</label>
                            <button class="kt-btn kt-btn-primary" type="submit">Save</button>
                        </form>
                    </details>
                    @endif
                </li>
            @empty
                <li class="text-muted-foreground">No visit types yet.</li>
            @endforelse
        </ul>
        @if($canManage)
        <form method="POST" action="{{ route('home-care.schedule.setup.save') }}" class="grid gap-2 text-sm md:grid-cols-5">
            @csrf <input type="hidden" name="form" value="type">
            <input name="name" class="kt-input" placeholder="Name, for example Personal care" required>
            <input name="default_minutes" type="number" class="kt-input" placeholder="Minutes" value="60" required>
            <select name="required_skill_id" class="kt-input"><option value="">No skill required</option>@foreach($skills as $skill)<option value="{{ $skill->id }}">{{ $skill->name }}</option>@endforeach</select>
            <select name="required_credential_type_id" class="kt-input"><option value="">No credential required</option>@foreach($credentialTypes as $credential)<option value="{{ $credential->id }}">{{ $credential->name }}</option>@endforeach</select>
            <button class="kt-btn kt-btn-primary" type="submit">Add visit type</button>
        </form>
        @endif
    </div></div>

    <div class="kt-card"><div class="kt-card-content flex flex-col gap-3">
        <h2 class="font-semibold">Skills</h2>
        <div class="flex flex-wrap gap-2 text-sm">
            @forelse($skills as $skill)
                <form method="POST" action="{{ route('home-care.schedule.setup.destroy', ['skill', $skill->uuid]) }}" class="rounded-lg bg-muted/30 px-3 py-1">@csrf @method('DELETE') {{ $skill->name }} @if($canManage)<button class="text-red-700" type="submit">remove</button>@endif</form>
            @empty
                <span class="text-muted-foreground">No skills yet.</span>
            @endforelse
        </div>
        @if($canManage)
        <form method="POST" action="{{ route('home-care.schedule.setup.save') }}" class="flex gap-2 text-sm">@csrf <input type="hidden" name="form" value="skill"><input name="name" class="kt-input" placeholder="Skill, for example Dementia care" required><button class="kt-btn kt-btn-primary" type="submit">Add skill</button></form>
        @endif
    </div></div>

    <div class="kt-card"><div class="kt-card-content flex flex-col gap-4">
        <h2 class="font-semibold">Caregivers</h2>
        @if($canManage)
        <form method="POST" action="{{ route('home-care.schedule.setup.save') }}" class="flex gap-2 text-sm">@csrf <input type="hidden" name="form" value="caregiver"><input type="hidden" name="is_active" value="1">
            <select name="employee_id" class="kt-input" required><option value="">Add an employee as a caregiver</option>@foreach($employees as $employee)<option value="{{ $employee->id }}">{{ $name($employee) }}</option>@endforeach</select>
            <button class="kt-btn kt-btn-primary" type="submit">Add caregiver</button>
        </form>
        @endif
        @forelse($caregivers as $caregiver)
            @php($id = $caregiver->employee_id)
            <div class="flex flex-col gap-2 rounded-lg bg-muted/30 p-3 text-sm">
                <div class="flex items-center justify-between"><strong>{{ $caregiver->employee ? $name($caregiver->employee) : 'Employee #'.$id }}</strong>
                    @if($canManage)<form method="POST" action="{{ route('home-care.schedule.setup.save') }}">@csrf <input type="hidden" name="form" value="caregiver"><input type="hidden" name="employee_id" value="{{ $id }}"><input type="hidden" name="is_active" value="{{ $caregiver->is_active ? 0 : 1 }}"><button class="kt-btn kt-btn-xs kt-btn-outline" type="submit">{{ $caregiver->is_active ? 'Stop scheduling' : 'Schedule again' }}</button></form>@endif</div>
                @if($canManage)
                <form method="POST" action="{{ route('home-care.schedule.setup.save') }}" class="flex flex-wrap items-center gap-3">@csrf <input type="hidden" name="form" value="employee_skills"><input type="hidden" name="employee_id" value="{{ $id }}">
                    @foreach($skills as $skill)<label class="flex items-center gap-1"><input type="checkbox" name="skill_ids[]" value="{{ $skill->id }}" @checked(($employeeSkills[$id] ?? collect())->contains('skill_id', $skill->id))> {{ $skill->name }}</label>@endforeach
                    <button class="kt-btn kt-btn-xs kt-btn-outline" type="submit">Save skills</button>
                </form>
                @endif
                <div class="flex flex-wrap gap-2">
                    @forelse($availability[$id] ?? [] as $slot)<form method="POST" action="{{ route('home-care.schedule.setup.destroy', ['availability', $slot->uuid]) }}" class="rounded-lg bg-background px-2 py-1">@csrf @method('DELETE') {{ $days[$slot->weekday] }} {{ substr($slot->starts_at, 0, 5) }}–{{ substr($slot->ends_at, 0, 5) }} @if($canManage)<button class="text-red-700" type="submit">×</button>@endif</form>@empty<span class="text-muted-foreground">No weekly availability set. Every time is treated as outside availability.</span>@endforelse
                </div>
                @if($canManage)
                <form method="POST" action="{{ route('home-care.schedule.setup.save') }}" class="grid gap-2 md:grid-cols-4">@csrf <input type="hidden" name="form" value="availability"><input type="hidden" name="employee_id" value="{{ $id }}">
                    <select name="weekday" class="kt-input">@foreach($days as $number => $label)<option value="{{ $number }}">{{ $label }}</option>@endforeach</select>
                    <input name="starts_at" type="time" class="kt-input" required><input name="ends_at" type="time" class="kt-input" required>
                    <button class="kt-btn kt-btn-xs kt-btn-outline" type="submit">Add weekly window</button>
                </form>
                @endif
                <div class="flex flex-wrap gap-2">
                    @foreach($exceptions[$id] ?? [] as $exception)<form method="POST" action="{{ route('home-care.schedule.setup.destroy', ['exception', $exception->uuid]) }}" class="rounded-lg bg-background px-2 py-1">@csrf @method('DELETE') {{ $exception->on_date->format('d M') }} {{ $exception->is_available ? 'available '.substr((string) $exception->starts_at, 0, 5).'–'.substr((string) $exception->ends_at, 0, 5) : 'unavailable' }} @if($canManage)<button class="text-red-700" type="submit">×</button>@endif</form>@endforeach
                </div>
                @if($canManage)
                <form method="POST" action="{{ route('home-care.schedule.setup.save') }}" class="grid gap-2 md:grid-cols-6">@csrf <input type="hidden" name="form" value="exception"><input type="hidden" name="employee_id" value="{{ $id }}">
                    <input name="on_date" type="date" class="kt-input" required>
                    <select name="is_available" class="kt-input"><option value="0">Unavailable all day</option><option value="1">Available only between</option></select>
                    <input name="starts_at" type="time" class="kt-input"><input name="ends_at" type="time" class="kt-input"><input name="reason" class="kt-input" placeholder="Reason (optional)">
                    <button class="kt-btn kt-btn-xs kt-btn-outline" type="submit">Add date exception</button>
                </form>
                @endif
            </div>
        @empty
            <p class="text-sm text-muted-foreground">No caregivers yet. Add employees above so they can be scheduled.</p>
        @endforelse
    </div></div>
</div>
@endsection
