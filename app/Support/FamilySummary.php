<?php

namespace App\Support;

use App\Models\User;
use App\Services\WeeklyReportService;

/**
 * بالای بخشِ والدین: سه جمله‌ی ساده به‌جای نمودار — چه کرد، کجا خوب است، امشب چه کنیم.
 * بدونِ رتبه، درصد و مقایسه با بچه‌های دیگر؛ جزئیات پایینِ صفحه با یک دکمه باز می‌شود.
 */
class FamilySummary
{
    /** @return array{lines:array<int,array{icon:string,text:string}>,activity:?array} */
    public static function for(User $student): array
    {
        $svc = app(WeeklyReportService::class);
        $d = $svc->stats($student, now()->subDays(7), now());
        $name = trim(explode(' ', trim($student->name))[0]) ?: $student->name;
        $fa = fn ($n) => Jalali::fa((string) $n);

        $labels = ['missions' => 'مأموریت', 'games' => 'بازی', 'exams' => 'آزمون', 'worksheets' => 'کاربرگ', 'audio' => 'املا یا روخوانی', 'reviews' => 'یادآوری', 'contests' => 'مسابقه'];
        $parts = collect($d['acts'])->filter()->sortDesc()->take(3)->map(fn ($n, $k) => $fa($n) . ' ' . $labels[$k])->values()->all();
        $did = $parts
            ? "{$name} در این هفت روز " . self::join($parts) . ' انجام داد. آفرین به تلاشش!'
            : "{$name} در این هفت روز کاری در سایت ثبت نکرده است. ده دقیقه‌ی کوتاه با هم شروعِ خوبی است.";

        $good = match (true) {
            (bool) $d['strong'] => "در «{$d['strong']['label']}» خوب پیش می‌رود؛ از او بخواهید یک نمونه برایتان توضیح بدهد.",
            $d['discipline']['pos'] > 0 => 'معلمش این هفته ' . $fa($d['discipline']['pos']) . ' بار تشویقش کرده است.',
            $d['xp'] > $d['prev_xp'] && $d['prev_xp'] > 0 => 'این هفته از هفته‌ی قبل فعال‌تر بوده است.',
            default => 'به تلاشش توجه کنید، نه فقط به نتیجه؛ همین دلگرمش می‌کند.',
        };

        $activity = WeeklyReportService::activity($d, $student->id + (int) now()->format('z'));
        $next = $d['weak']
            ? "برای «{$d['weak']['label']}» کمی تمرین لازم دارد. امشب ده دقیقه بازیِ «{$activity['title']}» کافی است."
            : "امشب ده دقیقه با هم بازیِ «{$activity['title']}» را انجام بدهید.";

        return [
            'lines' => [['icon' => '✅', 'text' => $did], ['icon' => '🌟', 'text' => $good], ['icon' => '🏠', 'text' => $next]],
            'activity' => $activity,
        ];
    }

    private static function join(array $p): string
    {
        $last = array_pop($p);

        return $p ? implode('، ', $p) . ' و ' . $last : $last;
    }
}
