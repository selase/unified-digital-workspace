@extends('layouts.metronic.app')

@section('title', 'Import clients')

@section('content')
<div class="flex flex-col gap-6">
    <div class="flex flex-wrap items-end justify-between gap-3">
        <div><h1 class="text-xl font-bold text-foreground">Import clients</h1><p class="text-xs text-muted-foreground">Bring existing clients in from a spreadsheet. Every row is checked first and nothing is created until you confirm.</p></div>
        <a class="kt-btn kt-btn-outline kt-btn-sm" href="{{ route('home-care.index') }}">Clients</a>
    </div>

    @include('home-care::partials-alerts')

    @if($result)
        <div class="rounded-lg bg-green-50 p-4 text-sm text-green-700">
            {{ $result['created'] }} client(s) added. {{ $result['skipped'] }} row(s) skipped (errors or duplicates).
            @foreach($result['failed'] as $message)<div class="text-red-700">{{ $message }}</div>@endforeach
            <div class="mt-1 text-xs text-muted-foreground">Consent is not set by an import. Record each client's consent on their Beneficiaries record before sharing their details.</div>
        </div>
    @endif

    @if($preview === null)
        <div class="kt-card"><div class="kt-card-content flex flex-col gap-3 text-sm">
            <p>Use a CSV file whose first row names the columns. Only <strong>full_name</strong> is required. Dates look like <span class="font-mono">1942-03-02</span>. Hazards are separated with semicolons, for example <span class="font-mono">pets;stairs</span>. Up to {{ \App\Modules\HomeCare\Services\ClientImport::MAX_ROWS }} clients at a time.</p>
            <p class="text-xs text-muted-foreground">Columns: {{ implode(', ', \App\Modules\HomeCare\Services\ClientImport::TEMPLATE_HEADER) }}. People who may see door codes can also include <span class="font-mono">access_instructions</span>.</p>
            <a class="underline" href="{{ route('home-care.clients.import.template') }}">Download an example file</a>
            <form method="POST" action="{{ route('home-care.clients.import.preview') }}" enctype="multipart/form-data" class="flex flex-wrap items-center gap-3">@csrf<input type="file" name="file" accept=".csv,text/csv,text/plain" required class="kt-input w-auto"><button class="kt-btn kt-btn-primary" type="submit">Check the file</button></form>
        </div></div>
    @else
        @php($ready = collect($preview)->filter(fn ($row) => $row['errors'] === [] && $row['duplicate'] === null)->count())
        <div class="kt-card"><div class="kt-card-content flex flex-col gap-3">
            <h2 class="font-semibold">{{ $ready }} of {{ count($preview) }} row(s) are ready to import</h2>
            <div class="flex flex-col gap-1 text-sm">
                @foreach($preview as $row)
                    <div class="rounded-lg p-2 {{ $row['errors'] === [] && $row['duplicate'] === null ? 'bg-muted/30' : 'bg-red-50' }}">
                        <strong>Line {{ $row['line'] }}: {{ $row['data']['full_name'] ?? '' }}</strong>
                        @if($row['errors'] === [] && $row['duplicate'] === null)<span class="text-green-700"> · ready</span>@endif
                        @foreach($row['errors'] as $message)<div class="text-xs text-red-700">{{ $message }}</div>@endforeach
                        @if($row['duplicate'])<div class="text-xs text-red-700">{{ $row['duplicate'] }} It will be skipped.</div>@endif
                    </div>
                @endforeach
            </div>
            <div class="flex flex-wrap gap-2">
                @if($ready > 0)<form method="POST" action="{{ route('home-care.clients.import.commit') }}">@csrf<input type="hidden" name="token" value="{{ $token }}"><button class="kt-btn kt-btn-primary" type="submit">Import {{ $ready }} client(s)</button></form>@endif
                <a class="kt-btn kt-btn-outline" href="{{ route('home-care.clients.import') }}">Start again</a>
            </div>
        </div></div>
    @endif
</div>
@endsection
