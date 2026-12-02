@extends('layouts.metronic.app')

@section('title', $person->full_name)

@php
    use App\Modules\HomeCare\Models\HcAssessment;
    use App\Modules\HomeCare\Models\HcCarePlan;
    use App\Modules\HomeCare\Models\HcCarePlanTask;
    use App\Modules\HomeCare\Models\HcClient;
    $openAssessment = $assessments->first(fn ($a) => ! $a->isFinal());
    $activePlan = $plans->firstWhere('status', 'active');
    $draftPlan = $plans->firstWhere('status', 'draft');
@endphp

@section('content')
<div class="flex flex-col gap-6">
    <div class="flex flex-col sm:flex-row items-start sm:items-center justify-between gap-4">
        <div>
            <a href="{{ route('home-care.index') }}" class="text-xs text-muted-foreground">← Clients</a>
            <h1 class="text-xl font-bold text-foreground">{{ $person->full_name }}</h1>
            <p class="text-xs text-muted-foreground">{{ $person->reference }} · {{ HcClient::STATUSES[$client->status] }}@if($person->date_of_birth) · born {{ $person->date_of_birth->format('d M Y') }}@endif · {{ $person->hasValidConsent() ? 'consent on file' : 'no consent recorded' }}</p>
        </div>
        @if($can['manage'])
            <form method="POST" action="{{ route('home-care.clients.status', $client->uuid) }}" class="flex items-center gap-2 text-sm">
                @csrf
                <select name="status" class="kt-input">@foreach(HcClient::STATUSES as $key => $label)<option value="{{ $key }}" @selected($client->status === $key)>{{ $label }}</option>@endforeach</select>
                <button class="kt-btn kt-btn-outline kt-btn-sm" type="submit">Set status</button>
            </form>
        @endif
    </div>

    @include('home-care::partials-alerts')

    @unless($person->hasValidConsent())
        <div class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">No consent is recorded for this client. Record it on their Beneficiaries record before sharing their details with anyone.</div>
    @endunless

    <div class="kt-card"><div class="kt-card-content">
        <h2 class="mb-3 text-sm font-semibold">Profile</h2>
        @if($can['manage'])
            <form method="POST" action="{{ route('home-care.clients.update', $client->uuid) }}" class="grid gap-3 text-sm sm:grid-cols-3">
                @csrf @method('PUT')
                <input name="address_line1" value="{{ $client->address_line1 }}" class="kt-input sm:col-span-2" placeholder="Address line 1"><input name="address_line2" value="{{ $client->address_line2 }}" class="kt-input" placeholder="Address line 2">
                <input name="area" value="{{ $client->area }}" class="kt-input" placeholder="Area"><input name="city" value="{{ $client->city }}" class="kt-input" placeholder="Town or city"><input name="language" value="{{ $client->language }}" class="kt-input" placeholder="Preferred language">
                <textarea name="directions" rows="2" class="kt-input sm:col-span-3" placeholder="Directions to the home">{{ $client->directions }}</textarea>
                @if($can['sensitive'])<textarea name="access_instructions" rows="2" class="kt-input sm:col-span-3" placeholder="Door, gate or key safe details (kept encrypted)">{{ $client->access_instructions }}</textarea>@endif
                <textarea name="care_needs" rows="3" class="kt-input sm:col-span-3" placeholder="Care needs">{{ $client->care_needs }}</textarea>
                <div class="sm:col-span-3 flex flex-wrap gap-3 text-xs">@foreach(HcClient::HAZARDS as $key => $label)<label><input type="checkbox" name="hazards[]" value="{{ $key }}" @checked(in_array($key, $client->hazards ?? [], true))> {{ $label }}</label>@endforeach</div>
                <button class="kt-btn kt-btn-primary sm:col-span-3" type="submit">Save profile</button>
            </form>
        @else
            <dl class="grid gap-2 text-sm"><div><dt class="text-xs text-muted-foreground">Address</dt><dd>{{ $client->fullAddress() ?: '—' }}</dd></div><div><dt class="text-xs text-muted-foreground">Care needs</dt><dd>{{ $client->care_needs ?: '—' }}</dd></div></dl>
        @endif
        @if($can['sensitive'] && ! $can['manage'] && $client->access_instructions)<p class="mt-3 text-sm"><span class="text-xs text-muted-foreground">Access:</span> {{ $client->access_instructions }}</p>@endif
    </div></div>

    <div class="kt-card"><div class="kt-card-content">
        <h2 class="mb-3 text-sm font-semibold">Contacts</h2>
        <ul class="mb-4 grid gap-2 text-sm">
            @forelse($contacts as $contact)
                <li class="flex items-center justify-between gap-3 rounded-lg bg-muted/30 p-2">
                    <span>{{ $contact->name }}@if($contact->relationship) ({{ $contact->relationship }})@endif · {{ $contact->phone ?: $contact->email }}@if($contact->is_emergency) <span class="ml-1 rounded bg-red-50 px-1.5 text-xs text-red-700">Emergency</span>@endif @if($contact->may_receive_updates)<span class="ml-1 rounded bg-green-50 px-1.5 text-xs text-green-700">Receives updates</span>@if($portal['problems'][$contact->id] ?? null)<span class="ml-1 rounded bg-amber-50 px-1.5 text-xs text-amber-700">Family portal off: {{ $portal['problems'][$contact->id] }}</span>@else<span class="ml-1 rounded bg-green-50 px-1.5 text-xs text-green-700">Family portal on</span>@endif @endif</span>
                    @if($can['manage'])<form method="POST" action="{{ route('home-care.clients.contacts.destroy', [$client->uuid, $contact->uuid]) }}">@csrf @method('DELETE')<button class="kt-btn kt-btn-xs kt-btn-outline" type="submit">Remove</button></form>@endif
                </li>
            @empty
                <li class="text-muted-foreground">No contacts yet. Add at least one emergency contact.</li>
            @endforelse
        </ul>
        <p class="mb-3 text-xs text-muted-foreground">Family members marked "may receive updates" with an email address can see visit times and outcomes once the client's consent is recorded. They sign in with an emailed link at <span class="font-mono">{{ $portal['url'] }}</span>. Removing a contact or withdrawing consent stops their access at once.</p>
        @if($can['manage'])
            <form method="POST" action="{{ route('home-care.clients.contacts.store', $client->uuid) }}" class="grid gap-3 text-sm sm:grid-cols-4">
                @csrf
                <input name="name" required class="kt-input" placeholder="Name"><input name="relationship" class="kt-input" placeholder="Relationship"><input name="phone" class="kt-input" placeholder="Phone"><input name="email" type="email" class="kt-input" placeholder="Email">
                <div class="flex flex-wrap items-center gap-4 text-xs sm:col-span-4"><label><input type="checkbox" name="is_emergency" value="1"> Emergency contact</label><label><input type="checkbox" name="may_receive_updates" value="1"> May receive updates about the client</label><button class="kt-btn kt-btn-outline kt-btn-sm ml-auto" type="submit">Add contact</button></div>
            </form>
        @endif
    </div></div>

    @if($can['clinical'])
        <div class="kt-card"><div class="kt-card-content">
            <h2 class="mb-3 text-sm font-semibold">Assessments</h2>
            @if($openAssessment)
                <form method="POST" action="{{ route('home-care.assessments.save', $openAssessment->uuid) }}" class="grid gap-3 text-sm">
                    @csrf @method('PUT')
                    <div class="text-xs text-muted-foreground">Version {{ $openAssessment->version }} · {{ HcAssessment::TYPES[$openAssessment->type] }} · {{ $openAssessment->assessed_on->format('d M Y') }} · open</div>
                    @foreach(HcAssessment::AREAS as $area => $label)
                        <div class="grid gap-2 sm:grid-cols-3"><span class="text-xs">{{ $label }}</span>
                            <select name="answers[{{ $area }}][level]" class="kt-input"><option value="">—</option>@foreach(HcAssessment::LEVELS as $key => $text)<option value="{{ $key }}" @selected(($openAssessment->answers[$area]['level'] ?? '') === $key)>{{ $text }}</option>@endforeach</select>
                            <input name="answers[{{ $area }}][notes]" value="{{ $openAssessment->answers[$area]['notes'] ?? '' }}" class="kt-input" placeholder="Notes"></div>
                    @endforeach
                    <textarea name="summary" rows="3" class="kt-input" placeholder="Summary of needs and recommendations">{{ $openAssessment->summary }}</textarea>
                    <label class="grid gap-1 text-xs">Next review<input type="date" name="next_review_on" value="{{ $openAssessment->next_review_on?->toDateString() }}" class="kt-input"></label>
                    <button class="kt-btn kt-btn-outline" type="submit">Save draft</button>
                </form>
                <form method="POST" action="{{ route('home-care.assessments.finalise', $openAssessment->uuid) }}" class="mt-2" onsubmit="return confirm('A finalised assessment cannot be edited. Continue?')">@csrf<button class="kt-btn kt-btn-primary" type="submit">Finalise assessment</button></form>
            @else
                <form method="POST" action="{{ route('home-care.assessments.start', $client->uuid) }}" class="mb-4 grid gap-3 text-sm sm:grid-cols-4 sm:items-end">
                    @csrf
                    <label class="grid gap-1 text-xs">Type<select name="type" class="kt-input">@foreach(HcAssessment::TYPES as $key => $label)<option value="{{ $key }}" @selected($assessments->isNotEmpty() ? $key === 'review' : $key === 'initial')>{{ $label }}</option>@endforeach</select></label>
                    <label class="grid gap-1 text-xs">Date<input type="date" name="assessed_on" required value="{{ now()->toDateString() }}" class="kt-input"></label>
                    <label class="grid gap-1 text-xs">Assessor<select name="assessor_id" class="kt-input"><option value="">—</option>@foreach($employees as $employee)<option value="{{ $employee->id }}">{{ $employee->first_name }} {{ $employee->last_name }}</option>@endforeach</select></label>
                    <button class="kt-btn kt-btn-primary" type="submit">Start assessment</button>
                </form>
            @endif
            <ul class="mt-4 grid gap-1 text-sm text-muted-foreground">
                @foreach($assessments->filter(fn ($a) => $a->isFinal()) as $assessment)
                    <li>Version {{ $assessment->version }} · {{ HcAssessment::TYPES[$assessment->type] }} · {{ $assessment->assessed_on->format('d M Y') }}@if($assessment->assessor) · by {{ $assessment->assessor->first_name }} {{ $assessment->assessor->last_name }}@endif · review {{ $assessment->next_review_on?->format('d M Y') }}<div class="text-foreground">{{ $assessment->summary }}</div></li>
                @endforeach
            </ul>
        </div></div>

        <div class="kt-card"><div class="kt-card-content">
            <h2 class="mb-3 text-sm font-semibold">Care plan</h2>
            @if($activePlan)
                <div class="mb-4 rounded-lg bg-muted/30 p-3 text-sm">
                    <div class="text-xs text-muted-foreground">Active · version {{ $activePlan->version }} · from {{ $activePlan->start_on?->format('d M Y') }} · review {{ $activePlan->review_on?->format('d M Y') }}</div>
                    @if($activePlan->goals)<p class="mt-1">{{ $activePlan->goals }}</p>@endif
                    <ul class="mt-2 grid gap-1">@foreach($activePlan->tasks as $task)<li>{{ HcCarePlanTask::CATEGORIES[$task->category] }}: <strong>{{ $task->title }}</strong> <span class="text-xs text-muted-foreground">({{ $task->frequency }})</span>@if($task->instructions)<div class="text-xs text-muted-foreground">{{ $task->instructions }}</div>@endif</li>@endforeach</ul>
                </div>
            @endif
            @if($draftPlan)
                <form method="POST" action="{{ route('home-care.plans.update', $draftPlan->uuid) }}" class="mb-3 grid gap-3 text-sm sm:grid-cols-2">
                    @csrf @method('PUT')
                    <div class="text-xs text-muted-foreground sm:col-span-2">Draft · version {{ $draftPlan->version }}</div>
                    <textarea name="goals" rows="2" class="kt-input sm:col-span-2" placeholder="Goals of care">{{ $draftPlan->goals }}</textarea>
                    <label class="grid gap-1 text-xs">Starts<input type="date" name="start_on" value="{{ $draftPlan->start_on?->toDateString() }}" class="kt-input"></label>
                    <label class="grid gap-1 text-xs">Next review<input type="date" name="review_on" value="{{ $draftPlan->review_on?->toDateString() }}" class="kt-input"></label>
                    <button class="kt-btn kt-btn-outline sm:col-span-2" type="submit">Save draft</button>
                </form>
                <ul class="mb-3 grid gap-2 text-sm">
                    @foreach($draftPlan->tasks as $task)
                        <li class="flex items-center justify-between gap-3 rounded-lg bg-muted/30 p-2"><span>{{ HcCarePlanTask::CATEGORIES[$task->category] }}: {{ $task->title }} ({{ $task->frequency }})</span>
                            <form method="POST" action="{{ route('home-care.plans.tasks.destroy', [$draftPlan->uuid, $task->uuid]) }}">@csrf @method('DELETE')<button class="kt-btn kt-btn-xs kt-btn-outline" type="submit">Remove</button></form></li>
                    @endforeach
                </ul>
                <form method="POST" action="{{ route('home-care.plans.tasks.store', $draftPlan->uuid) }}" class="mb-3 grid gap-3 text-sm sm:grid-cols-4">
                    @csrf
                    <select name="category" class="kt-input">@foreach(HcCarePlanTask::CATEGORIES as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
                    <input name="title" required class="kt-input sm:col-span-2" placeholder="Task, e.g. Help with washing and dressing"><input name="frequency" class="kt-input" placeholder="Every visit">
                    <textarea name="instructions" rows="2" class="kt-input sm:col-span-4" placeholder="Instructions for staff"></textarea>
                    <button class="kt-btn kt-btn-outline sm:col-span-4" type="submit">Add task</button>
                </form>
                <form method="POST" action="{{ route('home-care.plans.approve', $draftPlan->uuid) }}" onsubmit="return confirm('Approving makes this the active plan.')">@csrf<button class="kt-btn kt-btn-primary" type="submit">Approve care plan</button></form>
            @else
                <form method="POST" action="{{ route('home-care.plans.draft', $client->uuid) }}">@csrf<button class="kt-btn kt-btn-outline" type="submit">{{ $activePlan ? 'Start a new version' : 'Start a care plan' }}</button></form>
            @endif
        </div></div>
    @endif
    @if($schedule)
        @include('home-care::schedule.client-section')
    @endif
    @if($billing)
        @include('home-care::billing.client-section')
    @endif
</div>
@endsection
