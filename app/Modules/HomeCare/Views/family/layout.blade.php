<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>@yield('title') · {{ $organisation ?? $tenant->name }}</title>
    <style>
        body { margin: 0; font-family: system-ui, sans-serif; background: #f4f5f7; color: #1f2937; }
        .wrap { max-width: 640px; margin: 0 auto; padding: 28px 16px; }
        .card { background: #fff; border-radius: 12px; padding: 20px; box-shadow: 0 1px 3px rgba(0,0,0,.08); margin-top: 16px; }
        h1 { font-size: 22px; margin: 0 0 4px; } h2 { font-size: 16px; margin: 0 0 10px; }
        .muted { color: #6b7280; font-size: 13px; }
        label { display: block; font-size: 14px; font-weight: 600; margin-top: 12px; }
        input { width: 100%; box-sizing: border-box; margin-top: 6px; padding: 10px 12px; border: 0; border-radius: 8px; background: #f3f4f6; font-size: 15px; font-family: inherit; }
        .btn { margin-top: 16px; padding: 11px 18px; border: 0; border-radius: 8px; background: #2563eb; color: #fff; font-size: 15px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; }
        .btn.light { background: #e5e7eb; color: #1f2937; margin: 0; }
        .bad { background: #fef2f2; color: #b91c1c; padding: 10px 14px; border-radius: 8px; margin-top: 14px; font-size: 14px; }
        .ok { background: #ecfdf5; color: #047857; padding: 10px 14px; border-radius: 8px; margin-top: 14px; font-size: 14px; }
        .visit { padding: 10px 0; border-bottom: 1px solid #e5e7eb; font-size: 14px; } .visit:last-child { border-bottom: 0; }
        .visit small { display: block; color: #6b7280; }
        .hp { position: absolute; left: -9999px; }
        .row { display: flex; gap: 10px; align-items: center; justify-content: space-between; }
    </style>
</head>
<body>
<div class="wrap">
    @yield('content')
</div>
</body>
</html>
