<?php

namespace App\Support;

/**
 * همزادِ resources/js/lib/mathText.js برای برگه‌های چاپی: عبارتِ ریاضیِ وسطِ جمله‌ی فارسی چپ‌به‌راست می‌ماند.
 * بدونِ این، «حاصلِ ۵۲ - ۱۷» روی کاغذ مثلِ «۱۷ - ۵۲» چاپ می‌شود. ساعت («۸:۰۰ - ۹:۰۰») دست نمی‌خورد.
 *
 * فقط هنگامِ نمایش؛ در پایگاه‌داده ذخیره نکنید.
 */
class MathText
{
    private const D = '[0-9۰-۹٠-٩]';

    public static function show(?string $text): string
    {
        $text = (string) $text;
        $d = self::D;
        $blank = '[□…_؟?]+';
        $num = "\\(*[-−]?{$d}+(?:[.,\\/٫٬]{$d}+)*(?:\\/{$blank})?\\)*[٪%]?";
        $term = "(?:{$num}|\\(*(?:{$blank}\\/{$d}+|[□…_]+)\\)*)";   // جای خالی خودش یا صورتِ کسر: «؟/۱۰»

        return preg_replace_callback("/(?<!:){$term}(?:\\s*[-+−–×÷*=<>]\\s*(?:{$term}|[?؟]))+(?!:)/u", function ($m) use ($d, $text) {
            // عددِ چسبیده به «:» (ساعت) با عقب‌گردِ regex نصفه گرفته نشود
            [$s, $at] = [$m[0][0], $m[0][1]];
            if (! preg_match("/{$d}/u", $s) || preg_match("/:{$d}*$/u", substr($text, 0, $at)) || preg_match("/^{$d}*:/u", substr($text, $at + strlen($s)))) {
                return $s;
            }

            $s = mb_strlen($s) < 26 ? str_replace(' ', "\u{00A0}", $s) : $s;

            // «؟» حرفِ راست‌به‌چپ است و «؟/۱۰» را وارونه نشان می‌دهد؛ برای آن جهت را اجباری می‌کنیم
            return "\u{2066}" . (str_contains($s, '؟') ? "\u{202D}{$s}\u{202C}" : $s) . "\u{2069}";
        }, $text, -1, $n, PREG_OFFSET_CAPTURE) ?? $text;
    }
}
