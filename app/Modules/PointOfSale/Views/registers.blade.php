@extends('layouts.metronic.app')

@section('title', 'Tills')

@section('content')
<div class="flex flex-col gap-6">
    <div>
        <a href="{{ route('point-of-sale.index') }}" class="text-xs text-muted-foreground">← Point of Sale</a>
        <h1 class="text-xl font-bold text-foreground">Tills</h1>
        <p class="text-xs text-muted-foreground">Each till numbers its own receipts with its prefix. Your plan includes {{ App\Modules\PointOfSale\Models\PosRegister::INCLUDED_ACTIVE }} active tills; switch one off to add another.</p>
    </div>

    @include('point-of-sale::partials-alerts')

    <div class="kt-card"><div class="kt-card-content grid gap-3">
        @forelse($registers as $register)
            <form method="POST" action="{{ route('point-of-sale.registers.update', $register->uuid) }}" class="grid gap-2 rounded-lg bg-muted/30 p-3 text-sm sm:grid-cols-4 sm:items-end">
                @csrf @method('PUT')
                <label class="grid gap-1 text-xs">Name<input name="name" value="{{ $register->name }}" required maxlength="80" class="kt-input"></label>
                <label class="grid gap-1 text-xs">Receipt prefix<input name="receipt_prefix" value="{{ $register->receipt_prefix }}" required maxlength="12" class="kt-input"></label>
                <label class="flex items-center gap-2 text-xs"><input type="hidden" name="is_active" value="0"><input type="checkbox" name="is_active" value="1" @checked($register->is_active)> Active</label>
                <button type="submit" class="kt-btn kt-btn-sm kt-btn-outline">Save</button>
            </form>
        @empty
            <p class="text-sm text-muted-foreground">No tills yet.</p>
        @endforelse
    </div></div>

    <form method="POST" action="{{ route('point-of-sale.registers.store') }}" class="kt-card"><div class="kt-card-content grid gap-3 text-sm sm:grid-cols-3 sm:items-end">
        @csrf
        <label class="grid gap-1 text-xs">New till<input name="name" value="{{ old('name') }}" required maxlength="80" class="kt-input" placeholder="e.g. Back counter"></label>
        <label class="grid gap-1 text-xs">Receipt prefix<input name="receipt_prefix" value="{{ old('receipt_prefix') }}" required maxlength="12" class="kt-input" placeholder="e.g. BC"></label>
        <button type="submit" class="kt-btn kt-btn-sm kt-btn-primary">Add till</button>
    </div></form>
</div>
@endsection
