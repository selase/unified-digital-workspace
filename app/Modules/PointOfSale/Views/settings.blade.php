@extends('layouts.metronic.app')

@section('title', 'Point of Sale settings')

@php use App\Modules\PointOfSale\Support\Presets; @endphp

@section('content')
<div class="flex flex-col gap-6">
    <div>
        <a href="{{ route('point-of-sale.index') }}" class="text-xs text-muted-foreground">← Point of Sale</a>
        <h1 class="text-xl font-bold text-foreground">Point of Sale settings</h1>
        <p class="text-xs text-muted-foreground">Choosing a business type sets the switches below to that type's defaults. You can then turn any single feature on or off. Turning a feature off hides it; nothing recorded with it is deleted.</p>
    </div>

    @include('point-of-sale::partials-alerts')

    @can('pos.manage')
    <form method="POST" action="{{ route('point-of-sale.settings.update') }}" class="flex flex-col gap-6"
          x-data="{ preset: @js(old('preset', $settings->preset)), current: @js($settings->preset), features: @js($settings->features ?? []), defaults: @js(collect(Presets::TYPES)->mapWithKeys(fn ($t) => [$t => Presets::defaults($t)])) }"
          x-effect="if (preset !== current) { features = { ...defaults[preset] }; current = preset }">
        @csrf @method('PUT')

        <div class="kt-card"><div class="kt-card-content grid gap-4">
            <label class="grid max-w-sm gap-1 text-sm">Kind of business
                <select name="preset" x-model="preset" class="kt-input">
                    @foreach(Presets::LABELS as $type => $label)<option value="{{ $type }}">{{ $label }}</option>@endforeach
                </select>
            </label>
            <div class="grid gap-2 sm:grid-cols-2">
                @foreach(Presets::FEATURE_LABELS as $feature => $label)
                    <label class="flex items-start gap-2 rounded-lg bg-muted/30 p-3 text-sm">
                        <input type="checkbox" name="features[{{ $feature }}]" value="1" x-model="features.{{ $feature }}" @checked($settings->features[$feature] ?? false) class="mt-1">
                        <span>{{ $label }}</span>
                    </label>
                @endforeach
            </div>
        </div></div>

        <div class="kt-card"><div class="kt-card-content grid gap-4 sm:grid-cols-2">
            <label class="flex items-center gap-2 text-sm"><input type="hidden" name="prices_include_tax" value="0"><input type="checkbox" name="prices_include_tax" value="1" @checked($settings->prices_include_tax)> Shelf prices include tax</label>
            <label class="flex items-center gap-2 text-sm"><input type="hidden" name="refunds_need_approval" value="0"><input type="checkbox" name="refunds_need_approval" value="1" @checked($settings->refunds_need_approval)> Refunds need a manager's approval</label>
            <label class="grid gap-1 text-sm">Round cash totals
                <select name="cash_rounding" class="kt-input">
                    <option value="none" @selected($settings->cash_rounding === 'none')>No rounding</option>
                    <option value="ten_pesewas" @selected($settings->cash_rounding === 'ten_pesewas')>To the nearest 10 pesewas</option>
                </select>
            </label>
            <label class="grid gap-1 text-sm">Largest discount a cashier may give without approval (%)
                <input type="number" name="discount_limit_percent" min="0" max="100" step="0.5" value="{{ $settings->discount_limit_bp / 100 }}" class="kt-input">
            </label>
            <label class="grid gap-1 text-sm">Alert managers when a shift's cash is over or short by more than
                <input type="number" name="difference_alert" min="0" step="0.01" value="{{ $settings->difference_alert / 100 }}" class="kt-input">
            </label>
            <label class="grid gap-1 text-sm">Receipt paper
                <select name="receipt_width" class="kt-input">
                    <option value="80" @selected((int) $settings->receipt_width === 80)>80 mm</option>
                    <option value="58" @selected((int) $settings->receipt_width === 58)>58 mm</option>
                </select>
            </label>
            <label class="flex items-center gap-2 text-sm"><input type="hidden" name="auto_print" value="0"><input type="checkbox" name="auto_print" value="1" @checked($settings->auto_print)> Print the receipt after every sale</label>
            <label class="grid gap-1 text-sm sm:col-span-2">Receipt header
                <textarea name="receipt_header" rows="2" maxlength="500" class="kt-input">{{ $settings->receipt_header }}</textarea>
            </label>
            <label class="grid gap-1 text-sm sm:col-span-2">Receipt footer
                <textarea name="receipt_footer" rows="2" maxlength="500" class="kt-input">{{ $settings->receipt_footer }}</textarea>
            </label>
        </div></div>

        <div class="kt-card"><div class="kt-card-content grid gap-3 text-sm sm:grid-cols-2">
            <div class="sm:col-span-2">
                <h2 class="font-semibold">Where shifts are posted in the books</h2>
                <p class="text-xs text-muted-foreground">Approving a shift posts one journal. Leave these as they are unless your accountant uses other accounts.</p>
            </div>
            @foreach(App\Modules\PointOfSale\Http\Controllers\SettingsController::ACCOUNT_LABELS as $key => $label)
                <label class="grid gap-1 text-xs">{{ $label }}
                    <select name="accounts[{{ $key }}]" class="kt-input">
                        <option value="">Default{{ isset($defaultAccounts[$key]) ? ': '.$defaultAccounts[$key]->code.' '.$defaultAccounts[$key]->name : '' }}</option>
                        @foreach($ledgerAccounts as $account)<option value="{{ $account->id }}" @selected((int) ($settings->accounts[$key] ?? 0) === $account->id)>{{ $account->code }} {{ $account->name }}</option>@endforeach
                    </select>
                </label>
            @endforeach
        </div></div>

        <div><button type="submit" class="kt-btn kt-btn-primary">Save settings</button></div>
    </form>
    @endcan

    @can('pos.approve')
        <form method="POST" action="{{ route('point-of-sale.settings.pin') }}" class="kt-card"><div class="kt-card-content grid gap-3 text-sm sm:grid-cols-3 sm:items-end">
            @csrf
            <div class="sm:col-span-3">
                <h2 class="font-semibold">My approval PIN</h2>
                <p class="text-xs text-muted-foreground">You type this on a cashier's screen to approve a large discount, a void or a refund. {{ $hasPin ? 'You have a PIN; saving replaces it.' : 'You have not set one yet.' }}</p>
            </div>
            <label class="grid gap-1 text-xs">New PIN (4 to 6 digits)<input name="pin" type="password" inputmode="numeric" pattern="[0-9]{4,6}" required autocomplete="new-password" class="kt-input"></label>
            <label class="grid gap-1 text-xs">Type it again<input name="pin_confirmation" type="password" inputmode="numeric" pattern="[0-9]{4,6}" required autocomplete="new-password" class="kt-input"></label>
            <button type="submit" class="kt-btn kt-btn-sm kt-btn-outline">Save PIN</button>
        </div></form>
    @endcan
</div>
@endsection
