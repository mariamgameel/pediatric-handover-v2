<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $config->get('ui.title') ?? config('app.name') . ' - Swagger UI' }}</title>

    <link
        rel="stylesheet"
        href="https://unpkg.com/swagger-ui-dist@5.18.2/swagger-ui.css"
        integrity="sha384-rcbEi6xgdPk0iWkAQzT2F3FeBJXdG+ydrawGlfHAFIZG7wU6aKbQaRewysYpmrlW"
        crossorigin="anonymous"
    >

    <style>
        html {
            box-sizing: border-box;
            overflow-y: scroll;
        }
        *, *:before, *:after {
            box-sizing: inherit;
        }
        body {
            margin: 0;
            background: #fafafa;
        }
        .swagger-ui .topbar {
            background-color: #0f4c5c;
        }
        .swagger-ui .topbar .download-url-wrapper {
            display: none;
        }
    </style>
</head>
<body>
<div id="swagger-ui"></div>

<script
    src="https://unpkg.com/swagger-ui-dist@5.18.2/swagger-ui-bundle.js"
    integrity="sha384-NXtFPpN61oWCuN4D42K6Zd5Rt2+uxeIT36R7kpXBuY9tLnZorzrJ4ykpqwJfgjpZ"
    crossorigin="anonymous"
></script>
<script
    src="https://unpkg.com/swagger-ui-dist@5.18.2/swagger-ui-standalone-preset.js"
    integrity="sha384-qr68CD0cvHa88PmVu7e1a58Ego4qvKtcvcLdS2a8Mo5zILI01gyIV9jVwJk7X2NU"
    crossorigin="anonymous"
></script>

<script>
    window.addEventListener('DOMContentLoaded', () => {
        const rendererConfig = @json($config->renderer()->all());

        window.ui = SwaggerUIBundle({
            spec: @json($spec),
            dom_id: '#swagger-ui',
            deepLinking: rendererConfig.deepLinking ?? true,
            displayRequestDuration: rendererConfig.displayRequestDuration ?? true,
            persistAuthorization: rendererConfig.persistAuthorization ?? false,
            tryItOutEnabled: rendererConfig.tryItOutEnabled ?? false,
            filter: rendererConfig.filter ?? true,
            docExpansion: rendererConfig.docExpansion ?? 'list',
            presets: [
                SwaggerUIBundle.presets.apis,
                SwaggerUIStandalonePreset,
            ],
            layout: 'StandaloneLayout',
            requestInterceptor: (req) => {
                req.headers = req.headers || {};
                if (!req.headers['Accept'] && !req.headers['accept']) {
                    req.headers['Accept'] = 'application/json';
                }
                return req;
            },
        });
    });
</script>
</body>
</html>
