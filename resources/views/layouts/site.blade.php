<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="referrer" content="no-referrer">
    <title>@yield('title', 'Проверка кошелька')</title>
    @php($ogTitle = trim($__env->yieldContent('og_title', 'Wallet Checker — проверка Bitcoin и Ethereum кошельков')))
    @php($ogDesc = trim($__env->yieldContent('og_description', 'Валидность адреса и баланс по базе из 270 млн адресов Bitcoin и Ethereum. Пакетная проверка и API.')))
    <meta name="description" content="{{ $ogDesc }}">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="Wallet Checker">
    <meta property="og:locale" content="ru_RU">
    <meta property="og:title" content="{{ $ogTitle }}">
    <meta property="og:description" content="{{ $ogDesc }}">
    <meta property="og:url" content="{{ trim($__env->yieldContent('og_url', url()->current())) }}">
    <meta property="og:image" content="{{ asset('og-invite.png') }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta property="og:image:alt" content="Wallet Checker — приглашение в кабинет">
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="{{ $ogTitle }}">
    <meta name="twitter:description" content="{{ $ogDesc }}">
    <meta name="twitter:image" content="{{ asset('og-invite.png') }}">
    @yield('head')
    <style>
        :root {
            --bg: #f6f7f9; --card: #fff; --text: #14161a; --muted: #6b7280; --border: #e3e6ea;
            --accent: #f7931a; --ok: #15803d; --ok-bg: #ecfdf3; --bad: #b91c1c; --bad-bg: #fef2f2;
        }
        @media (prefers-color-scheme: dark) {
            :root {
                --bg: #0f1115; --card: #171a21; --text: #e8eaed; --muted: #9aa0a6; --border: #2a2f39;
                --ok: #4ade80; --ok-bg: #0f2a1a; --bad: #f87171; --bad-bg: #2a1212;
            }
        }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--bg); color: var(--text);
               font: 16px/1.5 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        main { max-width: 720px; margin: 0 auto; padding: 56px 16px; }
        main.wide { max-width: 980px; }
        h1 { font-size: 28px; margin: 0 0 6px; }
        p.lead { color: var(--muted); margin: 0 0 28px; }
        form.inline { display: flex; gap: 8px; }
        input { flex: 1; min-width: 0; padding: 14px 16px; font: 15px ui-monospace, SFMono-Regular, Menlo, monospace;
                border: 1px solid var(--border); border-radius: 10px; background: var(--card); color: var(--text); }
        input:focus { outline: 2px solid var(--accent); outline-offset: -1px; }
        button { padding: 12px 22px; border: 0; border-radius: 10px; background: var(--accent); color: #fff;
                 font-weight: 600; font-size: 15px; cursor: pointer; }
        .card { margin-top: 24px; background: var(--card); border: 1px solid var(--border); border-radius: 14px; padding: 22px; }
        .badge { display: inline-block; padding: 3px 10px; border-radius: 999px; font-size: 13px; font-weight: 600; }
        .badge.ok { color: var(--ok); background: var(--ok-bg); }
        .badge.bad { color: var(--bad); background: var(--bad-bg); }
        .addr { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 14px; word-break: break-all; margin: 12px 0 18px; }
        .balance { font-size: 34px; font-weight: 700; letter-spacing: -0.5px; }
        .balance small { font-size: 18px; color: var(--muted); font-weight: 500; }
        dl { display: grid; grid-template-columns: max-content 1fr; gap: 6px 18px; margin: 18px 0 0; font-size: 14px; }
        dt { color: var(--muted); }
        dd { margin: 0; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; }
        .api { margin-top: 40px; font-size: 14px; color: var(--muted); }
        .api code { background: var(--card); border: 1px solid var(--border); border-radius: 6px; padding: 2px 6px; color: var(--text); }
        .row { display: flex; gap: 8px; }
        textarea { width: 100%; min-height: 220px; padding: 14px 16px; font: 13px/1.5 ui-monospace, SFMono-Regular, Menlo, monospace;
                   border: 1px solid var(--border); border-radius: 10px; background: var(--card); color: var(--text); resize: vertical; }
        textarea:focus { outline: 2px solid var(--accent); outline-offset: -1px; }
        button.secondary { background: transparent; color: var(--text); border: 1px solid var(--border); }
        button:disabled { opacity: .5; cursor: not-allowed; }
        .muted { color: var(--muted); }
        .topbar { display: flex; justify-content: space-between; align-items: center; gap: 12px; margin-bottom: 28px; flex-wrap: wrap; }
        .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 12px; margin-top: 18px; }
        .stat { border: 1px solid var(--border); border-radius: 12px; padding: 12px 14px; }
        .stat b { display: block; font-size: 20px; font-variant-numeric: tabular-nums; word-break: break-all; }
        .stat span { font-size: 13px; color: var(--muted); }
        .jobcard { border: 1px solid var(--border); border-radius: 12px; padding: 12px 14px; }
        .jobcard b { font-variant-numeric: tabular-nums; }
        .tbl { width: 100%; border-collapse: collapse; font-size: 13px; margin-top: 14px; }
        .tbl th { text-align: left; color: var(--muted); font-weight: 500; padding: 6px 8px; border-bottom: 1px solid var(--border); }
        .tbl td { padding: 6px 8px; border-bottom: 1px solid var(--border); vertical-align: top; }
        .tbl td.mono { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; word-break: break-all; }
        .tbl td.num { text-align: right; font-family: ui-monospace, SFMono-Regular, Menlo, monospace; white-space: nowrap; }
        .scroll { overflow-x: auto; }
        .notice { margin-top: 16px; padding: 12px 14px; border-radius: 10px; background: var(--ok-bg); color: var(--ok); font-size: 14px; }
        .notice.bad { background: var(--bad-bg); color: var(--bad); }
        .secret { font-family: ui-monospace, SFMono-Regular, Menlo, monospace; user-select: all; word-break: break-all;
                  background: var(--bg); border: 1px dashed var(--border); border-radius: 8px; padding: 10px 12px; margin-top: 8px; }
        h2 { font-size: 18px; margin: 0 0 4px; }
        @media (max-width: 480px) { form.inline { flex-direction: column; } button { padding: 14px; } }
    </style>
</head>
<body>
<main class="@yield('main_class')">
    @yield('content')
</main>
</body>
</html>
