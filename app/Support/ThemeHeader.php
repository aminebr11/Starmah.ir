<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * عکسِ سربرگِ تیم: ادمین گاهی عکسِ چندمگابایتی می‌گذارد و هر بچه همان را در پیشخوان دانلود می‌کرد.
 * یک نسخه‌ی کوچک (WebP، حداکثر ۱۲۰۰ پیکسل) کنارِ عکسِ اصلی ساخته و همان فرستاده می‌شود؛ عکسِ اصلی می‌ماند.
 */
class ThemeHeader
{
    private const WIDTH = 1200;

    public static function url(?string $path): ?string
    {
        if (! $path) {
            return null;
        }
        $path = ltrim($path, '/');

        return '/' . (rescue(fn () => self::small($path), null, false) ?: $path);
    }

    private static function small(string $path): ?string
    {
        $src = public_path($path);
        $small = preg_replace('/\.\w+$/', '', $path) . '-w' . self::WIDTH . '.webp';
        if (is_file(public_path($small))) {
            return $small;
        }
        if (! is_file($src) || filesize($src) < 90 * 1024 || str_ends_with(strtolower($path), '.gif')
            || ! function_exists('imagewebp') || Cache::has($skip = 'hdr-skip:' . md5($path))) {
            return null;
        }
        // اگر ساختن نشد (حافظه، قالبِ ناشناخته، پوشه‌ی فقط‌خواندنی) تا فردا دوباره تلاش نمی‌شود
        Cache::put($skip, 1, now()->addDay());
        [$w, $h] = getimagesize($src) ?: [0, 0];
        if ($w < 1 || $w * $h > 24_000_000 || ! ($im = @imagecreatefromstring((string) file_get_contents($src)))) {
            return null;
        }
        imagepalettetotruecolor($im);
        if ($w > self::WIDTH && ($to = imagescale($im, self::WIDTH, (int) round($h * self::WIDTH / $w), IMG_BICUBIC))) {
            $im = $to;
        }
        imagesavealpha($im, true);
        $tmp = public_path($small . '.' . getmypid());
        if (! @imagewebp($im, $tmp, 78) || filesize($tmp) >= filesize($src)) {
            @unlink($tmp);

            return null;
        }
        rename($tmp, public_path($small));

        return $small;
    }
}
