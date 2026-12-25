<?php

namespace App\Support;

use App\Models\MissionCompletion;
use App\Models\ReviewCompletion;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * روزهای پیاپیِ تمرین (مأموریت یا مرور).
 *
 * زنجیره با استراحت نمی‌شکند: جمعه همیشه آزاد است، و در هر هفت روز یک روزِ دیگر هم
 * می‌شود تمرین نکرد. فقط روزهایی که تمرین شده شمرده می‌شوند؛ امروز تا تمام نشده غیبت نیست.
 */
class Streak
{
    public static function days(User $user): int
    {
        return self::count(self::dates($user));
    }

    /** بلندترین زنجیره تا امروز — «رکوردِ خودت». */
    public static function best(User $user): int
    {
        $dates = self::dates($user);
        $best = self::count($dates);
        $has = array_flip($dates);
        foreach ($dates as $d) {
            if (isset($has[Carbon::parse($d)->addDay()->toDateString()])) {
                continue;   // زنجیره‌ای که فردایش هم تمرین شده، در همان فردا شمرده می‌شود
            }
            $best = max($best, self::count(array_values(array_filter($dates, fn ($x) => $x <= $d)), Carbon::parse($d)));
        }

        return $best;
    }

    /** @return array<int,string> روزهای تمرین (Y-m-d) */
    private static function dates(User $user): array
    {
        return MissionCompletion::where('student_id', $user->id)->pluck('play_date')
            ->merge(\App\Services\LearningService::ready() ? ReviewCompletion::where('student_id', $user->id)->pluck('play_date') : collect())
            ->map(fn ($d) => $d->toDateString())->unique()->sort()->values()->all();
    }

    /** @param array<int,string> $dates */
    public static function count(array $dates, ?Carbon $today = null): int
    {
        $done = array_flip($dates);
        $day = ($today ?? now())->copy()->startOfDay();
        $streak = 0;
        $sinceRest = 7;   // روزهای گذشته از آخرین روزِ استراحت
        for ($i = 0; $i < 400; $i++, $day->subDay()) {
            $sinceRest++;
            if (isset($done[$day->toDateString()])) {
                $streak++;
            } elseif ($i > 0 && ! $day->isFriday()) {
                if ($sinceRest < 7) {
                    break;   // دو استراحت در یک هفته
                }
                $sinceRest = 0;
            }
        }

        return $streak;
    }
}
