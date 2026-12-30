<?php

namespace App\Support;

/**
 * نشانیِ فونت‌های سایت.
 * فایل‌ها داخلِ build هستند (نامِ هَش‌دار، همراهِ هر نسخه)؛ اگر build قدیمی بود، نسخه‌ی public/fonts به کار می‌رود.
 */
class Fonts
{
    private const OLD = [
        'Vazirmatn-Variable' => 'vazirmatn', 'Vazirmatn-Regular' => 'vazirmatn', 'Vazirmatn-Bold' => 'vazirmatn',
        'Baloo-fa' => 'baloo', 'Baloo-en' => 'baloo',
    ];

    private static ?array $manifest = null;

    public static function url(string $name): string
    {
        if (self::$manifest === null) {
            $path = public_path('build/manifest.json');
            self::$manifest = is_file($path) ? (json_decode((string) file_get_contents($path), true) ?: []) : [];
        }
        $file = self::$manifest["resources/fonts/{$name}.woff2"]['file'] ?? null;

        return $file ? "/build/{$file}" : '/fonts/' . self::OLD[$name] . "/{$name}.woff2";
    }
}
