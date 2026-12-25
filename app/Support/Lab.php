<?php

namespace App\Support;

/**
 * آزمایشگاه: پنج ابزارِ دست‌ورزی و چالش‌هایشان.
 *
 * چالش و جوابش این‌جا (سمتِ سرور) ساخته و بررسی می‌شود؛ مرورگر فقط صورتِ
 * چالش و تنظیمِ ابزار (goal) را می‌گیرد و چیزی را که بچه ساخته می‌فرستد.
 */
class Lab
{
    public const TOOLS = [
        'solids' => ['icon' => '🧊', 'name' => 'حجم و گسترده', 'desc' => 'حجم را بچرخان، بازش کن و دوباره بساز', 'subject' => 'ریاضی', 'c' => '#4c6fff'],
        'solar' => ['icon' => '🪐', 'name' => 'منظومه‌ی شمسی', 'desc' => 'سیاره‌ها را دورِ خورشید ببین و بشناس', 'subject' => 'علوم', 'c' => '#7c3aed'],
        'fraction' => ['icon' => '🍕', 'name' => 'کسر', 'desc' => 'پیتزا و نوار را تکه کن و کسر بساز', 'subject' => 'ریاضی', 'c' => '#ef6c33'],
        'numberline' => ['icon' => '🐸', 'name' => 'محورِ اعداد', 'desc' => 'قورباغه را روی عدد بنشان یا بپران', 'subject' => 'ریاضی', 'c' => '#17996b'],
        'placevalue' => ['icon' => '🧱', 'name' => 'ارزشِ مکانی', 'desc' => 'با بلوکِ یکی، ده‌تایی و صدتایی عدد بساز', 'subject' => 'ریاضی', 'c' => '#d4880f'],
    ];

    /** هر حجم: [نام، وجه، یال، رأس] — استوانه و مخروط وجهِ خمیده دارند و شمرده نمی‌شوند. */
    public const SOLIDS = [
        'cube' => ['مکعب', 6, 12, 8],
        'cuboid' => ['مکعب مستطیل', 6, 12, 8],
        'prism' => ['منشورِ سه‌پهلو', 5, 9, 6],
        'pyramid' => ['هرمِ چهارپهلو', 5, 8, 5],
        'cylinder' => ['استوانه', null, null, null],
        'cone' => ['مخروط', null, null, null],
    ];

    /** پرسش‌های منظومه: [متن، سیاره، چرا]. */
    private const SOLAR = [
        ['کدام سیاره به خورشید از همه نزدیک‌تر است؟', 'mercury', 'عُطارد اولین سیاره از سمتِ خورشید است.'],
        ['کدام سیاره از همه بزرگ‌تر است؟', 'jupiter', 'مشتری از همه‌ی سیاره‌های دیگر بزرگ‌تر است.'],
        ['ما روی کدام سیاره زندگی می‌کنیم؟', 'earth', 'خانه‌ی ما زمین است؛ سومین سیاره از خورشید.'],
        ['کدام سیاره به «سیاره‌ی سرخ» معروف است؟', 'mars', 'خاکِ مریخ زنگِ آهن دارد و سرخ دیده می‌شود.'],
        ['کدام سیاره حلقه‌های روشن و معروفی دارد؟', 'saturn', 'حلقه‌های زُحل از تکه‌های یخ و سنگ ساخته شده‌اند.'],
        ['کدام سیاره از خورشید از همه دورتر است؟', 'neptune', 'نپتون هشتمین و دورترین سیاره است.'],
        ['کدام سیاره از همه داغ‌تر است؟', 'venus', 'هوای غلیظِ زهره گرما را نگه می‌دارد؛ برای همین از عطارد هم داغ‌تر است.'],
        ['مدارِ کدام سیاره بینِ زمین و مشتری است؟', 'mars', 'ترتیب: عطارد، زهره، زمین، مریخ، مشتری…'],
        ['کدام سیاره زودتر از همه یک دور گردِ خورشید می‌زند؟', 'mercury', 'عطارد نزدیک‌ترین است و در ۸۸ روز دور می‌زند.'],
        ['کدام سیاره دومین سیاره از سمتِ خورشید است؟', 'venus', 'بعد از عطارد نوبتِ زهره است.'],
        ['کدام سیاره بلافاصله بعد از زُحل می‌آید؟', 'uranus', 'ترتیبِ آخرها: زحل، اورانوس، نپتون.'],
        ['کدام سیاره بلافاصله بعد از مریخ می‌آید؟', 'jupiter', 'بعد از مریخ، غولِ گازی یعنی مشتری است.'],
    ];

    public const PLANETS = ['mercury', 'venus', 'earth', 'mars', 'jupiter', 'saturn', 'uranus', 'neptune'];

    private const PLANET_FA = ['mercury' => 'عُطارد', 'venus' => 'زُهره', 'earth' => 'زمین', 'mars' => 'مریخ',
        'jupiter' => 'مشتری', 'saturn' => 'زُحل', 'uranus' => 'اورانوس', 'neptune' => 'نپتون'];

    public static function gradeNo(?string $grade): int
    {
        foreach (['ششم' => 6, 'پنجم' => 5, 'چهارم' => 4, 'سوم' => 3, 'دوم' => 2, 'اول' => 1] as $w => $n) {
            if (str_contains((string) $grade, $w)) {
                return $n;
            }
        }

        return 3;
    }

    /** @return array{prompt:string,goal:array,answer:mixed,hint:string,why:string} */
    public static function challenge(string $tool, int $grade, ?string $avoid = null): array
    {
        $c = self::make($tool, $grade);
        for ($i = 0; $i < 6 && $c['prompt'] === $avoid; $i++) {
            $c = self::make($tool, $grade);
        }

        return $c;
    }

    private static function make(string $tool, int $grade): array
    {
        return match ($tool) {
            'solids' => self::solids($grade),
            'solar' => self::solar(),
            'fraction' => self::fraction($grade),
            'numberline' => self::numberline($grade),
            'placevalue' => self::placevalue($grade),
        };
    }

    private static function fa($n): string
    {
        return Jalali::fa((string) $n);
    }

    private static function solids(int $grade): array
    {
        if ($grade <= 1 || random_int(0, 1)) {
            // گسترده را ببین و بگو کدام حجم می‌شود
            $k = array_rand(self::SOLIDS);
            $others = array_values(array_diff(array_keys(self::SOLIDS), [$k]));
            shuffle($others);
            $keys = array_merge([$k], array_slice($others, 0, 3));
            shuffle($keys);

            return [
                'prompt' => 'اگر این گسترده را تا کنیم، کدام حجم ساخته می‌شود؟',
                'goal' => ['mode' => 'net', 'solid' => $k, 'choices' => array_map(fn ($x) => ['v' => $x, 't' => self::SOLIDS[$x][0]], $keys)],
                'answer' => $k,
                'hint' => 'نوارِ زیرِ شکل را آرام به سمتِ «بسته» بکش و شکل را بچرخان.',
                'why' => 'این گسترده‌ی «' . self::SOLIDS[$k][0] . '» است.',
            ];
        }
        $k = ['cube', 'cuboid', 'prism', 'pyramid'][random_int(0, 3)];
        $p = $grade <= 2 ? 1 : random_int(1, 3);
        $n = self::SOLIDS[$k][$p];
        $word = [1 => 'وجه', 2 => 'یال', 3 => 'رأس (گوشه)'][$p];
        $opts = [$n];
        foreach ([$n + 1, $n - 1, $n + 3, $n + 2, $n - 2] as $o) {
            if (count($opts) < 4 && $o > 2) {
                $opts[] = $o;
            }
        }
        sort($opts);

        return [
            'prompt' => '«' . self::SOLIDS[$k][0] . '» چند ' . $word . ' دارد؟',
            'goal' => ['mode' => 'count', 'solid' => $k, 'what' => [1 => 'faces', 2 => 'edges', 3 => 'corners'][$p],
                'choices' => array_map(fn ($x) => ['v' => $x, 't' => self::fa($x)], $opts)],
            'answer' => $n,
            'hint' => $p === 1 ? 'روی هر وجه بزن تا رنگی و شمرده شود؛ پشتش را هم ببین.' : ($p === 2 ? 'یال همان خطِ لبه است. اول بالایی‌ها، بعد پایینی‌ها، بعد ایستاده‌ها را بشمار.' : 'رأس یعنی گوشه. شکل را بچرخان و گوشه‌های پشت را هم بشمار.'),
            'why' => '«' . self::SOLIDS[$k][0] . '»: ' . self::fa(self::SOLIDS[$k][1]) . ' وجه، ' . self::fa(self::SOLIDS[$k][2]) . ' یال و ' . self::fa(self::SOLIDS[$k][3]) . ' رأس.',
        ];
    }

    private static function solar(): array
    {
        [$t, $k, $why] = self::SOLAR[array_rand(self::SOLAR)];

        return ['prompt' => $t, 'goal' => ['mode' => 'pick'], 'answer' => $k,
            'hint' => 'روی سیاره‌ها بزن و کارتشان را بخوان.', 'why' => $why];
    }

    private static function fraction(int $grade): array
    {
        if ($grade >= 4 && random_int(0, 1)) {
            // کسرِ مساوی با تعدادِ تکه‌ی خواسته‌شده
            [$n, $d] = [[1, 2], [1, 3], [2, 3], [1, 4], [3, 4], [2, 5], [3, 5]][random_int(0, 6)];
            $m = $d >= 5 ? 2 : random_int(2, intdiv(12, $d));

            return [
                'prompt' => 'کسری بساز که با ' . self::fa($n) . '/' . self::fa($d) . ' مساوی باشد، ولی ' . self::fa($d * $m) . ' تکه‌ی مساوی داشته باشد.',
                'goal' => ['mode' => 'make', 'show' => [$n, $d]],
                'answer' => [$n * $m, $d * $m],
                'hint' => 'صورت و مخرج هر دو در یک عدد ضرب می‌شوند. ' . self::fa($d) . ' چند برابر شد تا ' . self::fa($d * $m) . ' شود؟',
                'why' => self::fa($n) . '/' . self::fa($d) . ' = ' . self::fa($n * $m) . '/' . self::fa($d * $m) . '، چون صورت و مخرج هر دو ' . self::fa($m) . ' برابر شده‌اند.',
            ];
        }
        $d = $grade <= 2 ? [2, 3, 4][random_int(0, 2)] : random_int(3, $grade <= 3 ? 8 : 12);
        $n = random_int(1, $d - 1);

        return [
            'prompt' => 'کسرِ ' . self::fa($n) . '/' . self::fa($d) . ' را بساز.',
            'goal' => ['mode' => 'make'],
            'answer' => [$n, $d],
            'hint' => 'عددِ پایین می‌گوید چند تکه‌ی مساوی داریم؛ عددِ بالا می‌گوید چند تکه رنگ شود.',
            'why' => 'شکل را ' . self::fa($d) . ' تکه‌ی مساوی می‌کنیم و ' . self::fa($n) . ' تکه را رنگ می‌زنیم.',
        ];
    }

    /** بازه‌ی محور برای هر پایه: [کمترین، بیشترین، گامِ ریز، گامِ درشت، مقسوم]. عددها صحیح‌اند و برای اعشار بر «مقسوم» تقسیم می‌شوند. */
    public static function lineRange(int $grade): array
    {
        return match (true) {
            $grade <= 1 => [0, 20, 1, 5, 1],
            $grade === 2 => [0, 100, 1, 10, 1],
            $grade === 3 => [0, 1000, 10, 100, 1],
            $grade === 4 => [0, 20, 1, 10, 10],
            $grade === 5 => [0, 30, 1, 10, 10],
            default => [-10, 10, 1, 5, 1],
        };
    }

    public static function lineText(int $v, int $div): string
    {
        $s = $div === 1 ? (string) abs($v) : (string) (abs($v) / $div);

        return ($v < 0 ? 'منفیِ ' : '') . self::fa(str_replace('.', '٫', $s));
    }

    private static function numberline(int $grade): array
    {
        [$min, $max, $minor, $major, $div] = self::lineRange($grade);
        $goal = ['mode' => 'line', 'min' => $min, 'max' => $max, 'minor' => $minor, 'major' => $major, 'div' => $div];
        $t = fn (int $v) => self::lineText($v, $div);
        $cells = intdiv($max - $min, $minor);
        if (random_int(0, 1)) {
            do {
                $v = $min + $minor * random_int(1, $cells - 1);
            } while ($v % $major === 0);

            return ['prompt' => 'قورباغه را روی عددِ ' . $t($v) . ' بنشان.', 'goal' => $goal + ['start' => $min < 0 ? 0 : $min], 'answer' => $v,
                'hint' => 'اول عددِ درشتِ نزدیکش را پیدا کن؛ هر خطِ کوچک یعنی ' . $t($minor) . ' تا.',
                'why' => 'از عددِ درشتِ قبلی، خط‌های کوچک را یکی‌یکی بشمار تا به ' . $t($v) . ' برسی.'];
        }
        $by = $minor * random_int(2, $grade <= 1 ? 4 : 5);
        $k = random_int(2, 4);
        $back = random_int(0, 1) === 1;
        $room = intdiv($max - $min - $by * $k, $minor);
        $low = $min + $minor * random_int(0, max(0, $room));
        $start = $back ? $low + $by * $k : $low;
        $end = $back ? $low : $low + $by * $k;

        return ['prompt' => 'قورباغه روی ' . $t($start) . ' است. ' . self::fa($k) . ' پرشِ ' . $t($by) . 'تایی به ' . ($back ? 'عقب' : 'جلو') . ' می‌رود. کجا می‌رسد؟',
            'goal' => $goal + ['start' => $start, 'jump' => $by], 'answer' => $end,
            'hint' => 'با دکمه‌ی پرش یکی‌یکی بپر و پرش‌ها را بشمار.',
            'why' => self::fa($k) . ' پرشِ ' . $t($by) . 'تایی می‌شود ' . $t($by * $k) . ' تا؛ از ' . $t($start) . ' به ' . $t($end) . ' می‌رسیم.'];
    }

    private static function placevalue(int $grade): array
    {
        $max = $grade <= 1 ? 99 : ($grade === 2 ? 999 : 9999);
        $names = ['یکی', 'ده‌تایی', 'صدتایی', 'هزارتایی'];
        if ($grade >= 2 && random_int(0, 2) === 0) {
            // بسته‌بندی: ده تای کوچک‌تر یک بزرگ‌تر می‌شود
            $o = random_int(11, 18);
            $t = random_int(1, 7);
            $h = random_int(1, 9);
            $n = $h * 100 + $t * 10 + $o;

            return ['prompt' => self::fa($h) . ' صدتایی، ' . self::fa($t) . ' ده‌تایی و ' . self::fa($o) . ' یکی داریم. مرتبش کن تا در هیچ خانه بیشتر از ۹ تا نباشد.',
                'goal' => ['mode' => 'blocks', 'start' => [$o, $t, $h, 0], 'places' => $max > 999 ? 4 : 3], 'answer' => $n,
                'hint' => 'هر ۱۰ یکی را با دکمه‌ی «بسته کن» یک ده‌تایی کن.',
                'why' => self::fa($o) . ' یکی = ۱ ده‌تایی و ' . self::fa($o - 10) . ' یکی؛ پس عدد ' . self::fa($n) . ' می‌شود.'];
        }
        $n = random_int($grade <= 1 ? 11 : ($grade === 2 ? 101 : 1001), $max);
        $parts = [];
        foreach (array_reverse(array_map('intval', str_split(strrev((string) $n))), true) as $i => $d) {
            $parts[] = self::fa($d) . ' ' . $names[$i];
        }

        return ['prompt' => 'عددِ ' . self::fa($n) . ' را با بلوک بساز.',
            'goal' => ['mode' => 'blocks', 'start' => [0, 0, 0, 0], 'places' => strlen((string) $max)], 'answer' => $n,
            'hint' => 'از رقمِ سمتِ راست شروع کن: رقمِ اول یکی‌ها، رقمِ دوم ده‌تایی‌ها.',
            'why' => self::fa($n) . ' = ' . implode('، ', $parts) . '.'];
    }

    /** بررسیِ جواب. @return array{ok:bool,note:?string} */
    public static function check(string $tool, array $c, mixed $given): array
    {
        $a = $c['answer'];
        $note = null;
        if ($tool === 'fraction') {
            $n = (int) ($given['n'] ?? 0);
            $d = (int) ($given['d'] ?? 0);
            $ok = $n === $a[0] && $d === $a[1];
            if (! $ok && $d > 0 && $n * $a[1] === $a[0] * $d) {
                $note = 'اندازه‌اش درست است! فقط تعدادِ تکه‌ها باید ' . self::fa($a[1]) . ' تا باشد.';
            } elseif (! $ok && $d !== $a[1]) {
                $note = 'اول تعدادِ تکه‌ها را ' . self::fa($a[1]) . ' تا کن.';
            }

            return ['ok' => $ok, 'note' => $note];
        }
        if ($tool === 'placevalue') {
            $b = array_map('intval', array_slice(array_values((array) $given), 0, 4)) + [0, 0, 0, 0];
            $sum = $b[0] + $b[1] * 10 + $b[2] * 100 + $b[3] * 1000;
            $tidy = max($b) <= 9 && min($b) >= 0;
            if ($sum === $a && ! $tidy) {
                $note = 'عدد درست است؛ حالا هر ۱۰ تا را بسته کن تا مرتب شود.';
            } elseif ($sum !== $a) {
                $note = 'الان ' . self::fa($sum) . ' ساخته‌ای؛ ' . ($sum < $a ? 'کمتر از' : 'بیشتر از') . ' عددِ خواسته‌شده است.';
            }

            return ['ok' => $sum === $a && $tidy, 'note' => $note];
        }
        if ($tool === 'numberline') {
            $v = is_numeric($given) ? (int) $given : null;

            return ['ok' => $v === $a, 'note' => $v === $a || $v === null ? null : ($v < $a ? 'کمی جلوتر برو.' : 'کمی عقب‌تر برو.')];
        }

        return ['ok' => is_scalar($given) && (string) $given === (string) $a, 'note' => null];
    }

    /** متنِ جوابِ درست برای وقتی که دو فرصت تمام شد. */
    public static function answerText(string $tool, array $c): string
    {
        $a = $c['answer'];

        return match ($tool) {
            'fraction' => self::fa($a[0]) . '/' . self::fa($a[1]),
            'numberline' => self::lineText($a, (int) $c['goal']['div']),
            'solids' => is_string($a) ? self::SOLIDS[$a][0] : self::fa($a),
            'solar' => self::PLANET_FA[$a],
            default => self::fa($a),
        };
    }
}
