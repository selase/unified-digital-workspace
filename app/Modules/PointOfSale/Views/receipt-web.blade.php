<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $receipt['is_refund'] ? 'Refund' : 'Receipt' }} {{ $receipt['number'] }} · {{ $receipt['business']['name'] }}</title>
    @include('point-of-sale::receipt-styles')
</head>
<body>
    @include('point-of-sale::partials-receipt')
    <div class="actions"><button type="button" onclick="window.print()">Print or save</button></div>
</body>
</html>
