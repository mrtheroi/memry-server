@props(['title'])
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $title }} · memry</title>
    {{-- Inline on purpose: these pages must work on servers that never built the front-end assets. --}}
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; padding: 32px 16px; background: #f3f4f6; color: #374151; font: 16px/24px -apple-system, BlinkMacSystemFont, 'Segoe UI', Helvetica, Arial, sans-serif; }
        main { max-width: 440px; margin: 0 auto; padding: 24px 32px 32px; background: #fff; border-radius: 12px; overflow-wrap: anywhere; }
        img { display: block; width: 220px; max-width: 100%; height: auto; margin: 0 auto; }
        h1 { margin: 0 0 12px; font-size: 22px; line-height: 30px; color: #05313a; }
        p, ul { margin: 0 0 16px; }
        ul { padding-left: 20px; }
        label { display: block; margin-bottom: 6px; font-weight: 600; color: #05313a; }
        input { width: 100%; padding: 12px; border: 1px solid #6b7280; border-radius: 8px; font: inherit; color: #05313a; }
        input.code { font: 600 24px/32px 'SFMono-Regular', Menlo, Consolas, monospace; letter-spacing: 6px; }
        button { width: 100%; margin-top: 16px; padding: 12px; border: 1px solid #05313a; border-radius: 8px; background: #05313a; color: #fff; font: inherit; font-weight: 600; cursor: pointer; }
        button.secondary { margin-top: 12px; background: #fff; color: #05313a; }
        button.link { width: auto; padding: 0; border: 0; background: none; color: #05313a; font-size: 14px; font-weight: 400; text-decoration: underline; }
        a { color: #05313a; }
        input:focus-visible, button:focus-visible, a:focus-visible { outline: 3px solid #f58a3c; outline-offset: 2px; }
        .error { margin: 8px 0 0; color: #b91c1c; }
        .note { margin: 20px 0 0; font-size: 14px; line-height: 22px; color: #4b5563; }
    </style>
</head>
<body>
    <main>
        <img src="{{ asset('images/memry-logo-horizontal.png') }}" width="220" height="110" alt="memry">
        <h1>{{ $title }}</h1>
        {{ $slot }}
    </main>
</body>
</html>
