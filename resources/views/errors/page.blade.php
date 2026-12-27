{{--
  The page of an error without the application (App\Support\ErrorPages): no database, no session, no file of the front-end
  build and no request to another file. Its style and its script are in the page, with the nonces of the Content Security Policy.
  WARNING: the storage key of the theme is the one of app.blade.php. The colors are the ones of apps/knowii/src/styles.css
--}}
@php($texts = \App\Support\ErrorPages::texts($status))
@php($tryAgain = \App\Support\ErrorPages::tryAgainAddress(request(), $status))
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,minimum-scale=1,initial-scale=1" />
  <meta name="robots" content="{{ \App\Support\Robots::forFailure() }}" />
  <title>{{ $texts['title'] }} - {{ config('app.name') }}</title>
  <script nonce="{{ csp_nonce('script') }}">
    try {
      var saved = window.localStorage.getItem('knowii-theme');
      if (saved === 'light' || saved === 'dark') {
        document.documentElement.setAttribute('data-theme', saved);
      }
    } catch (e) {
      // Storage not available: the theme of the system
    }
  </script>
  <style nonce="{{ csp_nonce('style') }}">
    :root {
      color-scheme: dark;
      --background: #303843;
      --surface: #3f4957;
      --well: #242a32;
      --text: #ffffff;
      --muted: rgb(255 255 255 / 0.8);
      --border: rgb(255 255 255 / 0.1);
      --button: #e5007d;
      --button-hover: #cc006f;
    }
    @media (prefers-color-scheme: light) {
      :root:not([data-theme='dark']) {
        color-scheme: light;
        --background: #f5f7fa;
        --surface: #ffffff;
        --well: #eef1f5;
        --text: #1a1a2e;
        --muted: rgb(26 26 46 / 0.7);
        --border: rgb(0 0 0 / 0.1);
        --button: #d10070;
        --button-hover: #b3005f;
      }
    }
    :root[data-theme='light'] {
      color-scheme: light;
      --background: #f5f7fa;
      --surface: #ffffff;
      --well: #eef1f5;
      --text: #1a1a2e;
      --muted: rgb(26 26 46 / 0.7);
      --border: rgb(0 0 0 / 0.1);
      --button: #d10070;
      --button-hover: #b3005f;
    }
    * { box-sizing: border-box; margin: 0; }
    body { min-height: 100vh; background: var(--background); color: var(--text); font: 1rem/1.5 'Noto Sans', system-ui, sans-serif; }
    header { padding: 1rem; background: var(--well); border-bottom: 1px solid var(--border); }
    header p { max-width: 46rem; margin: 0 auto; color: var(--text); font-size: 1.25rem; font-weight: 800; }
    main { max-width: 48rem; margin: 1.5rem auto; padding: 0 1rem; outline: none; }
    section { padding: 1.5rem; background: var(--surface); border: 1px solid var(--border); border-radius: 0.75rem; }
    h1 { font-size: 1.5rem; line-height: 1.75rem; font-weight: 800; overflow-wrap: anywhere; }
    p { margin: 1rem 0; color: var(--muted); }
    a { display: inline-flex; align-items: center; min-height: 2.75rem; padding: 0.5rem 1rem; border-radius: 0.5rem; background: var(--button); color: #ffffff; font-weight: 700; text-decoration: none; }
    .ways { display: flex; flex-wrap: wrap; gap: 0.75rem; }
    a.second { background: var(--well); color: var(--text); border: 1px solid var(--border); }
    a:hover { background: var(--button-hover); }
    a.second:hover { background: var(--background); }
    a:focus-visible { outline: 2px solid var(--text); outline-offset: 2px; }
    .skip { position: fixed; top: 0.5rem; left: 0.5rem; transform: translateY(-5rem); }
    .skip:focus { transform: none; }
    @media (forced-colors: active) { a { border: 1px solid; } }
  </style>
</head>
<body>
  <a class="skip" href="#main-content">Skip to content</a>
  <header><p>{{ config('app.name') }}</p></header>
  <main id="main-content" tabindex="-1">
    <section aria-labelledby="error-title">
      <h1 id="error-title">{{ $texts['title'] }}</h1>
      <p>{{ $texts['reason'] }}</p>
      <div class="ways">
        @if ($tryAgain !== null)
          {{-- Empty: the address of this page --}}
          <a href="{{ $tryAgain }}">Try again</a>
        @endif
        <a href="/"@if ($tryAgain !== null) class="second"@endif>Go to the home page</a>
      </div>
    </section>
  </main>
</body>
</html>
