@extends('layouts.metronic.app')

@section('title', 'Payroll setup')

@php
    use App\Modules\Payroll\Models\PayItem;
    use App\Modules\Payroll\Support\Money;
    $show = fn (PayItem $item, string $currency = 'GHS'): string => $item->calc === 'percent' ? rtrim(rtrim(number_format($item->value / 100, 2), '0'), '.').'% of '.strtolower(PayItem::BASES[$item->base]) : Money::format($item->value, $currency);
@endphp

@section('content')
<div class="flex flex-col gap-6">
    <div>
        <a href="{{ route('payroll.index') }}" class="text-xs text-muted-foreground">← Payroll</a>
        <h1 class="text-xl font-bold text-foreground">Payroll setup</h1>
        <p class="text-xs text-muted-foreground">Pay groups, the earnings and deductions that go on payslips, and who is paid under which group. Money is entered in whole currency units; percentages as percent.</p>
    </div>

    @include('payroll::partials-alerts')

    @if($paidCount > 50)
        <div class="rounded-lg bg-amber-50 p-3 text-sm text-amber-800">{{ $paidCount }} employees are set up for payroll. The Payroll package covers up to 50 paid employees; talk to us about a larger plan.</div>
    @endif

    <div class="kt-card"><div class="kt-card-content">
        <h2 class="mb-3 text-sm font-semibold">Pay groups</h2>
        <ul class="mb-4 grid gap-2 text-sm">
            @forelse($groups as $group)
                <li class="rounded-lg bg-muted/30 p-3">
                    @if($canManage)
                        <form method="POST" action="{{ route('payroll.setup.groups.update', $group->uuid) }}" class="grid gap-2 sm:grid-cols-4 sm:items-end">
                            @csrf @method('PUT')
                            <label class="grid gap-1 text-xs sm:col-span-2">Name<input name="name" value="{{ $group->name }}" class="kt-input" required></label>
                            <label class="grid gap-1 text-xs">Currency<input name="currency" value="{{ $group->currency }}" maxlength="3" class="kt-input" required></label>
                            <label class="grid gap-1 text-xs">Rule pack<select name="rule_pack" class="kt-input">@foreach($packs as $key => $label)<option value="{{ $key }}" @selected($group->rule_pack === $key)>{{ $label }}</option>@endforeach</select></label>
                            <label class="grid gap-1 text-xs">Paid by<select name="basis" class="kt-input"><option value="salaried" @selected($group->basis === 'salaried')>Salary</option><option value="hourly" @selected($group->basis === 'hourly')>Approved timesheet hours</option><option value="visit_hours" @selected($group->basis === 'visit_hours')>Approved Home Care visit hours</option></select></label>
                            <label class="grid gap-1 text-xs">Overtime after (h/week)<input name="overtime_hours" type="number" step="0.5" min="1" max="168" value="{{ $group->overtime_after_minutes ? $group->overtime_after_minutes / 60 : '' }}" class="kt-input"></label>
                            <label class="grid gap-1 text-xs">Overtime pays (%)<input name="overtime_percent" type="number" step="1" min="100" max="500" value="{{ $group->overtime_rate / 100 }}" class="kt-input"></label>
                            <div class="grid gap-1 text-xs"><label><input type="checkbox" name="separate_approver" value="1" @checked($group->separate_approver)> Separate approver</label><label><input type="checkbox" name="is_active" value="1" @checked($group->is_active)> Active</label></div>
                            <button class="kt-btn kt-btn-outline kt-btn-sm" type="submit">Save</button>
                        </form>
                        <div class="mt-1 text-xs text-muted-foreground">{{ $group->profiles_count }} employee(s){{ in_array($group->basis, ['hourly', 'visit_hours'], true) ? ' · hourly rates are set per employee below' : '' }}</div>
                    @else
                        {{ $group->name }} · {{ $group->currency }} · {{ $packs[$group->rule_pack] ?? $group->rule_pack }} · {{ $group->profiles_count }} employee(s)
                    @endif
                </li>
            @empty
                <li class="text-muted-foreground">No pay groups yet.</li>
            @endforelse
        </ul>
        @if($canManage)
            <form method="POST" action="{{ route('payroll.setup.groups.store') }}" class="grid gap-3 text-sm sm:grid-cols-5 sm:items-end">
                @csrf
                <label class="grid gap-1 text-xs sm:col-span-2">New pay group<input name="name" required class="kt-input" placeholder="e.g. Monthly staff"></label>
                <label class="grid gap-1 text-xs">Currency<input name="currency" value="GHS" maxlength="3" required class="kt-input"></label>
                <label class="grid gap-1 text-xs">Rule pack<select name="rule_pack" class="kt-input">@foreach($packs as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label>
                <label class="grid gap-1 text-xs">Paid by<select name="basis" class="kt-input"><option value="salaried">Salary</option><option value="hourly">Approved timesheet hours</option><option value="visit_hours">Approved Home Care visit hours</option></select></label>
                <label class="grid gap-1 text-xs">Overtime after (h/week)<input name="overtime_hours" type="number" step="0.5" min="1" max="168" class="kt-input" placeholder="None"></label>
                <label class="grid gap-1 text-xs">Overtime pays (%)<input name="overtime_percent" type="number" step="1" min="100" max="500" value="150" class="kt-input"></label>
                <div class="grid gap-1"><label class="text-xs"><input type="checkbox" name="separate_approver" value="1" checked> Separate approver</label><button class="kt-btn kt-btn-primary kt-btn-sm" type="submit">Add</button></div>
            </form>
        @endif
    </div></div>

    <div class="kt-card"><div class="kt-card-content">
        <h2 class="mb-3 text-sm font-semibold">Pay items</h2>
        <div class="mb-4 overflow-x-auto"><table class="w-full text-left text-sm">
            <thead><tr class="text-muted-foreground"><th class="py-2 pr-4">Code</th><th class="py-2 pr-4">Name</th><th class="py-2 pr-4">Type</th><th class="py-2 pr-4">Amount</th><th class="py-2 pr-4">Applies</th>@if($canManage)<th class="py-2"></th>@endif</tr></thead>
            <tbody>
            @forelse($items as $item)
                <tr class="border-t border-border/40">
                    <td class="py-2 pr-4">{{ $item->code }}</td><td class="py-2 pr-4">{{ $item->name }}@unless($item->is_active) <span class="text-xs text-muted-foreground">(inactive)</span>@endunless</td>
                    <td class="py-2 pr-4">{{ PayItem::KINDS[$item->kind] }}</td><td class="py-2 pr-4">{{ $show($item) }}</td>
                    <td class="py-2 pr-4">{{ $item->auto_apply ? ($item->pay_group_id ? 'One pay group' : 'Everyone') : 'Assigned only' }}</td>
                    @if($canManage)
                        <td class="py-2 text-right">
                            <details class="text-left"><summary class="kt-btn kt-btn-xs kt-btn-outline cursor-pointer">Edit</summary>
                                <form method="POST" action="{{ route('payroll.setup.items.update', $item->uuid) }}" class="mt-2 grid gap-2 rounded-lg bg-muted/30 p-3 text-xs sm:grid-cols-3">
                                    @csrf @method('PUT')
                                    <input name="code" value="{{ $item->code }}" required class="kt-input"><input name="name" value="{{ $item->name }}" required class="kt-input sm:col-span-2">
                                    <select name="kind" class="kt-input">@foreach(PayItem::KINDS as $key => $label)<option value="{{ $key }}" @selected($item->kind === $key)>{{ $label }}</option>@endforeach</select>
                                    <select name="calc" class="kt-input"><option value="fixed" @selected($item->calc === 'fixed')>Fixed amount</option><option value="percent" @selected($item->calc === 'percent')>Percent</option></select>
                                    <select name="base" class="kt-input">@foreach(PayItem::BASES as $key => $label)<option value="{{ $key }}" @selected($item->base === $key)>Percent of {{ strtolower($label) }}</option>@endforeach</select>
                                    <input name="amount" type="number" step="0.01" min="0" required value="{{ $item->value / 100 }}" class="kt-input">
                                    <select name="pay_group_id" class="kt-input"><option value="">All pay groups</option>@foreach($groups as $group)<option value="{{ $group->id }}" @selected($item->pay_group_id === $group->id)>{{ $group->name }} only</option>@endforeach</select>
                                    <div class="grid gap-1 sm:col-span-3"><label><input type="checkbox" name="auto_apply" value="1" @checked($item->auto_apply)> Apply to everyone in the pay group</label><label><input type="checkbox" name="is_taxable" value="1" @checked($item->is_taxable)> Taxable pay</label><label><input type="checkbox" name="is_pensionable" value="1" @checked($item->is_pensionable)> Pensionable pay</label><label><input type="checkbox" name="is_active" value="1" @checked($item->is_active)> Active</label></div>
                                    <button class="kt-btn kt-btn-primary kt-btn-sm sm:col-span-3" type="submit">Save item</button>
                                </form>
                            </details>
                        </td>
                    @endif
                </tr>
            @empty
                <tr><td colspan="6" class="py-4 text-center text-muted-foreground">No pay items yet. Basic pay and allowances come from HR automatically.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        @if($canManage)
            <form method="POST" action="{{ route('payroll.setup.items.store') }}" class="grid gap-3 text-sm sm:grid-cols-4">
                @csrf
                <input name="code" required class="kt-input" placeholder="Code, e.g. PEN">
                <input name="name" required class="kt-input sm:col-span-2" placeholder="Name, e.g. Pension (employee)">
                <select name="kind" class="kt-input">@foreach(PayItem::KINDS as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
                <select name="calc" class="kt-input"><option value="fixed">Fixed amount</option><option value="percent">Percent</option></select>
                <select name="base" class="kt-input">@foreach(PayItem::BASES as $key => $label)<option value="{{ $key }}">Percent of {{ strtolower($label) }}</option>@endforeach</select>
                <input name="amount" type="number" step="0.01" min="0" required class="kt-input" placeholder="Amount or percent">
                <select name="pay_group_id" class="kt-input"><option value="">All pay groups</option>@foreach($groups as $group)<option value="{{ $group->id }}">{{ $group->name }} only</option>@endforeach</select>
                <div class="grid gap-1 text-xs sm:col-span-2"><label><input type="checkbox" name="auto_apply" value="1" checked> Apply to everyone in the pay group</label><label><input type="checkbox" name="is_taxable" value="1"> Counts as taxable pay (earnings)</label><label><input type="checkbox" name="is_pensionable" value="1"> Counts as pensionable pay (earnings)</label></div>
                <button class="kt-btn kt-btn-primary" type="submit">Add pay item</button>
            </form>
        @endif
    </div></div>

    <div class="kt-card"><div class="kt-card-content">
        <h2 class="mb-3 text-sm font-semibold">Who is paid</h2>
        <div class="mb-4 overflow-x-auto"><table class="w-full text-left text-sm">
            <thead><tr class="text-muted-foreground"><th class="py-2 pr-4">Employee</th><th class="py-2 pr-4">Pay group</th><th class="py-2 pr-4">Basic pay</th><th class="py-2 pr-4">Hourly rate</th><th class="py-2 pr-4">Paid by</th><th class="py-2 pr-4">Payable</th></tr></thead>
            <tbody>
            @forelse($profiles as $profile)
                <tr class="border-t border-border/40">
                    <td class="py-2 pr-4">{{ $profile->employee?->first_name }} {{ $profile->employee?->last_name }}</td><td class="py-2 pr-4">{{ $profile->group?->name }}</td>
                    <td class="py-2 pr-4">{{ $profile->basic_override !== null ? Money::format($profile->basic_override, $profile->group?->currency ?? 'GHS') : 'From salary step' }}</td><td class="py-2 pr-4">{{ $profile->hourly_rate !== null ? Money::format($profile->hourly_rate, $profile->group?->currency ?? 'GHS') : '—' }}</td><td class="py-2 pr-4">{{ ['bank' => 'Bank', 'momo' => 'Mobile money', 'cash' => 'Cash'][$profile->payment_method] }} {{ $profile->payment_method === 'cash' ? '' : $profile->maskedAccount() }}</td><td class="py-2 pr-4">{{ $profile->is_payable ? 'Yes' : 'No' }}</td>
                </tr>
            @empty
                <tr><td colspan="6" class="py-4 text-center text-muted-foreground">No one is set up for payroll yet.</td></tr>
            @endforelse
            </tbody>
        </table></div>
        @if($canManage)
            <form method="POST" action="{{ route('payroll.setup.profiles.save') }}" class="grid gap-3 text-sm sm:grid-cols-4 sm:items-end">
                @csrf
                <label class="grid gap-1 text-xs">Employee<select name="employee_id" required class="kt-input"><option value="">Choose…</option>@foreach($employees as $employee)<option value="{{ $employee->id }}">{{ $employee->first_name }} {{ $employee->last_name }}</option>@endforeach</select></label>
                <label class="grid gap-1 text-xs">Pay group<select name="pay_group_id" required class="kt-input">@foreach($groups as $group)<option value="{{ $group->id }}">{{ $group->name }}</option>@endforeach</select></label>
                <label class="grid gap-1 text-xs">Basic pay override (leave empty to use the salary step)<input name="basic_override" type="number" step="0.01" min="0" class="kt-input"></label>
                <label class="grid gap-1 text-xs">Hourly rate (hourly groups)<input name="hourly_rate" type="number" step="0.01" min="0" class="kt-input"></label>
                <label class="grid gap-1 text-xs">Paid by<select name="payment_method" class="kt-input"><option value="bank">Bank transfer</option><option value="momo">Mobile money</option><option value="cash">Cash</option></select></label>
                <label class="grid gap-1 text-xs">Bank or network<input name="bank_name" class="kt-input" placeholder="e.g. GCB, MTN"></label>
                <label class="grid gap-1 text-xs">Account name<input name="account_name" class="kt-input"></label>
                <label class="grid gap-1 text-xs">Account or mobile number (leave empty to keep the saved one)<input name="account_number" autocomplete="off" class="kt-input"></label>
                <label class="text-xs"><input type="checkbox" name="is_payable" value="1" checked> Payable</label>
                <button class="kt-btn kt-btn-primary" type="submit">Save</button>
            </form>
        @endif
    </div></div>

    @include('payroll::partials-statutory')

    <div class="kt-card"><div class="kt-card-content">
        <h2 class="mb-1 text-sm font-semibold">About the rule packs</h2>
        <ul class="grid gap-2 text-xs text-muted-foreground">@foreach($packs as $key => $label)<li><strong class="text-foreground">{{ $label }}.</strong> {{ $packDescriptions[$key] ?? '' }}</li>@endforeach</ul>
    </div></div>

    <div class="kt-card"><div class="kt-card-content">
        <h2 class="mb-1 text-sm font-semibold">Payslip emails</h2>
        <p class="mb-3 text-xs text-muted-foreground">When a run is marked as paid, each employee with an email address is told their payslip is ready. The email has a sign-in link and shows no amounts.</p>
        <form method="POST" action="{{ route('payroll.setup.payslip-emails') }}" class="flex flex-wrap items-center gap-3 text-sm">
            @csrf
            <input type="hidden" name="email_payslips" value="0"><label class="flex items-center gap-2"><input type="checkbox" name="email_payslips" value="1" @checked($emailPayslips) @disabled(! $canManage)> Email employees when their payslip is ready</label>
            @if($canManage)<button class="kt-btn kt-btn-outline kt-btn-sm" type="submit">Save</button>@endif
        </form>
    </div></div>

    <div class="kt-card"><div class="kt-card-content">
        <h2 class="mb-1 text-sm font-semibold">Ledger accounts</h2>
        <p class="mb-3 text-xs text-muted-foreground">Where payroll posts in Finance. A locked run posts gross pay, net pay owed, deductions and employer contributions; a paid run posts the payment from the bank.</p>
        @if(! $ledgerOn)
            <p class="text-sm text-muted-foreground">Finance is not switched on for this organisation, so payroll does not post to a ledger.</p>
        @else
            <form method="POST" action="{{ route('payroll.setup.ledger.save') }}" class="grid gap-3 text-sm sm:grid-cols-2">
                @csrf
                @foreach(\App\Modules\Payroll\Models\PayrollSettings::FIELDS as $field => $label)
                    @php($type = in_array($field, ['expense_account_id', 'employer_expense_account_id'], true) ? 'expense' : ($field === 'bank_account_id' ? 'asset' : 'liability'))
                    <label class="grid gap-1 text-xs">{{ $label }}
                        <select name="{{ $field }}" required class="kt-input" @disabled(! $canManage)>
                            <option value="">Choose…</option>
                            @foreach($accounts->get($type, collect()) as $account)<option value="{{ $account->id }}" @selected((int) old($field, $ledgerSettings->{$field}) === $account->id)>{{ $account->code }} {{ $account->name }}</option>@endforeach
                        </select>
                    </label>
                @endforeach
                @if($canManage)<button class="kt-btn kt-btn-primary sm:col-span-2" type="submit">Save ledger accounts</button>@endif
            </form>
        @endif
    </div></div>
</div>
@endsection
