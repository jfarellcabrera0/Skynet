<!doctype html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $title }} · Skynet</title>
    <style>
        body { font-family: system-ui, sans-serif; margin: 0; padding: 32px 20px; background: #f6f7fb; color: #1b1d24; }
        main { max-width: 420px; margin: 0 auto; }
        h1 { font-size: 1.4rem; margin: 0 0 12px; }
        p { line-height: 1.5; }
        @media (prefers-color-scheme: dark) { body { background: #121318; color: #e4e5ec; } }
    </style>
</head>
<body>
<main>
    <h1>{{ $title }}</h1>
    <p>{{ $message }}</p>
</main>
</body>
</html>
