<?php

namespace App\Support;

use App\Models\User;
use App\Services\MasteryService;

/**
 * «نقشه‌ی جزیره‌ها»: هر درس یک جزیره که با یادگیری سبزتر می‌شود (۰ تا ۴).
 *
 * فقط داده‌ی خودِ بچه است و هیچ عدد یا مقایسه‌ای با دیگران ندارد. جزیره‌ی تازه (بدونِ
 * فعالیت) «کشف‌نشده» است، نه ضعیف؛ پس با اولین تمرین جوانه می‌زند.
 */
class Islands
{
    public const STAGES = ['کشف‌نشده', 'جوانه زده', 'رو به سبزشدن', 'سرسبز', 'پر از درخت و خانه'];

    private const LOOK = [
        'ریاضی' => ['🔢', '#4f8ff7'], 'علوم' => ['🔬', '#22b8a6'], 'فارسی' => ['📖', '#f0733a'], 'املا' => ['✏️', '#e25c8b'],
        'مطالعات' => ['🌍', '#8b6cf0'], 'اجتماعی' => ['🌍', '#8b6cf0'], 'قرآن' => ['📿', '#2fae62'], 'هدیه' => ['🌸', '#e07ac0'],
        'هنر' => ['🎨', '#f0a530'], 'ورزش' => ['⚽', '#46b04a'], 'نگارش' => ['✍️', '#d9704a'], 'انگلیسی' => ['🔤', '#3aa3d8'], 'زبان' => ['🔤', '#3aa3d8'], 'عربی' => ['🕌', '#5fae7a'], 'تفکر' => ['💡', '#d9a21b'], 'فناوری' => ['💻', '#6b7fd7'],
    ];

    /** @return array<int,array{name:string,icon:string,color:string,stage:int,stage_label:string,hint:string}> */
    public static function for(User $user): array
    {
        return rescue(function () use ($user) {
            $subjects = collect(app(MasteryService::class)->forStudent($user->id)['subjects'] ?? [])
                ->filter(fn ($s) => trim((string) $s['name']) !== '' && ! str_starts_with($s['name'], 'سایر'))->keyBy('name');
            // درس‌های اصلی همیشه روی نقشه‌اند، حتی اگر هنوز فعالیتی نداشته باشند
            foreach (['ریاضی', 'فارسی', 'علوم'] as $core) {
                if (! $subjects->contains(fn ($s, $n) => str_contains($n, $core))) {
                    $subjects[$core] = ['name' => $core, 'mastery' => null, 'n' => 0, 'last' => null];
                }
            }

            return $subjects->sortByDesc(fn ($s) => (string) ($s['last'] ?? ''))->take(6)->values()->map(function ($s) {
                [$icon, $color] = self::look($s['name']);
                $stage = self::stage($s['mastery'], (int) $s['n']);

                return [
                    'name' => $s['name'], 'icon' => $icon, 'color' => $color,
                    'stage' => $stage, 'stage_label' => self::STAGES[$stage],
                    'hint' => match (true) {
                        $stage === 0 => 'با اولین تمرین، این جزیره جوانه می‌زند.',
                        $stage === 4 => 'جزیره‌ات پر از درخت و خانه است! با یادآوری، سبز نگهش دار.',
                        default => 'با هر بازی و مأموریتِ ' . $s['name'] . '، جزیره سبزتر می‌شود.',
                    },
                ];
            })->all();
        }, [], false);
    }

    public static function stage(?int $mastery, int $n): int
    {
        return match (true) {
            $n < 1 => 0,
            $mastery === null, $mastery < 50 => 1,
            $mastery < 70 => 2,
            $mastery < 85 => 3,
            default => 4,
        };
    }

    /** @return array{0:string,1:string} */
    private static function look(string $name): array
    {
        foreach (self::LOOK as $k => $v) {
            if (str_contains($name, $k)) {
                return $v;
            }
        }

        return ['⭐', '#7a8bd6'];
    }
}
