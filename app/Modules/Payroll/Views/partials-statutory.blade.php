@php
    use App\Modules\Payroll\Models\PayrollContributionRule;
    use App\Modules\Payroll\Models\PayrollTaxTable;
    use App\Modules\Payroll\Support\Money;
    $pct = fn (int $bp): string => rtrim(rtrim(number_format($bp / 100, 2), '0'), '.').'%';
@endphp
<div class="kt-card"><div class="kt-card-content flex flex-col gap-4">
    <div>
        <h2 class="text-sm font-semibold">Tax and contribution tables</h2>
        <p class="text-xs text-muted-foreground">Used by pay groups on the "Custom tax and contribution tables" rule pack. Each entry applies to pay periods starting on or after its start date, so a change in the law is a new entry, not an edit. If you use a US payroll provider, keep those pay groups on "Export only" and leave this empty.</p>
    </div>

    <div class="flex flex-col gap-2 text-sm">
        <h3 class="text-xs font-semibold uppercase text-muted-foreground">Income tax tables</h3>
        @forelse($taxTables as $table)
            <div class="rounded-lg bg-muted/30 p-3 {{ $table->is_active ? '' : 'opacity-60' }}">
                <div class="flex flex-wrap items-center justify-between gap-2"><strong>{{ $table->name }} ({{ $table->code }})</strong><span class="text-xs text-muted-foreground">{{ PayrollTaxTable::PERIODS[$table->period] }} · from {{ $table->effective_from->format('j M Y') }}</span></div>
                <div class="mt-1 text-xs text-muted-foreground">@foreach($table->bands as $band){{ $band->width === null ? 'Above that' : 'Next '.number_format($band->width / 100, 2) }} at {{ $pct($band->rate_bp) }}@if(! $loop->last) · @endif @endforeach</div>
                @if($canManage)<div class="mt-2 flex gap-2">
                    <form method="POST" action="{{ route('payroll.setup.tax-tables.toggle', $table->uuid) }}">@csrf<button class="kt-btn kt-btn-xs kt-btn-outline" type="submit">{{ $table->is_active ? 'Switch off' : 'Switch on' }}</button></form>
                    <form method="POST" action="{{ route('payroll.setup.tax-tables.destroy', $table->uuid) }}" onsubmit="return confirm('Remove this tax table?')">@csrf @method('DELETE')<button class="kt-btn kt-btn-xs kt-btn-outline" type="submit">Remove</button></form>
                </div>@endif
            </div>
        @empty
            <p class="text-muted-foreground">No tax tables. Pay groups on the Custom pack will have no income tax calculated.</p>
        @endforelse
        @if($canManage)
        <form method="POST" action="{{ route('payroll.setup.tax-tables.store') }}" class="grid gap-2 md:grid-cols-4">
            @csrf
            <input name="name" class="kt-input" placeholder="Name, for example Income tax" value="{{ old('name') }}" required><input name="code" class="kt-input" placeholder="Payslip code" value="{{ old('code', 'TAX') }}" required>
            <select name="period" class="kt-input">@foreach(PayrollTaxTable::PERIODS as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
            <input name="effective_from" type="date" class="kt-input" value="{{ old('effective_from') }}" required>
            <textarea name="bands" rows="5" class="kt-input h-28 md:col-span-3" placeholder="One band per line: amount of pay, rate %&#10;588, 0&#10;80, 5&#10;100, 10&#10;rest, 35" required>{{ old('bands') }}</textarea>
            <button class="kt-btn kt-btn-primary self-start" type="submit">Add tax table</button>
        </form>
        @endif
    </div>

    <div class="flex flex-col gap-2 text-sm">
        <h3 class="text-xs font-semibold uppercase text-muted-foreground">Contributions</h3>
        @forelse($contributionRules as $rule)
            <div class="flex flex-wrap items-center justify-between gap-2 rounded-lg bg-muted/30 p-3 {{ $rule->is_active ? '' : 'opacity-60' }}">
                <span><strong>{{ $rule->name }} ({{ $rule->code }})</strong> · {{ PayrollContributionRule::PARTIES[$rule->party] }} · {{ $pct($rule->rate_bp) }} of {{ mb_strtolower(PayrollContributionRule::BASES[$rule->base]) }}@if($rule->ceiling) up to {{ number_format($rule->ceiling / 100, 2) }}@endif @if($rule->pre_tax)· before tax @endif · from {{ $rule->effective_from->format('j M Y') }}@if($rule->effective_to) to {{ $rule->effective_to->format('j M Y') }}@endif</span>
                @if($canManage)<span class="flex gap-2">
                    <form method="POST" action="{{ route('payroll.setup.contributions.toggle', $rule->uuid) }}">@csrf<button class="kt-btn kt-btn-xs kt-btn-outline" type="submit">{{ $rule->is_active ? 'Switch off' : 'Switch on' }}</button></form>
                    <form method="POST" action="{{ route('payroll.setup.contributions.destroy', $rule->uuid) }}" onsubmit="return confirm('Remove this rule?')">@csrf @method('DELETE')<button class="kt-btn kt-btn-xs kt-btn-outline" type="submit">Remove</button></form>
                </span>@endif
            </div>
        @empty
            <p class="text-muted-foreground">No contribution rules.</p>
        @endforelse
        @if($canManage)
        <form method="POST" action="{{ route('payroll.setup.contributions.store') }}" class="grid gap-2 md:grid-cols-4">
            @csrf
            <input name="name" class="kt-input" placeholder="Name, for example Social security" required><input name="code" class="kt-input" placeholder="Payslip code" required>
            <select name="party" class="kt-input">@foreach(PayrollContributionRule::PARTIES as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
            <input name="rate" type="number" step="0.01" min="0.01" max="100" class="kt-input" placeholder="Rate %" required>
            <select name="base" class="kt-input">@foreach(PayrollContributionRule::BASES as $key => $label)<option value="{{ $key }}">Of {{ mb_strtolower($label) }}</option>@endforeach</select>
            <input name="ceiling" type="number" step="0.01" min="0.01" class="kt-input" placeholder="Pay ceiling per period (optional)">
            <input name="effective_from" type="date" class="kt-input" required><input name="effective_to" type="date" class="kt-input" title="Optional end date">
            <label class="flex items-center gap-2 text-xs"><input type="checkbox" name="pre_tax" value="1"> Taken before tax (employee only)</label>
            <button class="kt-btn kt-btn-primary" type="submit">Add contribution</button>
        </form>
        @endif
    </div>

    @if($canManage)
    <form method="POST" action="{{ route('payroll.setup.ghana-preset') }}" class="flex flex-wrap items-center gap-3 text-xs text-muted-foreground">@csrf<button class="kt-btn kt-btn-xs kt-btn-outline" type="submit">Start from the Ghana figures</button> Loads the Ghana PAYE table and SSNIT rules (effective 1 September 2026) as entries you can edit. Have your accountant confirm the SSNIT rates.</form>
    @endif
</div></div>
