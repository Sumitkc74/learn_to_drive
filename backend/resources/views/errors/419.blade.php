<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ __('This page expired') }} · Learn to Drive</title>
<style>
body{font-family:system-ui,-apple-system,"Segoe UI",sans-serif;margin:0;min-height:100vh;display:grid;place-items:center;background:#f6f7f9;color:#1c2430;padding:1rem;box-sizing:border-box}
.card{background:#fff;border:1px solid #e2e6ec;border-radius:14px;padding:2rem;max-width:26rem;width:100%;text-align:center;box-shadow:0 8px 30px rgba(20,30,50,.08)}
h1{font-size:1.35rem;margin:0 0 .6rem}p{color:#4b5565;line-height:1.55;margin:0 0 1.4rem}
.actions{display:flex;gap:.7rem;justify-content:center;flex-wrap:wrap}
a.btn{display:inline-block;padding:.65rem 1.2rem;border-radius:9px;text-decoration:none;font-weight:600}
.primary{background:#1463d8;color:#fff}.secondary{border:1px solid #c9d2de;color:#1c2430}
</style>
</head>
<body>
<main class="card">
<h1>{{ __('This page expired') }}</h1>
<p>{{ __('Your session timed out or the site was updated while this page was open. Nothing was submitted. Reload the page and try again.') }}</p>
<div class="actions">
<a class="btn primary" href="{{ url()->previous() }}">{{ __('Reload page') }}</a>
<a class="btn secondary" href="{{ route('login') }}">{{ __('Sign in') }}</a>
</div>
</main>
</body>
</html>
