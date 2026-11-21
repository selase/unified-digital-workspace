@extends('layouts.metronic.app')

@section('title', 'Staff credentials')

@section('content')
<div class="flex flex-col gap-6">
    <div>
        <h1 class="text-xl font-bold text-foreground">Staff credentials</h1>
        <p class="text-xs text-muted-foreground">Licences, background checks, health screening and training, with expiry dates. Required credentials that lapse mean the person is not cleared to work.</p>
    </div>

    @if(session('success'))<div class="rounded-lg bg-green-50 p-3 text-sm text-green-700">{{ session('success') }}</div>@endif
    @if(session('error'))<div class="rounded-lg bg-red-50 p-3 text-sm text-red-700">{{ session('error') }}</div>@endif
    @if($errors->any())<div class="rounded-lg bg-red-50 p-3 text-sm text-red-700">@foreach($errors->all() as $message)<div>{{ $message }}</div>@endforeach</div>@endif

    @if($notCleared->isNotEmpty())
        <div class="rounded-lg bg-amber-50 p-4 text-sm text-amber-800">
            <div class="font-medium">Not cleared to work ({{ $notCleared->count() }})</div>
            <div class="mt-1">{{ $notCleared->map(fn ($e) => $e->first_name.' '.$e->last_name)->join(', ') }}: a required credential is missing or has expired.</div>
        </div>
    @endif

    <div class="flex flex-wrap gap-2 text-sm">
        @foreach(['all' => 'All', 'expiring' => 'Expiring soon', 'expired' => 'Expired', 'valid' => 'Valid'] as $key => $label)
            <a href="{{ route('hrms-core.credentials.index', array_filter(['status' => $key === 'all' ? null : $key, 'employee' => $employeeId])) }}" class="kt-btn kt-btn-sm {{ $status === $key ? 'kt-btn-primary' : 'kt-btn-outline' }}">{{ $label }}</a>
        @endforeach
    </div>

    <div class="kt-card">
        <div class="kt-card-content overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead><tr class="text-muted-foreground"><th class="py-2 pr-4">Employee</th><th class="py-2 pr-4">Credential</th><th class="py-2 pr-4">Reference</th><th class="py-2 pr-4">Expires</th><th class="py-2 pr-4">Status</th><th class="py-2 pr-4">Verified</th><th class="py-2"></th></tr></thead>
                <tbody>
                @forelse($records as $record)
                    @php($state = $record->statusOn())
                    <tr class="border-t border-border/40">
                        <td class="py-2 pr-4">{{ $record->employee->first_name }} {{ $record->employee->last_name }}</td>
                        <td class="py-2 pr-4">{{ $record->type->name }}@if($record->type->is_required) <span class="text-xs text-muted-foreground">(required)</span>@endif</td>
                        <td class="py-2 pr-4">{{ $record->reference_number ?? '—' }}</td>
                        <td class="py-2 pr-4">{{ $record->expires_on?->format('d M Y') ?? 'No expiry' }}</td>
                        <td class="py-2 pr-4">
                            <span class="rounded px-2 py-0.5 text-xs {{ $state === 'expired' ? 'bg-red-50 text-red-700' : ($state === 'expiring' ? 'bg-amber-50 text-amber-800' : 'bg-green-50 text-green-700') }}">{{ ucfirst($state) }}</span>
                        </td>
                        <td class="py-2 pr-4">{{ $record->verified_at?->format('d M Y') ?? 'Not verified' }}</td>
                        <td class="py-2 text-right whitespace-nowrap">
                            @if($record->document_path)<a class="kt-btn kt-btn-xs kt-btn-outline" href="{{ route('hrms-core.credentials.document', $record->uuid) }}">Document</a>@endif
                            @if($canManage)
                                @unless($record->verified_at)<form class="inline" method="POST" action="{{ route('hrms-core.credentials.verify', $record->uuid) }}">@csrf<button class="kt-btn kt-btn-xs kt-btn-outline" type="submit">Verify</button></form>@endunless
                                <form class="inline" method="POST" action="{{ route('hrms-core.credentials.destroy', $record->uuid) }}" onsubmit="return confirm('Remove this credential?')">@csrf @method('DELETE')<button class="kt-btn kt-btn-xs kt-btn-outline" type="submit">Remove</button></form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="7" class="py-6 text-center text-muted-foreground">No credentials recorded yet.</td></tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>

    @if($canManage)
        <div class="grid gap-6 lg:grid-cols-2">
            <div class="kt-card">
                <div class="kt-card-content">
                    <h2 class="mb-3 text-sm font-semibold">Record a credential</h2>
                    <form method="POST" action="{{ route('hrms-core.credentials.store') }}" enctype="multipart/form-data" class="grid gap-3 text-sm">
                        @csrf
                        <select name="employee_id" required class="kt-input"><option value="">Employee…</option>@foreach($employees as $employee)<option value="{{ $employee->id }}">{{ $employee->first_name }} {{ $employee->last_name }}</option>@endforeach</select>
                        <select name="credential_type_id" required class="kt-input"><option value="">Credential type…</option>@foreach($types->where('is_active', true) as $type)<option value="{{ $type->id }}">{{ $type->name }}</option>@endforeach</select>
                        <input name="reference_number" class="kt-input" placeholder="Licence or reference number">
                        <div class="grid grid-cols-2 gap-3"><label class="grid gap-1 text-xs">Issued<input type="date" name="issued_on" class="kt-input"></label><label class="grid gap-1 text-xs">Expires<input type="date" name="expires_on" class="kt-input"></label></div>
                        <label class="grid gap-1 text-xs">Scanned document (PDF, JPG or PNG, up to 5 MB)<input type="file" name="document" class="kt-input"></label>
                        <textarea name="notes" rows="2" class="kt-input" placeholder="Notes"></textarea>
                        <button class="kt-btn kt-btn-primary" type="submit">Save credential</button>
                    </form>
                </div>
            </div>
            <div class="kt-card">
                <div class="kt-card-content">
                    <div class="mb-3 flex items-center justify-between gap-3">
                        <h2 class="text-sm font-semibold">Credential types</h2>
                        <form method="POST" action="{{ route('hrms-core.credentials.types.starter') }}">@csrf<button class="kt-btn kt-btn-xs kt-btn-outline" type="submit">Add common types</button></form>
                    </div>
                    <ul class="mb-4 grid gap-2 text-sm">
                        @foreach($types as $type)
                            <li class="flex items-center justify-between gap-3 rounded-lg bg-muted/30 p-2">
                                <span>{{ $type->name }} <span class="text-xs text-muted-foreground">{{ \App\Modules\HrmsCore\Models\Credentials\CredentialType::CATEGORIES[$type->category] }}@if($type->is_required), required @endif @unless($type->is_active), inactive @endunless</span></span>
                                <form method="POST" action="{{ route('hrms-core.credentials.types.update', $type->uuid) }}" class="flex items-center gap-2">
                                    @csrf @method('PUT')
                                    <input type="hidden" name="name" value="{{ $type->name }}"><input type="hidden" name="category" value="{{ $type->category }}">
                                    <input type="hidden" name="requires_expiry" value="{{ $type->requires_expiry ? 1 : 0 }}">
                                    <label class="text-xs"><input type="checkbox" name="is_required" value="1" @checked($type->is_required)> Required</label>
                                    <label class="text-xs"><input type="checkbox" name="is_active" value="1" @checked($type->is_active)> Active</label>
                                    <button class="kt-btn kt-btn-xs kt-btn-outline" type="submit">Save</button>
                                </form>
                            </li>
                        @endforeach
                    </ul>
                    <form method="POST" action="{{ route('hrms-core.credentials.types.store') }}" class="grid gap-3 text-sm">
                        @csrf
                        <input name="name" required class="kt-input" placeholder="New credential type, e.g. TB screening">
                        <select name="category" class="kt-input">@foreach(\App\Modules\HrmsCore\Models\Credentials\CredentialType::CATEGORIES as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
                        <label class="text-xs"><input type="checkbox" name="requires_expiry" value="1" checked> Has an expiry date</label>
                        <label class="text-xs"><input type="checkbox" name="is_required" value="1"> Required: staff without a valid one are not cleared to work</label>
                        <button class="kt-btn kt-btn-outline" type="submit">Add type</button>
                    </form>
                </div>
            </div>
        </div>
    @endif
</div>
@endsection
