{{--
    فونت‌های سایت، همه از سرورِ خودمان.

    مهم: مرورگر برای هر وزن فقط فایل‌هایی را با هم ترکیب می‌کند که font-weightِ «دقیقاً یکسان» دارند.
    (از ۱۲۷ تا ۱۳۲ فایلِ اصلی 100 900 بود و فایلِ نویسه‌های کم‌کاربرد 700 900؛ نتیجه: همه‌ی متن‌های
    بولد با فونتِ خودِ دستگاه دیده می‌شد.) پس هر گروه پایین یک بازه‌ی وزنیِ واحد دارد.

    • Starmah: فونتِ رابطِ سایت. متن (تا ۷۰۰) وزیرمتن؛ تیتر، منو، دکمه و عددِ درشت (۸۰۰ به بالا) بالوی گرد.
    • Vazirmatn: برای چاپ، شکل‌ها و تخته. • Baloo Bhaijaan 2: وقتی صریحاً خواسته شود.
--}}
@php
    $common = 'U+0020-007E,U+00A0-00BE,U+00D7,U+00F7,U+0600-0655,U+0660-0671,U+0679,U+067E,U+0686,U+0688,U+0691,U+0698,U+06A9,U+06AF,U+06BA,U+06BE,U+06C0-06C3,U+06CC,U+06D2-06D5,U+06F0-06F9,U+200B-200F,U+2010-203A,U+2190-2193,U+2212,U+2260,U+2264-2265,U+2715,U+FDFC,U+FEFB-FEFC';
    $rare = 'U+0656-065F,U+0674,U+067C,U+0681-0685,U+0689-0690,U+0692-0697,U+0699-06A8,U+06AA-06AE,U+06B0-06B9,U+06BB-06BD,U+06C4-06CB,U+06CD-06D1,U+FB50-FDFB,U+FE70-FEFA';      // شکل‌های چسبانِ متنِ کپی‌شده از PDF و مانندِ آن؛ فقط هنگامِ نیاز دانلود می‌شوند
    $fa = 'U+0020,U+00A0,U+060C,U+061B,U+061F,U+0621-0655,U+0660-0670,U+067E,U+0686,U+0698,U+06A9,U+06AF,U+06C0-06C3,U+06CC,U+06D5,U+06F1-06F9,U+200C-200E';
    // صفرِ بالو یک نقطه‌ی ریز است («۱۱۰» مثلِ «۱۱-» دیده می‌شد)؛ پس U+06F0 از وزیرمتن می‌آید
    $en = 'U+0021-007E,U+00AB,U+00B7,U+00BB,U+00D7,U+2013-2014,U+2018-201D,U+2026';
    $faces = [];
    foreach (['Vazirmatn' => ['100 600', '700 900'], 'Starmah' => ['100 600', '700', '800 900']] as $family => $weights) {
        foreach ($weights as $w) {
            $faces[] = [$family, $w === '100 600' ? 'Vazirmatn-Regular' : 'Vazirmatn-Bold', $w, $rare];
            $faces[] = [$family, 'Vazirmatn-Variable', $w, $common];
        }
    }
    // آخرین تعریف برنده است: در ۸۰۰ به بالا حروف و عددها از بالو، نشانه‌های دیگر از وزیرمتن
    array_push($faces, ['Starmah', 'Baloo-fa', '800 900', $fa], ['Starmah', 'Baloo-en', '800 900', $en],
        ['Baloo Bhaijaan 2', 'Baloo-fa', '500 800', $fa], ['Baloo Bhaijaan 2', 'Baloo-en', '500 800', $en]);
@endphp
<style>
@foreach ($faces as [$family, $file, $weight, $range])
@@font-face{font-family:'{!! $family !!}';src:url({!! \App\Support\Fonts::url($file) !!}) format('woff2');font-weight:{!! $weight !!};font-display:swap;unicode-range:{!! $range !!}}
@endforeach
</style>
