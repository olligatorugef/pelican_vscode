<!DOCTYPE html>
<html>
<head>
    <script>performance.mark('code/didStartRenderer')</script>
    <meta charset="utf-8" />
    <title>{{ $title }}</title>
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, minimum-scale=1.0, user-scalable=no">
    <meta name="mobile-web-app-capable" content="yes" />
    <meta id="vscode-workbench-web-configuration" data-settings="{{ json_encode($config, JSON_UNESCAPED_SLASHES) }}">
    <meta id="vscode-workbench-builtin-extensions" data-settings="[]">
    <link rel="icon" href="{{ $base }}/favicon.ico" type="image/x-icon" />
    <link rel="manifest" href="{{ $base }}/manifest.json" crossorigin="use-credentials">
    <link data-name="vs/workbench/workbench.web.main" rel="stylesheet" href="{{ $base }}/out/vs/workbench/workbench.web.main.internal.css" />
    <style id="vscode-css-modules" type="text/css" media="screen"></style>
</head>
<body aria-label=""></body>
<script>
    const baseUrl = new URL(@json($base), window.location.origin).toString();
    globalThis._VSCODE_FILE_ROOT = baseUrl + '/out/';
</script>
<script>performance.mark('code/willLoadWorkbenchMain');</script>
<script src="{{ $base }}/out/nls.messages.js"></script>
<script type="module">
    import { create, URI } from @json($base . '/out/vs/workbench/workbench.web.main.internal.js');

    const config = JSON.parse(document.getElementById('vscode-workbench-web-configuration').getAttribute('data-settings'));
    const folderUri = URI.revive(config.folderUri);

    create(document.body, {
        ...config,
        folderUri,
        workspaceProvider: {
            workspace: { folderUri },
            trusted: true,
            payload: Object.create(null),
            // This page only opens one server: other folders open the panel instead.
            open: async () => {
                window.open(config.homeIndicator.href, '_blank');
                return true;
            },
        },
    });
</script>
</html>
