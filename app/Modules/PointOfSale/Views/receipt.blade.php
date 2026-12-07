<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $receipt['number'] }}</title>
    @include('point-of-sale::receipt-styles')
</head>
<body>
    @include('point-of-sale::partials-receipt')
    <div class="actions"><button type="button" onclick="window.print()">Print</button></div>
    <script>window.addEventListener('load', function () { window.print(); });</script>
</body>
</html>
