<?php

namespace App\Services;

use App\Models\User;
use App\Services\Bot\BotData;
use App\Support\AiConfig;
use App\Support\AiTools;
use App\Support\MahooAbilities;
use Illuminate\Support\Facades\Cache;

/**
 * 🧠 مغزِ ماهو در سایت: هوش مصنوعی به‌جای حدس زدن، «ابزار» صدا می‌زند.
 *
 * ابزارِ خواندنی = داده‌ی واقعیِ همان نقش (BotData و MahooDesk). ابزارِ کار = همان کارهای MahooActions؛
 * خودِ مدل هیچ‌وقت چیزی ثبت نمی‌کند، فقط کارتِ تأیید می‌سازد و کاربر دکمه را می‌زند.
 */
class MahooBrain
{
    private const ROUNDS = 4;

    private const DO = 'do_';

    public function __construct(private MahooDesk $desk, private MahooActions $actions) {}

    /** سرویسی که قبلاً ابزار را رد کرده، تا چند ساعت دوباره امتحان نمی‌شود. */
    public static function usable(): bool
    {
        $p = AiConfig::provider();

        return $p !== 'off' && AiConfig::key($p) && ! Cache::has(self::offKey());
    }

    public static function markUnsupported(): void
    {
        Cache::put(self::offKey(), true, now()->addHours(6));
    }

    private static function offKey(): string
    {
        return 'mahoo-tools-off:' . md5(AiConfig::provider() . '|' . AiConfig::model());
    }

    /** @return array<string,array{0:string,1:array}> */
    public function tools(User $u): array
    {
        $str = ['type' => 'string'];
        $int = ['type' => 'integer'];
        $names = ['type' => 'array', 'items' => $str];
        $day = ['day' => ['type' => 'string', 'enum' => ['today', 'tomorrow', 'after_tomorrow']]];
        $role = MahooAbilities::roleOf($u);

        $read = match ($role) {
            'teacher' => BotData::tools() + ['needs_attention' => ['کلاس‌های خودم که افت کرده‌اند، با پیشنهاد', []]],
            'school_admin' => array_intersect_key(BotData::tools(), array_flip(['list_students', 'attendance', 'gradebook', 'student_profile', 'points', 'discipline_records', 'messages', 'schedule']))
                + ['needs_attention' => ['هشدارِ زودهنگام: کلاس‌هایی که افت کرده‌اند، با پیشنهاد', []],
                    'compare_classes' => ['مقایسه‌ی کلاس‌ها: فعالیت، پاسخِ درست، نمره، غیبت', []],
                    'teacher_activity' => ['فعالیتِ هفت‌روزه‌ی معلم‌ها و آخرین ورودشان', []]],
            'student' => ['my_today' => ['کارهای مانده‌ی امروزِ من', []],
                'my_mistakes' => ['سؤال‌هایی که باید مرور کنم', []],
                'my_schedule' => ['برنامه‌ی درسیِ یک روز', $day]],
            'parent' => ['child_today' => ['کارهای امروز و خلاصه‌ی هفته‌ی فرزند(ان)', []]],
            'super_admin' => ['platform_overview' => ['تعدادِ کاربرانِ فعال، کاربرِ تازه و اشتراک‌های رو به پایان', []]],
            default => [],
        };

        $do = [
            'navigate' => ['باز کردنِ یکی از بخش‌های سایت', ['target' => $str + ['description' => 'عنوانِ بخش، عینِ راهنمای سایت']]],
            'timer' => ['شروعِ تایمرِ تمرکز', ['minutes' => $int]],
            'practice' => ['پرسیدنِ یک سؤالِ تمرینیِ بی‌نمره از بانکِ معلم', ['subject' => $str + ['description' => 'نامِ درس یا خالی']]],
            'award' => ['دادنِ امتیاز به یک دانش‌آموز', ['student' => $str, 'amount' => $int, 'reason' => $str]],
            'attendance' => ['ثبتِ حضور و غیاب؛ هر کس نامش نیاید حاضر است', ['absent' => $names, 'late' => $names, 'excused' => $names, 'class' => $str, 'date' => $str + ['description' => 'YYYY-MM-DD؛ خالی = امروز']]],
            'mission' => ['ساختِ پیش‌نویسِ مأموریت از بانکِ سؤالِ معلم', ['topic' => $str + ['description' => 'یک مبحث یا درس، مثلاً «کسر»؛ خالی = درسی که بیشتر تمرین می‌خواهد'], 'count' => $int]],
            'parent_note' => ['پیامِ محرمانه به خانواده‌ی یک دانش‌آموز', ['student' => $str, 'text' => $str]],
            'message_teacher' => ['فرستادنِ پیام به معلمِ کلاس', ['text' => $str]],
            'class_notice' => ['پیام به همه‌ی یک کلاس', ['text' => $str, 'classroom' => $str]],
            'school_notice' => ['اطلاعیه‌ی مدرسه', ['text' => $str, 'audience' => ['type' => 'string', 'enum' => ['all', 'teachers', 'students']]]],
            'remedial' => ['آزمونِ جبرانی از اشتباه‌های پرتکرارِ کلاس', []],
        ];
        foreach ($do as $type => $spec) {
            if (MahooAbilities::allowed($u, $type)) {
                $read[self::DO . $type] = $spec;
            }
        }

        return $read;
    }

    /**
     * @param  array<int,array{role:string,content:string}>  $turns  متن‌ها از قبل پوشانده شده‌اند
     * @param  \Closure(string):string  $hide  نام و شماره → نشانه
     * @param  \Closure(string):string  $show  نشانه → نام
     * @return array{reply:string,action?:array,next?:array}|null  null = این سرویس ابزار نمی‌فهمد
     */
    public function think(User $u, string $system, array $turns, \Closure $hide, \Closure $show): ?array
    {
        $p = AiConfig::provider();
        $family = AiConfig::family($p);
        \App\Support\AiUsage::$feature = 'mahoo';
        $tools = AiTools::schemas($family, $this->tools($u));
        $t0 = microtime(true);

        for ($round = 0; $round < self::ROUNDS; $round++) {
            $r = AiTools::call($p, (string) AiConfig::key($p), $system, $turns, $tools, $round === self::ROUNDS - 1 || microtime(true) - $t0 > 35);
            if (! $r['ok']) {
                if ($round === 0 && in_array($r['status'], [400, 404, 422], true)) {
                    return null;
                }
                throw new \RuntimeException('mahoo ai ' . $r['status']);
            }
            if (! $r['calls']) {
                return ['reply' => trim((string) $r['text'])];
            }
            $results = [];
            foreach ($r['calls'] as $c) {
                array_walk_recursive($c['args'], function (&$v) use ($show) {
                    $v = is_string($v) ? $show($v) : $v;
                });
                if (str_starts_with($c['name'], self::DO)) {
                    $res = $this->actions->propose($u, ['type' => substr($c['name'], strlen(self::DO))] + $c['args']);
                    if ($res) {
                        return ['reply' => trim((string) ($res['reply'] ?? $r['text'])) ?: 'باشه!'] + array_intersect_key($res, ['action' => 1, 'next' => 1]);
                    }
                    $out = ['error' => 'این کار برای این کاربر باز نیست'];
                } else {
                    $out = $this->read($u, $c['name'], $c['args']);
                }
                $results[] = ['id' => $c['id'], 'name' => $c['name'], 'content' => $hide(mb_substr(json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}', 0, 8000))];
            }
            AiTools::append($family, $turns, $r, $results);
        }

        return ['reply' => ''];
    }

    private function read(User $u, string $tool, array $a): array
    {
        // فقط ابزارِ همین نقش؛ نامِ ساختگیِ مدل اجرا نمی‌شود
        if (! array_key_exists($tool, $this->tools($u))) {
            return ['error' => 'ابزارِ ناشناخته'];
        }
        try {
            $day = now()->addDays(['tomorrow' => 1, 'after_tomorrow' => 2][$a['day'] ?? ''] ?? 0);

            return match ($tool) {
                'needs_attention' => ['text' => $this->desk->attention($u)],
                'compare_classes' => ['text' => $this->desk->compare($u)],
                'teacher_activity' => ['text' => $this->desk->teachers($u)],
                'my_today' => ['items' => array_column($this->desk->todo($u), 't') ?: 'همه‌ی کارهای امروز انجام شده'],
                'my_mistakes' => ['text' => $this->desk->mistakes($u)],
                'my_schedule' => ['text' => $this->desk->schedule($u, $day)],
                'child_today' => ['text' => $u->children()->take(3)->get()->map(fn ($c) => $this->desk->child($c))->implode("\n\n") ?: 'فرزندی وصل نیست'],
                'platform_overview' => ['text' => $this->desk->platformText()],
                default => $this->desk->staff($u)[1]->run($tool, $a),
            };
        } catch (\Throwable $e) {
            report($e);

            return ['error' => 'خواندنِ داده ناموفق بود'];
        }
    }
}
