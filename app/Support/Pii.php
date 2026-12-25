<?php

namespace App\Support;

/** شماره‌ی تلفن، کدِ ملی، شماره‌ی کارت و ایمیل در متنِ گفت‌وگو — پیش از رفتن به هوش مصنوعی پنهان می‌شود. */
class Pii
{
    private const D = '[0-9۰-۹٠-٩]';

    /**
     * جای هر مورد یک نشانه می‌گذارد. $map نشانه => متنِ اصلی است تا در جواب برگردد.
     *
     * @param array<string,string> $map
     */
    public static function hide(string $text, array &$map): string
    {
        $put = function (string $label, string $raw) use (&$map) {
            $token = array_search($raw, $map, true);
            if ($token === false) {
                $token = "[{$label}-" . (count($map) + 1) . ']';
                $map[$token] = $raw;
            }

            return $token;
        };
        $d = self::D;
        $text = preg_replace_callback('/[\w.+-]+@[\w-]+\.[\w.-]+/u', fn ($m) => $put('ایمیل', $m[0]), $text) ?? $text;

        // هر رشته‌ی رقمِ بلند (با فاصله یا خطِ تیره)، بعد تشخیصِ نوعش؛ عددِ درسِ ریاضی دست نمی‌خورد
        return preg_replace_callback("/(?<!{$d})\+?{$d}(?:[ \-]?{$d}){9,17}(?!{$d})/u", function ($m) use ($put) {
            $n = preg_replace('/\D/', '', FaText::digits($m[0]));

            return match (true) {
                (bool) preg_match('/^(0|98|0098)9\d{9}$/', $n), (bool) preg_match('/^0[1-8]\d{9}$/', $n) => $put('شماره', $m[0]),
                strlen($n) === 10 && self::isNationalId($n) => $put('کد', $m[0]),
                strlen($n) === 16 && self::isCard($n) => $put('کارت', $m[0]),
                default => $m[0],
            };
        }, $text) ?? $text;
    }

    public static function found(string $text): bool
    {
        $map = [];
        self::hide($text, $map);

        return $map !== [];
    }

    private static function isNationalId(string $n): bool
    {
        if (preg_match('/^(\d)\1{9}$/', $n) || $n === '1234567890' || $n === '0123456789') {
            return false;
        }
        $s = 0;
        for ($i = 0; $i < 9; $i++) {
            $s += (int) $n[$i] * (10 - $i);
        }
        $r = $s % 11;

        return (int) $n[9] === ($r < 2 ? $r : 11 - $r);
    }

    private static function isCard(string $n): bool
    {
        $s = 0;
        for ($i = 0; $i < 16; $i++) {
            $v = (int) $n[$i] * ($i % 2 === 0 ? 2 : 1);
            $s += $v > 9 ? $v - 9 : $v;
        }

        return $s > 0 && $s % 10 === 0;
    }
}
