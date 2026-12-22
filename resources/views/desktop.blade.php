<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ trans('vscode::messages.desktop.title') }} · {{ $server->name }}</title>
    <style>
        :root { color-scheme: dark; --bg:#0b0f17; --card:#121826; --line:#1f2937; --text:#e5e7eb; --muted:#9ca3af; --accent:#3b82f6; }
        * { box-sizing: border-box; }
        body { margin:0; min-height:100vh; display:grid; place-items:center; background:radial-gradient(1200px 600px at 50% -10%, #1e3a8a55, transparent), var(--bg); color:var(--text); font:15px/1.55 ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif; }
        .card { width:min(560px, calc(100% - 32px)); background:var(--card); border:1px solid var(--line); border-radius:16px; padding:32px; box-shadow:0 20px 60px #0008; }
        .logo { display:flex; align-items:center; gap:12px; margin-bottom:20px; }
        .logo svg { width:40px; height:40px; }
        h1 { font-size:20px; margin:0; }
        .server { color:var(--muted); font-size:14px; }
        p { color:var(--muted); margin:12px 0; }
        .btn { display:flex; align-items:center; justify-content:center; gap:8px; width:100%; padding:12px 16px; border-radius:10px; background:var(--accent); color:#fff; font-weight:600; text-decoration:none; border:0; cursor:pointer; font-size:15px; }
        .btn:hover { filter:brightness(1.1); }
        .alt { display:flex; flex-wrap:wrap; gap:8px; margin-top:10px; }
        .alt a { flex:1; text-align:center; padding:8px 10px; border:1px solid var(--line); border-radius:8px; color:var(--text); text-decoration:none; font-size:13px; white-space:nowrap; }
        .alt a:hover { border-color:var(--accent); }
        ol { color:var(--muted); padding-left:20px; margin:8px 0 0; }
        ol a { color:#93c5fd; }
        hr { border:0; border-top:1px solid var(--line); margin:24px 0; }
        .cmd { display:flex; gap:8px; align-items:center; background:#0b0f17; border:1px solid var(--line); border-radius:8px; padding:8px 8px 8px 12px; }
        .cmd code { flex:1; font:13px ui-monospace, SFMono-Regular, Consolas, monospace; color:#e5e7eb; overflow-x:auto; white-space:nowrap; }
        .cmd button { background:#1f2937; color:var(--text); border:0; border-radius:6px; padding:6px 10px; cursor:pointer; font-size:12px; }
        small { color:var(--muted); display:block; margin-top:16px; font-size:12px; }
    </style>
</head>
<body>
<main class="card">
    <div class="logo">
        <svg viewBox="0 0 100 100" aria-hidden="true"><path fill="#0065A9" d="M96.5 10.8 75.9.9a6.2 6.2 0 0 0-7.1 1.2L29.4 38 12.2 25a4.1 4.1 0 0 0-5.3.2l-5.5 5a4.2 4.2 0 0 0 0 6.1L16.3 50 1.4 63.6a4.2 4.2 0 0 0 0 6.2l5.5 5a4.1 4.1 0 0 0 5.3.2l17.2-13 39.4 35.9a6.2 6.2 0 0 0 7.1 1.2l20.6-9.9a6.2 6.2 0 0 0 3.5-5.6V16.4a6.2 6.2 0 0 0-3.5-5.6ZM75 72.7 45.1 50 75 27.3v45.4Z"/></svg>
        <div>
            <h1>{{ trans('vscode::messages.desktop.title') }}</h1>
            <div class="server">{{ $server->name }}</div>
        </div>
    </div>

    <p>{{ trans('vscode::messages.desktop.intro') }}</p>
    <a class="btn" id="open" href="{{ $links['VS Code'] }}">{{ trans('vscode::messages.desktop.open') }}</a>
    <div class="alt">
        @foreach ($links as $name => $link)
            @continue($name === 'VS Code')
            <a href="{{ $link }}">{{ $name }}</a>
        @endforeach
    </div>

    <hr>
    <strong>{{ trans('vscode::messages.desktop.first_time') }}</strong>
    <ol>
        <li>{!! trans('vscode::messages.desktop.step_install', ['marketplace' => e($marketplace), 'vsix' => e($vsix)]) !!}</li>
        <li>{{ trans('vscode::messages.desktop.step_open') }}</li>
        <li>{{ trans('vscode::messages.desktop.step_allow') }}</li>
    </ol>
    @if ($ssh)
        <hr>
        <strong>SSH</strong>
        <p>{{ trans('vscode::messages.desktop.ssh') }}</p>
        <div class="cmd"><code id="ssh">{{ $ssh }}</code><button type="button" onclick="navigator.clipboard.writeText(document.getElementById('ssh').textContent); this.textContent='✓'">{{ trans('vscode::messages.desktop.copy') }}</button></div>
    @endif
    <small>{{ trans('vscode::messages.desktop.note', ['days' => $days]) }}</small>
</main>
<script>
    // Try to open VS Code right away; the button stays there if the browser blocks it.
    setTimeout(() => { window.location.href = document.getElementById('open').href; }, 400);
</script>
</body>
</html>
