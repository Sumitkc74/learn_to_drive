<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>{{ __('Page not found') }} · Learn to Drive</title>
<style>
body{font-family:system-ui,-apple-system,"Segoe UI",sans-serif;margin:0;min-height:100vh;display:grid;place-items:center;background:#f6f7f9;color:#1c2430;padding:1rem;box-sizing:border-box}
.card{background:#fff;border:1px solid #e2e6ec;border-radius:14px;padding:2rem;max-width:26rem;width:100%;text-align:center;box-shadow:0 8px 30px rgba(20,30,50,.08)}
h1{font-size:1.35rem;margin:0 0 .6rem}p{color:#4b5565;line-height:1.55;margin:0 0 1.4rem}
a.btn{display:inline-block;padding:.65rem 1.2rem;border-radius:9px;text-decoration:none;font-weight:600;background:#1463d8;color:#fff}
a:focus-visible{outline:3px solid #a38b00;outline-offset:3px}
</style>
</head>
<body>
<main class="card">
<h1>{{ __('Page not found') }}</h1>
<p>{{ __('The page you are looking for could not be found. It may have moved.') }}</p>
<a class="btn" href="{{ route('learn.home') }}">{{ __('Go to the home page') }}</a>
</main>
</body>
</html>
