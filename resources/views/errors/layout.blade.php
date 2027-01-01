@php
    // Errors can happen before the store's language is known, so follow the browser.
    $lang = request()->getPreferredLanguage(['en', 'ar', 'fr']) ?? 'en';
    $text = fn (string $section, string $default) => __(trim($__env->yieldContent($section, $default)), [], $lang);
@endphp
<!DOCTYPE html>
<html lang="{{ $lang }}" dir="{{ $lang === 'ar' ? 'rtl' : 'ltr' }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{{ $text('heading', 'Something went wrong') }} - Simbazu</title>
        <style>
            * { box-sizing: border-box; }
            body { margin: 0; background: #fff; color: #0a0a0a; font-family: "IBM Plex Sans Arabic", system-ui, -apple-system, "Segoe UI", Tahoma, sans-serif; }
            main { min-height: 100vh; max-width: 720px; margin: 0 auto; padding: 48px 24px; display: flex; flex-direction: column; justify-content: center; }
            .code { margin: 0; font-size: clamp(5rem, 24vw, 10rem); font-weight: 700; line-height: 1; }
            h1 { margin: 24px 0 0; padding-top: 24px; border-top: 2px solid #0a0a0a; font-size: clamp(1.5rem, 5vw, 2.25rem); line-height: 1.3; }
            p { margin: 12px 0 0; color: #5f6368; font-size: 1rem; line-height: 1.7; }
            nav { display: flex; flex-wrap: wrap; gap: 12px; margin-top: 28px; }
            a { display: inline-flex; align-items: center; min-height: 48px; padding: 0 20px; border: 1px solid #0a0a0a; border-radius: 4px; color: #0a0a0a; font-weight: 700; text-decoration: none; }
            a.primary { background: #ff4f00; border-color: #ff4f00; }
            a:focus-visible { outline: 3px solid #0a0a0a; outline-offset: 3px; }
        </style>
    </head>
    <body>
        <main>
            <div class="code">@yield('code', '500')</div>
            <h1>{{ $text('heading', 'Something went wrong') }}</h1>
            <p>{{ $text('message', 'We could not complete that request.') }}</p>
            <nav>
                <a class="primary" href="/">{{ __('Back to home', [], $lang) }}</a>
                <a href="/support">{{ __('Contact support', [], $lang) }}</a>
            </nav>
        </main>
    </body>
</html>
