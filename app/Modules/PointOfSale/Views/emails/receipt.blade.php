<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8">@include('point-of-sale::receipt-styles')</head>
<body>
    @include('point-of-sale::partials-receipt')
    <p class="actions"><a href="{{ $webUrl }}">Open this receipt online</a></p>
</body>
</html>
