<?php

namespace App\Support;

/**
 * یکسان‌سازیِ نوشتارِ فارسی برای مقایسه و ورودی‌ها: رقم‌های فارسی/عربی، «ي/ك» عربی، نیم‌فاصله و اعراب.
 * «12» و «۱۲»، «كتاب» و «کتاب»، «می‌رود» و «می رود» یکی حساب می‌شوند؛ «آ» و «ا» نه.
 */
class FaText
{
    /** رقم‌های فارسی و عربی → لاتین (بقیه‌ی متن دست نمی‌خورد). */
    public static function digits(string $s): string
    {
        return strtr($s, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
    }

    /** موبایل به شکلِ ۰۹…؛ شماره‌ای که موبایلِ ایران نیست فقط رقم‌هایش لاتین و فاصله‌هایش پاک می‌شود. */
    public static function phone(string $s): string
    {
        $s = preg_replace('/[\s\-()]+/u', '', self::digits(trim($s))) ?? $s;

        return preg_match('/^(?:\+98|0098|98|0)?(9\d{9})$/', $s, $m) ? '0' . $m[1] : $s;
    }

    /** ورودی‌های عددیِ فرم (کدِ ملی، رمزِ والدین، موبایل) با هر صفحه‌کلیدی که تایپ شده باشند. */
    public static function cleanInput(\Illuminate\Http\Request $request, array $numbers, array $phones = []): void
    {
        $out = [];
        foreach ([...$numbers, ...$phones] as $key) {
            $v = $request->input($key);
            if (is_string($v) && $v !== '') {
                $out[$key] = in_array($key, $phones, true) ? self::phone($v) : trim(self::digits($v));
            }
        }
        $request->merge($out);
    }

    /** شکلِ یکدستِ یک پاسخِ کوتاه برای مقایسه. */
    public static function norm(string $s): string
    {
        $s = strtr($s, ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'ة' => 'ه', 'ۀ' => 'ه', "\u{200C}" => ' ', "\u{00A0}" => ' ',
            "\u{200B}" => '', "\u{200D}" => '', "\u{200E}" => '', "\u{200F}" => '', "\u{0640}" => '', "\u{FEFF}" => '', '٫' => '.', '٬' => '', '٪' => '%']);
        $s = preg_replace('/[\x{064B}-\x{065F}\x{0670}]/u', '', self::digits($s)) ?? $s;
        $s = trim(preg_replace('/\s+/u', ' ', mb_strtolower($s)) ?? $s);
        $s = trim(preg_replace('/[.!؟?،؛]+$/u', '', $s) ?? $s);

        // پاسخِ عددی: فاصله‌ی دورِ علامت‌ها («۱ / ۲») مهم نیست، ولی «۳ ۴» با «۳۴» فرق دارد
        return preg_match('/\p{L}/u', $s) ? $s : (preg_replace('/\s*([^\d\s.])\s*/u', '$1', $s) ?? $s);
    }

    /** آیا دو پاسخِ کوتاه یکی‌اند؟ */
    public static function same(mixed $a, mixed $b): bool
    {
        $a = self::norm((string) $a);
        $b = self::norm((string) $b);
        if ($a === '' || $b === '') {
            return false;
        }

        return $a === $b || (is_numeric($a) && is_numeric($b) && abs((float) $a - (float) $b) < 1e-9);
    }
}
