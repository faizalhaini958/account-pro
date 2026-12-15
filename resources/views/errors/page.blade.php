@php
    $pages = [
        401 => ['title' => 'Sign in required', 'message' => 'Sign in to view this page, then pick up where you left off.', 'action' => 'Sign in', 'href' => '/login'],
        403 => ['title' => 'This page is out of reach', 'message' => 'Your account does not have access to this page. Ask your account administrator if you need it.', 'action' => 'Go to dashboard', 'href' => '/dashboard'],
        404 => ['title' => 'This page could not be found', 'message' => 'The link may have changed, or the page may have been removed. Check the address and try again.', 'action' => 'Go to homepage', 'href' => '/'],
        419 => ['title' => 'Your session has expired', 'message' => 'For your security, this page timed out. Sign in again before continuing.', 'action' => 'Sign in again', 'href' => '/login'],
        429 => ['title' => 'A little too much activity', 'message' => 'Please wait a moment before trying again. Your information is safe.', 'action' => 'Go to homepage', 'href' => '/'],
        500 => ['title' => 'We could not load this page', 'message' => 'Something went wrong on our side. Please try again in a moment.', 'action' => 'Go to homepage', 'href' => '/'],
        503 => ['title' => 'We will be back shortly', 'message' => 'Buku Kira is temporarily unavailable. Please try again in a few minutes.', 'action' => 'Try again', 'href' => request()->fullUrl()],
    ];
    $page = $pages[$status] ?? $pages[500];
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="theme-color" content="#f7f9fa">
    <title>{{ $status }} · {{ $page['title'] }} | Buku Kira</title>
    <style>
        :root { color-scheme: light; font-family: "Instrument Sans", -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif; }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; background: #f7f9fa; color: #1f3038; }
        a { color: inherit; }
        a:focus-visible { outline: 3px solid #477e74; outline-offset: 4px; }
        .shell { min-height: 100vh; max-width: 1280px; margin: auto; padding: 0 clamp(24px, 5.5vw, 80px); display: flex; flex-direction: column; }
        .top { min-height: 88px; display: flex; align-items: center; border-bottom: 1px solid #dce4e5; }
        .brand { display: inline-flex; align-items: center; gap: 12px; text-decoration: none; font-size: 19px; font-weight: 650; letter-spacing: -.035em; }
        .brand svg { width: 27px; height: 27px; }
        main { flex: 1; display: grid; grid-template-columns: minmax(0, 1fr) minmax(280px, 450px); gap: clamp(40px, 8vw, 120px); align-items: center; padding: 72px 0 96px; }
        .copy { max-width: 560px; }
        .status { margin: 0 0 22px; color: #58716b; font-size: 14px; font-weight: 600; }
        h1 { margin: 0; max-width: 12ch; font-size: clamp(43px, 5.4vw, 76px); line-height: 1.06; letter-spacing: -.065em; font-weight: 540; }
        .message { margin: 28px 0 0; max-width: 44ch; color: #53666d; font-size: clamp(17px, 1.7vw, 20px); line-height: 1.65; }
        .actions { display: flex; flex-wrap: wrap; align-items: center; gap: 14px 24px; margin-top: 38px; }
        .primary { display: inline-flex; min-height: 48px; align-items: center; justify-content: center; padding: 0 22px; border-radius: 5px; background: #1f3038; color: #fff; text-decoration: none; font-size: 15px; font-weight: 600; }
        .primary:hover { background: #314954; }
        .secondary { font-size: 15px; font-weight: 600; text-underline-offset: 4px; }
        .sheet { position: relative; overflow: hidden; width: 100%; aspect-ratio: 1 / 1.04; max-height: 480px; padding: 28px; border: 1px solid #cbd7d7; border-radius: 8px; background: #fff; box-shadow: 16px 18px 0 #e5ebe7; transform: rotate(2deg); }
        .sheet::before { content: ""; position: absolute; inset: 0 auto 0 25%; width: 1px; background: #dfe8e6; }
        .sheet::after { content: ""; position: absolute; inset: 0 auto 0 70%; width: 1px; background: #dfe8e6; }
        .sheet-head { display: flex; justify-content: space-between; align-items: center; padding-bottom: 22px; border-bottom: 1px solid #cbd7d7; color: #627a79; font-size: 12px; font-weight: 600; }
        .sheet-row { height: 13%; border-bottom: 1px solid #e1e9e8; }
        .sheet-code { position: absolute; z-index: 1; top: 50%; left: 50%; transform: translate(-50%, -50%) rotate(-2deg); padding: 5px 24px 10px; background: #fff; color: #1f3038; font-size: clamp(110px, 16vw, 190px); font-weight: 550; line-height: 1; letter-spacing: -.1em; font-variant-numeric: tabular-nums; }
        .sheet-corner { position: absolute; z-index: 2; right: 28px; bottom: 24px; width: 38px; height: 38px; border: 2px solid #abc5b7; border-radius: 50%; }
        .sheet-corner::after { content: ""; position: absolute; inset: 8px; border-radius: 50%; background: #abc5b7; }
        footer { display: flex; justify-content: space-between; gap: 20px; padding: 24px 0 32px; border-top: 1px solid #dce4e5; color: #677c80; font-size: 13px; }
        @media (max-width: 760px) { .top { min-height: 72px; } main { grid-template-columns: 1fr; padding: 54px 0 72px; } .sheet { max-width: 340px; max-height: 320px; order: -1; margin: 0 auto; } .sheet-code { font-size: 130px; } h1 { max-width: 14ch; } }
        @media (max-width: 480px) { .sheet { max-height: 250px; padding: 20px; } .sheet-code { font-size: 100px; } .sheet-head { padding-bottom: 14px; } .sheet-corner { width: 27px; height: 27px; right: 20px; bottom: 18px; } .sheet-corner::after { inset: 5px; } footer { flex-direction: column; gap: 6px; } }
        @media (prefers-reduced-motion: reduce) { .sheet { transform: none; } .sheet-code { transform: translate(-50%, -50%); } }
    </style>
</head>
<body>
    <div class="shell">
        <header class="top"><a class="brand" href="/"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path fill="currentColor" d="M2.5 21.5V12a9.5 9.5 0 0 1 19 0v9.5h-6V12a3.5 3.5 0 0 0-7 0v9.5z"/></svg>Buku Kira</a></header>
        <main>
            <div class="copy">
                <p class="status">Error {{ $status }}</p>
                <h1>{{ $page['title'] }}</h1>
                <p class="message">{{ $page['message'] }}</p>
                <div class="actions">
                    <a class="primary" href="{{ $page['href'] }}">{{ $page['action'] }}</a>
                    @if ($page['href'] !== '/')<a class="secondary" href="/">Go to homepage</a>@endif
                </div>
            </div>
            <div class="sheet" aria-hidden="true">
                <div class="sheet-head"><span>BUKU KIRA</span><span>PAGE STATUS</span></div>
                @for ($row = 0; $row < 7; $row++)<div class="sheet-row"></div>@endfor
                <div class="sheet-code">{{ $status }}</div><div class="sheet-corner"></div>
            </div>
        </main>
        <footer><span>Buku Kira</span><span>Clear records. Clear next steps.</span></footer>
    </div>
</body>
</html>
