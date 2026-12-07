@php
    use App\Modules\Finance\Support\Money;
    $m = fn (int $minor): string => Money::format($minor, $receipt['currency']);
@endphp
<div class="receipt">
    <div class="center">
        <div class="strong big">{{ $receipt['business']['name'] }}</div>
        @if($receipt['business']['address'])<div>{{ $receipt['business']['address'] }}</div>@endif
        @if($receipt['business']['phone'])<div>Tel {{ $receipt['business']['phone'] }}</div>@endif
        @if($receipt['business']['tax_number'])<div>TIN {{ $receipt['business']['tax_number'] }}</div>@endif
        @if($receipt['header'])<div class="gap">{{ $receipt['header'] }}</div>@endif
    </div>
    <div class="rule"></div>
    @if($receipt['is_refund'])<div class="center strong">Refund @if($receipt['original_number'])of {{ $receipt['original_number'] }}@endif</div>@endif
    @if($receipt['status'] === 'voided')<div class="center strong">Voided</div>@endif
    <div class="row"><span>{{ $receipt['is_refund'] ? 'Refund' : 'Receipt' }} {{ $receipt['number'] }}</span><span>{{ $receipt['when'] }}</span></div>
    <div class="row"><span>{{ $receipt['register'] }}</span>@if($receipt['cashier'])<span>Served by {{ $receipt['cashier'] }}</span>@endif</div>
    <div class="rule"></div>
    @foreach($receipt['lines'] as $line)
        <div>{{ $line['description'] }}</div>
        <div class="row"><span>{{ $line['quantity'] }} × {{ $m($line['unit_price']) }}</span><span>{{ $m($line['line_total']) }}</span></div>
        @if($line['discount'])<div class="row small"><span>discount</span><span>−{{ $m(abs($line['discount'])) }}</span></div>@endif
    @endforeach
    <div class="rule"></div>
    <div class="row"><span>Subtotal</span><span>{{ $m($receipt['subtotal']) }}</span></div>
    @if($receipt['discount_total'])<div class="row"><span>Discount</span><span>−{{ $m(abs($receipt['discount_total'])) }}</span></div>@endif
    @foreach($receipt['taxes'] as $name => $amount)<div class="row small"><span>{{ $name }} included</span><span>{{ $m($amount) }}</span></div>@endforeach
    @if($receipt['rounding'])<div class="row small"><span>Rounding</span><span>{{ $m($receipt['rounding']) }}</span></div>@endif
    <div class="row strong big"><span>Total</span><span>{{ $m($receipt['grand_total']) }}</span></div>
    @foreach($receipt['payments'] as $payment)
        <div class="row"><span>{{ $payment['method'] }}@if($payment['reference']) {{ $payment['reference'] }}@endif</span><span>{{ $m($payment['amount']) }}</span></div>
    @endforeach
    @if($receipt['change'])<div class="row strong"><span>Change</span><span>{{ $m($receipt['change']) }}</span></div>@endif
    @if($receipt['footer'])<div class="rule"></div><div class="center">{{ $receipt['footer'] }}</div>@endif
</div>
