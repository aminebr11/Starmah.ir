<!DOCTYPE html>
@php $ui = \App\Support\Ui::current(); @endphp
<html lang="fa" dir="rtl" data-ui="{{ $ui }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
        <meta name="theme-color" content="{{ $ui === 'clay' ? '#eaf0ff' : '#0b1224' }}">

        <title inertia>{{ config('app.name', 'ستاره ماه') }}</title>

        {{-- آیکونِ برند. نسخه‌ی SVG قبلی حذف شد چون مرورگرها آن را به PNG
             ترجیح می‌دهند و طرحِ قدیمی را نشان می‌دادند. --}}
        <link rel="icon" href="/favicon.ico?v=4" sizes="any">
        <link rel="icon" type="image/png" sizes="32x32" href="/brand/icon-32.png?v=4">
        <link rel="icon" type="image/png" sizes="192x192" href="/brand/icon-192.png?v=4">
        <link rel="apple-touch-icon" sizes="180x180" href="/brand/icon-180.png?v=4">
        <link rel="manifest" href="/manifest.webmanifest?v=4">

        {{-- نصب روی آیفون: iOS از manifest برای حالتِ اپ استفاده نمی‌کند
             و به این متاتگ‌ها نیاز دارد («افزودن به صفحه‌ی اصلی» در سافاری). --}}
        <meta name="apple-mobile-web-app-capable" content="yes">
        {{-- «خمیرماه»: نوارِ وضعیتِ معمولی (نه شیشه‌ایِ روی صفحه) تا دکمه‌های بالا زیرش نروند --}}
        <meta name="apple-mobile-web-app-status-bar-style" content="{{ $ui === 'clay' ? 'default' : 'black-translucent' }}">
        <meta name="apple-mobile-web-app-title" content="ستاره ماه">
        <meta name="mobile-web-app-capable" content="yes">
        <meta name="application-name" content="ستاره ماه">

        {{-- فونت‌ها از خودِ سرورِ سایت. وزیرمتن حالا یک فایلِ متغیر است (همه‌ی وزن‌ها در ۶۵ کیلوبایت،
             به‌جای شش فایلِ ۵۰ کیلوبایتی) و تعریفش همین‌جاست تا یک درخواستِ مسدودکننده کمتر شود.
             هر دو در هر دو پوسته لازم‌اند: وزیرمتن برای متن، بالو برای منو و تیتر. --}}
        <link rel="preload" href="{{ \App\Support\Fonts::url('Vazirmatn-Variable') }}" as="font" type="font/woff2" crossorigin>
        <link rel="preload" href="{{ \App\Support\Fonts::url('Baloo-fa') }}" as="font" type="font/woff2" crossorigin>
        @include('partials.fonts')

        {{-- پیش‌بارگذاریِ تکه‌های صفحه‌ی ورود/ثبت‌نام — فقط روی صفحه‌ی اول.
             روی موبایل، نخستین کلیکِ «ورود» باید منتظرِ دانلودِ تکه‌ی آن صفحه
             می‌ماند؛ حالا همان تکه‌ها در پس‌زمینه و با اولویتِ پایین گرفته
             می‌شوند، پس رفتن به صفحه‌ی ورود تقریباً آنی است. حجمِ هر تکه
             کم است و فقط روی صفحه‌ی اول انجام می‌شود. --}}
        @if (($page['component'] ?? '') === 'Welcome')
            @php
                $warmFiles = [];
                $manifestFile = public_path('build/manifest.json');
                if (is_file($manifestFile)) {
                    $manifest = json_decode(file_get_contents($manifestFile), true) ?: [];
                    foreach ([
                        'resources/js/Pages/Auth/Login.jsx',
                        'resources/js/Pages/Auth/RegisterChoice.jsx',
                        'resources/js/Pages/Auth/RegisterStudent.jsx',
                        'resources/js/Pages/Auth/RegisterSchool.jsx',
                    ] as $entry) {
                        if (! empty($manifest[$entry]['file'])) {
                            $warmFiles[] = '/build/' . $manifest[$entry]['file'];
                        }
                    }
                }
            @endphp
            @foreach ($warmFiles as $warmFile)
                <link rel="modulepreload" href="{{ $warmFile }}">
            @endforeach
        @endif

        <!-- Scripts -->
        @routes
        @viteReactRefresh
        @vite(['resources/js/app.jsx', "resources/js/Pages/{$page['component']}.jsx"])
        @inertiaHead
    </head>
    <body class="antialiased" style="font-family:'Starmah','Vazirmatn',system-ui,sans-serif">
        @inertia
    </body>
</html>
