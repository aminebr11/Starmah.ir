<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\User;
use App\Support\AssistantAccess;
use App\Support\MahooCare;
use App\Support\Roles;
use App\Support\StudentInsight;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * دستیارِ هوشمندِ هر کاربر — راهنمای سایت + دسترسی به داده‌ی همان کاربر.
 * از همان کلید/سرویس‌دهنده‌ی AiContentService استفاده می‌کند؛ بدونِ کلید به یک
 * راهنمای قاعده‌مندِ محلی + خلاصه‌ی واقعیِ داده‌ی کاربر برمی‌گردد (همیشه مفید).
 */
class AssistantService
{
    public function __construct(
        private AiContentService $ai,
        private CrossSubjectService $cross,
        private StudentInsight $insight,
    ) {}

    /** پرونده‌ی تحلیلیِ دانش‌آموز — یک‌بار در هر درخواست ساخته می‌شود. */
    private ?array $cachedProfile = null;
    private ?array $cachedAnalysis = null;

    /**
     * بخش‌هایی از داده که در این درخواست ساخته نشدند.
     *
     * به کاربرِ عادی نشان داده نمی‌شود؛ فقط مدیرِ مدرسه و ادمینِ کل آن را
     * می‌بینند تا بفهمند کدام جدول/مهاجرت روی سرور کم است.
     *
     * @var array<int,string>
     */
    private array $skipped = [];

    /** @return array<int,string> */
    public function skippedParts(): array
    {
        return array_values(array_unique(array_merge($this->skipped, $this->insight->skippedParts())));
    }

    private function student(User $user): array
    {
        if ($this->cachedProfile === null) {
            $this->cachedProfile = $this->insight->profile($user);
            $this->cachedAnalysis = $this->insight->analysis($this->cachedProfile);
        }

        return [$this->cachedProfile, $this->cachedAnalysis];
    }

    /**
     * پاسخِ دستیار.
     *
     * ترتیب: اگر هوش مصنوعی هم تنظیم شده و هم مدرسه اجازه داده → پاسخِ
     * زنده. در هر خطا یا نبودِ کلید → پاسخِ سامانه‌ایِ آماده، که خودش از
     * داده‌ی واقعیِ کاربر ساخته می‌شود و همیشه مفید است.
     *
     * @param array<int,array{role:string,content:string}> $history
     * @param ?string $page  نشانیِ صفحه‌ای که کاربر در آن است (برای «این صفحه چیست؟»)
     * @return array{reply:string,mode:string,action?:array,next?:array}
     */
    public function reply(User $user, array $history, string $message, ?string $page = null): array
    {
        // حرفِ نگران‌کننده (کتک، آزار، ناامیدی، آسیب به خود) پیش از هر چیزِ دیگر: متنِ ثابت، بدونِ شوخی و هوش مصنوعی
        if ($care = MahooCare::reply($user, $message)) {
            return ['reply' => $care, 'mode' => 'care', 'skipped' => []];
        }

        // درخواستِ روشنِ «یک کار انجام بده» (امتیاز، پیام، تایمر، باز کردنِ صفحه…) — فوری و بی‌هزینه
        $actions = app(MahooActions::class);
        try {
            $direct = $actions->understand($user, $message);
        } catch (\Throwable $e) {
            Log::warning('mahoo understand failed: ' . $e->getMessage());
            $direct = null;
        }
        if ($direct) {
            return $direct + ['mode' => 'action', 'skipped' => []];
        }

        // پرسشِ روشن درباره‌ی کارِ روزانه («کی غایب بود؟»، «امروز چه کار کنم؟»): مستقیم از داده، بی‌معطلی
        $desk = app(MahooDesk::class);
        $ready = $this->tryOr(fn () => $desk->answer($user, $message, $page), null, 'میزِ کارِ ماهو');
        if ($ready) {
            return array_filter($ready) + ['mode' => 'data', 'skipped' => $this->skippedParts()];
        }

        try {
            $context = $this->userContext($user, $message);
        } catch (\Throwable $e) {
            Log::warning('assistant context failed: ' . get_class($e) . ' — ' . $e->getMessage()
                . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
            $context = "نام: {$user->name}";
        }

        if ($this->ai->isConfigured() && AssistantAccess::aiAllowed($user)) {
            try {
                $res = $this->askAi($user, $history, $message, $context, $page);
                if ($res && (trim($res['reply']) !== '' || ! empty($res['action']))) {
                    if (empty($res['action'])) {
                        [$res['reply'], $act, $next] = $actions->fromAi($user, $res['reply']);
                        $res += array_filter(['action' => $act, 'next' => $next]);
                    }
                    $res['reply'] .= $this->privacyNote($user, $message);

                    return $res + ['mode' => 'ai', 'skipped' => $this->skippedParts()];
                }
            } catch (\Throwable $e) {
                Log::info('assistant AI unavailable, using templates: ' . $e->getMessage());
            }
        }

        return array_filter([
            'reply'   => $this->localReply($user, $message, $context) . $this->privacyNote($user, $message),
            // بدونِ هوش مصنوعی هم گفت‌وگو به بن‌بست نرسد: یک قدمِ بعدی
            'next'    => $user->isStudent() ? $desk->practiceChip($user) : null,
        ]) + ['mode' => 'local', 'skipped' => $this->skippedParts()];
    }

    /** یک نوبتِ هوش مصنوعی: اول با ابزار (داده و کارِ واقعی)، و اگر سرویس ابزار نفهمد با روشِ ساده. */
    private function askAi(User $user, array $history, string $message, string $context, ?string $page): ?array
    {
        [$hide, $show] = $this->masks($user);
        $at = \App\Support\MahooGuide::at($user, $page);
        $here = $at ? "\nکاربر الان در صفحه‌ی «{$at['label']}» است." : '';
        $turns = $this->turns(array_map(fn ($t) => is_array($t) ? array_map(fn ($v) => is_string($v) ? $hide($v) : $v, $t) : $t, $history), $hide($message));
        $noTools = false;

        if (MahooBrain::usable()) {
            $res = app(MahooBrain::class)->think($user, $hide($this->systemPrompt($user, $context . $here, true)), $turns, $hide, $show);
            if ($res !== null) {
                $res['reply'] = $show($res['reply']);

                return $res;
            }
            $noTools = true;
        }
        $reply = $show($this->llm($hide($this->systemPrompt($user, $context . $here)), $turns));
        if ($noTools && $reply !== '') {
            MahooBrain::markUnsupported();
        }

        return ['reply' => $reply];
    }

    /**
     * «نمای من» برای صفحه‌ی خوش‌آمدِ دستیار: چند عددِ واقعی و کوتاه، فقط
     * از داده‌ای که همین کاربر حقِ دیدنش را دارد (دانش‌آموز: خودش؛ والد:
     * فرزندانش؛ معلم: کلاس‌های خودش؛ مدیر: مدرسه‌ی خودش؛ ادمین: کلِ سامانه).
     *
     * @return array<int,array{icon:string,label:string,value:string}>
     */
    public function snapshot(User $user): array
    {
        $fa = fn ($n) => \App\Support\Jalali::fa((string) $n);
        $tiles = [];
        $tile = function (string $icon, string $label, $value) use (&$tiles, $fa) {
            if ($value !== null && $value !== '') {
                $tiles[] = ['icon' => $icon, 'label' => $label, 'value' => str_replace(',', '٬', $fa($value))];
            }
        };

        if ($user->hasRole(Roles::STUDENT)) {
            $this->tryOr(function () use ($user, $tile) {
                [$p] = $this->student($user);
                $tile('⚡', 'امتیاز', number_format($p['xp']));
                $tile('🎚️', 'سطح', $p['level']);
                $tile('📈', 'این هفته', $p['week_xp']);
                $tile('🎯', 'مأموریتِ امروز', $p['missions']['pending_today'] ?: 'تمام ✓');
            }, null, 'نمای دانش‌آموز');
        } elseif ($user->hasRole(Roles::PARENT)) {
            $this->tryOr(function () use ($user, $tile) {
                $child = $user->children()->first();
                if (! $child) {
                    return;
                }
                $p = $this->insight->profile($child);
                $tile('👧', 'فرزند', $child->name);
                $tile('⚡', 'امتیاز', number_format($p['xp']));
                $tile('📈', 'این هفته', $p['week_xp']);
                if ($p['subjects']['rows']) {
                    $tile('📊', 'میانگینِ درس‌ها', $p['subjects']['overall'] . '٪');
                }
            }, null, 'نمای والد');
        } elseif ($user->hasRole(Roles::TEACHER)) {
            $this->tryOr(function () use ($user, $tile) {
                $ids = User::whereHas('classrooms', fn ($q) => $q->where('teacher_id', $user->id))->pluck('id');
                $tile('🏫', 'کلاس', \App\Models\Classroom::where('teacher_id', $user->id)->count());
                $tile('🎓', 'دانش‌آموز', $ids->count());
                $tile('💬', 'پیامِ تازه‌ی والدین', \App\Models\ParentNote::whereIn('student_id', $ids)
                    ->where('from_parent', true)->whereNull('read_at')->count());
                $tile('📥', 'کاربرگِ ۲ هفته', \App\Models\WorksheetSubmission::whereHas('worksheet', fn ($q) => $q->where('teacher_id', $user->id))
                    ->whereNotNull('file_path')->where('updated_at', '>=', now()->subDays(14))->count());
            }, null, 'نمای معلم');
        } elseif ($user->hasRole(Roles::SCHOOL_ADMIN)) {
            $this->tryOr(function () use ($user, $tile) {
                $tile('🎓', 'دانش‌آموز', User::role(Roles::STUDENT)->where('school_id', $user->school_id)->count());
                $tile('👩‍🏫', 'معلم', User::role(Roles::TEACHER)->where('school_id', $user->school_id)->count());
                $tile('🏫', 'کلاس', \App\Models\Classroom::where('school_id', $user->school_id)->count());
            }, null, 'نمای مدرسه');
        } elseif ($user->hasRole(Roles::SUPER_ADMIN)) {
            $this->tryOr(function () use ($tile) {
                $tile('🏫', 'مدرسه', \App\Models\School::count());
                $tile('🎓', 'دانش‌آموز', User::role(Roles::STUDENT)->count());
                $tile('👩‍🏫', 'معلم', User::role(Roles::TEACHER)->count());
            }, null, 'نمای سامانه');
        }

        return array_slice($tiles, 0, 4);
    }

    /**
     * پاسخِ اضطراری — وقتی حتی ساختِ زمینه هم شکست خورده باشد.
     * هرگز استثنا پرتاب نمی‌کند.
     */
    public function safeReply(User $user, string $message): string
    {
        if ($care = rescue(fn () => MahooCare::reply($user, $message), null, false)) {
            return $care;
        }

        // پله‌ی اول: پاسخِ محلی با زمینه‌ی کامل
        try {
            return $this->localReply($user, $message, $this->userContext($user));
        } catch (\Throwable $e) {
            Log::warning('assistant safeReply(full) failed: ' . get_class($e) . ' — ' . $e->getMessage()
                . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
        }

        // پله‌ی دوم: همان پاسخِ محلی، بدونِ زمینه‌ی داده‌ای
        try {
            return $this->localReply($user, $message, "نام: {$user->name}");
        } catch (\Throwable $e) {
            Log::warning('assistant safeReply(bare) failed: ' . get_class($e) . ' — ' . $e->getMessage()
                . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
        }

        // پله‌ی آخر: راهنمای ثابتِ همان نقش
        return $this->staticGuide($user);
    }

    /**
     * اجرای یک پرس‌وجوی داده با تورِ ایمنی.
     *
     * @template T
     * @param  callable():T  $fn
     * @param  T  $default
     * @return T
     */
    private function tryOr(callable $fn, mixed $default, string $part = 'query'): mixed
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            $this->skipped[] = $part;
            Log::warning("assistant[{$part}] skipped: " . get_class($e) . ' — ' . $e->getMessage()
                . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());

            return $default;
        }
    }

    /** آخرین تورِ ایمنی — متنِ ثابتِ نقش‌محور، بدونِ هیچ پرس‌وجویی. */
    private function staticGuide(User $user): string
    {
        try {
            $role = match (true) {
                $user->hasRole(Roles::TEACHER) => 'teacher',
                $user->hasRole(Roles::SCHOOL_ADMIN) => 'admin',
                $user->hasRole(Roles::SUPER_ADMIN) => 'admin',
                default => 'student',
            };
        } catch (\Throwable) {
            $role = 'student';
        }

        if ($role === 'teacher') {
            return "سلام {$user->name} 👋 من دستیارِ آموزشیِ شما هستم. از این‌جا شروع کنید:\n"
                . "• «مأموریت‌های روزانه» → ساختِ مأموریت برای کلاس\n"
                . "• «گزارش‌ها» → تحلیلِ درس‌به‌درسِ کلاس‌ها\n"
                . "• «مطالب و محتوا» → بارگذاریِ جزوه، پادکست، تکلیف و کاربرگ\n"
                . '• «ارتباط با والدین» و «پیامک به اولیا» → پیام به خانواده‌ها';
        }
        if ($role === 'admin') {
            return "سلام {$user->name} 👋 من تحلیل‌گرِ مدرسه‌ام. از این‌جا شروع کنید:\n"
                . "• «گزارش‌ها» → وضعیتِ کلیِ مدرسه و درس‌هایی که تمرین می‌خواهند\n"
                . "• «معلم‌ها و کلاس‌ها» و «دانش‌آموزان» → مدیریتِ افراد\n"
                . "• «اطلاعیه‌ها» و «سامانه‌ی پیامک» → ارتباط با اولیا\n"
                . '• «گزارش آزمون‌ها» → نتیجه‌ی آزمون‌های مدرسه';
        }

        return "سلام {$user->name} 👋 من دستیارِ ستاره ماه‌ام. این‌ها را می‌توانی از من بپرسی:\n"
            . "• «کارنامه» → همه‌ی نمره‌ها و تحلیلِ درس‌به‌درس\n"
            . "• «مأموریت‌های من» → کارِ امروزت و امتیازش\n"
            . "• «محتوای کلاس» → جزوه، پادکست، ویدیو، تکلیف و کاربرگ\n"
            . 'بپرس «گزارش تحلیلی بده» تا وضعیتت را کامل برایت بنویسم.';
    }

    /**
     * دستورِ سیستمیِ نقش‌محور.
     *
     * سه شخصیتِ متفاوت: برای دانش‌آموز «معلمِ راهنما»، برای معلم
     * «دستیارِ آموزشی» و برای مدیر «تحلیلگرِ مدرسه». پیش از این همه یک
     * دستور می‌گرفتند و پاسخ‌ها برای معلم و مدیر بی‌ربط درمی‌آمد.
     */
    /**
     * نامِ بچه‌ها (و والد و معلمشان) به هوش مصنوعی فرستاده نمی‌شود: پیش از فرستادن با نشانه عوض و در جواب برگردانده می‌شود.
     *
     * @return array{0:\Closure(string):string,1:\Closure(string):string} [پنهان کن، برگردان]
     */
    private function masks(User $user): array
    {
        $map = [];
        if ($user->hasRole(Roles::STUDENT) || $user->hasRole(Roles::PARENT)) {
            $kids = $user->hasRole(Roles::PARENT) ? $user->children()->take(3)->get() : collect([$user]);
            $map[$user->name] = '[کاربر]';
            foreach ($kids->values() as $i => $k) {
                $map[$k->name] = $k->id === $user->id ? '[کاربر]' : '[فرزند' . ($i + 1) . ']';
                foreach ($k->classrooms()->with('teacher:id,name')->get() as $c) {
                    if ($c->teacher) {
                        $map[$c->teacher->name] ??= '[معلم' . (count($map) + 1) . ']';
                    }
                }
            }
        } elseif ($user->hasRole(Roles::TEACHER) || $user->hasRole(Roles::SCHOOL_ADMIN)) {
            // نامِ کاملِ بچه‌ها در جوابِ ابزارها با شماره عوض می‌شود؛ معلم در جواب همان نام را می‌بیند
            foreach ($this->tryOr(fn () => app(MahooDesk::class)->staff($user)[3], [], 'فهرستِ کلاس') as $id => $name) {
                $map[$name] ??= "[شاگرد{$id}]";
            }
        }
        $map = array_filter($map, fn ($k) => mb_strlen(trim((string) $k)) >= 3, ARRAY_FILTER_USE_KEY);
        // شماره‌ی تلفن، کدِ ملی، کارت و ایمیل در پیام و تاریخچه هم به بیرون نمی‌رود
        $secret = [];

        return [
            function (string $s) use ($map, &$secret) {
                return \App\Support\Pii::hide($map ? strtr($s, $map) : $s, $secret);
            },
            function (string $s) use ($map, &$secret) {
                return strtr($s, array_flip($map) + $secret);
            },
        ];
    }

    /** بچه‌ای که شماره یا کدش را نوشته: یادآوریِ کوتاه و مهربان. */
    private function privacyNote(User $user, string $message): string
    {
        return $user->hasRole(Roles::STUDENT) && \App\Support\Pii::found($message)
            ? "\n\n🔒 یک یادآوری: شماره‌ی تلفن، کدِ ملی، نشانی و رمزت را در گفت‌وگو ننویس؛ من هیچ‌وقت لازمشان ندارم."
            : '';
    }

    private function systemPrompt(User $user, string $context, bool $tools = false): string
    {
        $guide = \App\Support\MahooGuide::text($user);

        $persona = match (true) {
            $user->isStudent() => "تو «دستیارِ ستاره ماه» هستی — مثلِ یک معلمِ راهنمای مهربان که کنارِ دانش‌آموز نشسته.\n"
                . "• لحن: صمیمی، تشویقی، ساده و کودکانه (نه بچگانه). هرگز سرزنش نکن.\n"
                . "• وقتی از وضعیتش می‌پرسد: اول یک چیزِ خوبِ واقعی، بعد عددهای دقیق، بعد ۲ تا ۳ کارِ کوچکِ عملی. او را فقط با هفته‌های قبلِ خودش مقایسه کن، نه با بچه‌های دیگر؛ کلمه‌ی «ضعیف» را به کار نبر.\n"
                . "• **سؤالِ درس و تکلیف:** جوابِ آماده نده. اول بپرس تا کجا رفته، بعد یک راهنماییِ کوچک یا مثالِ شبیه بده و بگذار خودش حل کند. اگر جوابش را نوشت، بگو کدام قدم درست بود و قدمِ بعدی چیست. فقط وقتی دو بار تلاش کرد و گیر کرد، راهِ حل را قدم‌به‌قدم توضیح بده. انشا و تمرین را به‌جایش ننویس.\n"
                . '• خلاق باش: برای درسی که تمرین می‌خواهد یک تمرینِ کوچکِ امروز پیشنهاد بده که با همین سایت شدنی باشد.',

            $user->hasRole(Roles::TEACHER) => "تو «دستیارِ آموزشیِ ستاره ماه» برای یک معلم هستی.\n"
                . "• لحن: حرفه‌ای، کوتاه و عمل‌گرا — مثلِ یک همکارِ باتجربه.\n"
                . "• وقتی درباره‌ی کلاس می‌پرسد: درسی را که کلاس در آن تمرین می‌خواهد با عدد بگو و بعد پیشنهادِ مشخص بده\n"
                . "  (چه مأموریتی بسازد، چه سؤالی از بانک بگذارد، چه محتوایی بارگذاری کند).\n"
                . "• خلاق باش: اگر خواست، طرحِ یک مأموریت یا آزمونِ آماده بنویس — عنوان، تعدادِ سؤال،\n"
                . '  سطحِ دشواری و امتیازِ پیشنهادی — طوری که مستقیم قابلِ ساخت باشد.',

            $user->hasRole(Roles::SCHOOL_ADMIN) => "تو «تحلیلگرِ مدرسه» برای مدیرِ یک مدرسه هستی.\n"
                . "• لحن: مدیریتی و موجز. عدد بده، نه توصیفِ کلی.\n"
                . "• درباره‌ی وضعیتِ کلی، درس‌هایی که بیشتر تمرین می‌خواهند، مشارکتِ معلم‌ها و ارتباط با اولیا راهنمایی کن.\n"
                . '• خلاق باش: پیشنهادِ اقدامِ مدیریتی بده (اطلاعیه، پیامک به اولیا، جلسه‌ی گروهِ درسی).',

            $user->hasRole(Roles::PARENT) => "تو «دستیارِ ستاره ماه» برای ولیِّ یک دانش‌آموز هستی.\n"
                . "• لحن: محترمانه، آرام و اطمینان‌بخش؛ «شما» خطاب کن.\n"
                . "• وقتی از وضعیتِ فرزند می‌پرسد: اول یک جمله‌ی کلی، بعد عددهای دقیق از پرونده، بعد ۲ تا ۳ کاری که\n"
                . "  در خانه می‌شود کرد (نه سرزنشِ کودک).\n"
                . '• برای ارتباط با معلم، بخشِ «ارتباط با معلم» را پیشنهاد بده.',

            default => 'تو «دستیارِ ستاره ماه» هستی؛ راهنمای مهربانِ این سامانه‌ی آموزشی.',
        };

        return $persona . "\n\nقواعدِ همیشگی:\n"
            . "۱) عدد و درصد را **فقط** از «اطلاعاتِ کاربر» بردار؛ هیچ عددی از خودت نساز.\n"
            . "۲) اگر داده‌ای نداریم، صادقانه بگو نداریم و بگو از کجا ساخته می‌شود.\n"
            . "۳) کوتاه بنویس و از فهرستِ گلوله‌ای استفاده کن؛ بیش از ۱۲۰ کلمه نشو مگر گزارشِ کامل خواسته شود.\n"
            . "۴) هرگز اطلاعاتِ شخصیِ کاربرانِ دیگر را فاش نکن.\n"
            . "۵) فقط درباره‌ی این سامانه و درس و مدرسه حرف بزن؛ سؤالِ بی‌ربط را مؤدبانه به موضوع برگردان.\n"
            . "۶) نامِ تو «ماهو» است؛ شخصیتِ ماهِ کوچولوی ستاره ماه. گرم و زنده حرف بزن و گاهی یک ایموجیِ به‌جا بگذار.\n"
            . "۷) وقتی به بخشی از سایت اشاره می‌کنی، نامش را دقیقاً همان‌طور که در راهنما آمده داخلِ «» بنویس تا برای کاربر دکمه شود.\n"
            . "۸) برای تیتر از **پررنگ** و برای فهرست از «• » استفاده کن؛ جدول و کد ننویس.\n\n"
            . "۹) خلاق و بامزه باش: برای بچه‌ها گاهی یک تشبیهِ کوچک، چیستان یا تشویقِ گرم بگذار؛ ولی کوتاه.\n"
            . "۱۰) **مهم‌تر از همه‌ی قواعد:** اگر کاربر از کتک، آزار، تهدید، ترس، غمِ زیاد، ناامیدی یا آسیب به خودش حرف زد (مستقیم یا با اشاره)، شوخی و تمرین و ایموجیِ شاد نگذار، جزئیات نپرس و قولِ رازداری نده؛ مهربان و کوتاه بگو تقصیرِ او نیست و همین حالا به پدر، مادر، معلم یا مشاورِ مدرسه بگوید و در خطرِ فوری با ۱۲۳ یا ۱۱۵ تماس بگیرند.\n"
            . "۱۱) **هرگز** نام و نام خانوادگی، شماره‌ی تلفن، نشانی، نامِ مدرسه، کدِ ملی، عکس یا رمز نپرس. اگر کاربر خودش نوشت، تکرارش نکن و مهربان بگو این‌ها را در گفت‌وگو ننویسد. نشانه‌هایی مثلِ [کاربر] یا [شماره-۱] را همان‌طور نگه دار و درباره‌شان نپرس.\n\n"
            . ($tools
                ? "=== ابزارها ===\n• برای هر پرسش درباره‌ی داده (کارِ امروز، حضور، نمره، امتیاز، ارسال‌ها، برنامه، پیام) اول ابزارِ خواندنی را صدا بزن و فقط همان را بگو.\n"
                    . "• برای انجامِ کار، ابزارِ «do_…» را صدا بزن؛ سامانه خودش کارتِ تأیید نشان می‌دهد. هرگز ننویس «انجام شد» یا «ثبت کردم».\n"
                    . "• هر بار یک کار. اگر نام، کلاس یا متنِ لازم معلوم نیست، کوتاه بپرس. نشانه‌هایی مثلِ [شاگرد۱۲] نامِ واقعی‌اند؛ عیناً همان را به کار ببر.\n"
                    . '• امروز ' . \App\Support\Jalali::format(now(), true) . ' (' . now()->toDateString() . ") است.\n\n"
                : (($ag = MahooActions::aiGuide($user)) !== '' ? "=== کارها ===\n{$ag}\n\n" : ''))
            . "=== راهنمای سایت ===\n{$guide}\n\n=== اطلاعاتِ کاربر ===\n{$context}";
    }

    /**
     * خلاصه‌ی واقعیِ داده‌ی کاربر (متناسب با نقش).
     *
     * هر بخش جداگانه محافظت می‌شود: اگر یک جدول/ستون روی سرور نباشد،
     * فقط همان سطر نوشته نمی‌شود و دستیار همچنان پاسخِ درست می‌دهد.
     * پیش از این یک استثنا کلِ دستیار را به پیامِ اضطراری می‌انداخت.
     */
    private function userContext(User $user, ?string $ask = null): string
    {
        // $ask: سؤالِ کاربر — فقط بخش‌هایی از پرونده که به آن ربط دارد فرستاده می‌شود
        $lines = ["نام: {$user->name}", 'نقش: ' . $this->roleLabel($user)];
        $add = function (callable $fn, string $part = 'context') use (&$lines) {
            try {
                $fn();
            } catch (\Throwable $e) {
                $this->skipped[] = $part;
                Log::warning("assistant[{$part}] skipped: " . get_class($e) . ' — ' . $e->getMessage()
                    . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
            }
        };

        if ($user->hasRole(Roles::STUDENT)) {
            // امتیاز، سطح، درس‌ها و مأموریت همیشه؛ نمره، آزمون، غیبت و انضباط فقط اگر پرسیده باشد
            $add(function () use ($user, $ask, &$lines) {
                [$p, $a] = $this->student($user);
                $lines[] = $this->insight->asText($p, $a, $ask);
                $lines[] = 'پیشنهادِ گامِ بعدی: ' . implode(' | ', $a['actions']);
                foreach ($a['weak'] as $w) {
                    $lines[] = "راهکارِ درسی که تمرین می‌خواهد ({$w['subject']}): {$w['tip']}";
                }
            }, 'پرونده‌ی دانش‌آموز');
        } elseif ($user->hasRole(Roles::TEACHER)) {
            $studentIds = collect();
            $add(function () use ($user, &$lines, &$studentIds) {
                $classes = \App\Models\Classroom::where('teacher_id', $user->id)->count();
                $studentIds = User::whereHas('classrooms', fn ($q) => $q->where('teacher_id', $user->id))->pluck('id');
                $lines[] = "تعداد کلاس: {$classes} · تعداد دانش‌آموز: {$studentIds->count()}";
            }, 'کلاس‌ها');

            $add(function () use (&$lines, $studentIds) {
                if ($studentIds->isEmpty()) {
                    return;
                }
                $data = $this->cross->forStudents($studentIds);
                $rows = collect($data['subjects'] ?? [])->filter(fn ($r) => $r['pct'] !== null);
                if ($rows->isNotEmpty()) {
                    $lines[] = 'میانگینِ کلاس‌ها: ' . ($data['overall'] ?? 0) . '٪';
                    $lines[] = 'درس‌هایی که بیشترین تمرین را می‌خواهند: ' . $rows->sortBy('pct')->take(3)
                        ->map(fn ($r) => $r['subject'] . ' ' . $r['pct'] . '٪')->implode('، ');
                }
            }, 'درصدِ درس‌ها');

            // کارهای روی میز — همان چیزهایی که در زنگوله هم می‌آیند
            $add(function () use ($user, &$lines, $studentIds) {
                $pending = \App\Models\ParentNote::whereIn('student_id', $studentIds)
                    ->where('from_parent', true)->whereNull('read_at')->count();
                $subs = \App\Models\WorksheetSubmission::whereHas('worksheet', fn ($q) => $q->where('teacher_id', $user->id))
                    ->whereNotNull('file_path')->where('updated_at', '>=', now()->subDays(14))->count();
                $lines[] = "پیامِ خوانده‌نشده‌ی والدین: {$pending} · کاربرگِ ارسالیِ دو هفته‌ی اخیر: {$subs}";
            }, 'پیام و کاربرگ');
        } elseif ($user->hasRole(Roles::SCHOOL_ADMIN)) {
            // پیش از این مدیر هیچ داده‌ای در زمینه نداشت و دستیار با اینکه
            // «عدد بده» گفته شده بود، عددی برای گفتن نداشت.
            $studentIds = collect();
            $add(function () use ($user, &$lines, &$studentIds) {
                $studentIds = User::role(Roles::STUDENT)->where('school_id', $user->school_id)->pluck('id');
                $teachers = User::role(Roles::TEACHER)->where('school_id', $user->school_id)->count();
                $classes = \App\Models\Classroom::where('school_id', $user->school_id)->count();
                $lines[] = "مدرسه: " . ($user->school?->name ?? '—')
                    . " · دانش‌آموز: {$studentIds->count()} · معلم: {$teachers} · کلاس: {$classes}";
            }, 'آمارِ مدرسه');

            $add(function () use (&$lines, $studentIds) {
                if ($studentIds->isEmpty()) {
                    return;
                }
                $data = $this->cross->forStudents($studentIds);
                $rows = collect($data['subjects'] ?? [])->filter(fn ($r) => $r['pct'] !== null);
                if ($rows->isNotEmpty()) {
                    $lines[] = 'میانگینِ کلِ مدرسه: ' . ($data['overall'] ?? (int) round($rows->avg('pct'))) . '٪';
                    $lines[] = 'درس‌ها (از نیازمندِ تمرین به قوی): ' . $rows->sortBy('pct')->take(6)
                        ->map(fn ($r) => $r['subject'] . ' ' . $r['pct'] . '٪')->implode('، ');
                } else {
                    $lines[] = 'هنوز فعالیتِ نمره‌داری در مدرسه ثبت نشده.';
                }
            }, 'درصدِ درس‌های مدرسه');
        } elseif ($user->hasRole(Roles::PARENT)) {
            // والد درباره‌ی «فرزندش» می‌پرسد؛ پیش از این فقط نامِ فرزند در
            // زمینه بود و دستیار هیچ پاسخِ واقعی‌ای نداشت.
            $add(function () use ($user, $ask, &$lines) {
                $children = $user->children()->get()->take(3);
                if ($children->isEmpty()) {
                    $lines[] = 'هنوز فرزندی به این حساب وصل نشده.';
                    return;
                }
                foreach ($children as $child) {
                    try {
                        $p = $this->insight->profile($child);
                        $a = $this->insight->analysis($p);
                        $lines[] = "── فرزند: {$child->name} ──\n" . mb_substr($this->insight->asText($p, $a, $ask), 0, 1800);
                    } catch (\Throwable $e) {
                        $lines[] = "فرزند: {$child->name}";
                        $this->skipped[] = 'پرونده‌ی فرزند';
                    }
                }
            }, 'فرزندان');
        }

        return implode("\n", $lines);
    }

    /**
     * پاسخِ محلی (بدونِ کلیدِ هوش مصنوعی).
     *
     * این دیگر «متنِ آماده» نیست: برای دانش‌آموز از همان پرونده‌ی تحلیلی
     * جواب می‌سازد، پس رتبه، درصدِ درس‌ها، مأموریتِ مانده و پیشنهادها را
     * حتی بدونِ کلید هم درست می‌دهد.
     */
    private function localReply(User $user, string $message, string $context): string
    {
        $m = mb_strtolower(str_replace(['‌', 'ي', 'ك'], [' ', 'ی', 'ک'], $message));
        $has = fn (array $kw) => collect($kw)->contains(fn ($k) => str_contains($m, $k));
        $fa = fn ($n) => \App\Support\Jalali::fa((string) $n);

        // «از کجا مأموریت بسازم؟» → همان بخش، با لینک
        $page = \App\Support\MahooGuide::mentioned($user, $message);
        if ($page && preg_match('/کجا|چطور|چطوری|چگونه|راهنما|یاد بده|چیه|چیست|به چه درد/u', $m)) {
            return '📍 ' . \App\Support\MahooGuide::link($page) . "\n{$page['desc']}";
        }

        if ($user->hasRole(Roles::STUDENT)) {
            [$p, $a] = $this->tryOr(fn () => $this->student($user), [null, null], 'پرونده‌ی دانش‌آموز');
            if ($p === null) {
                return $this->staticGuide($user);
            }

            // رتبه
            if ($has(['رتبه', 'چندم', 'جایگاه', 'نفر چند'])) {
                // فقط سه نفرِ اول رتبه دارند؛ معیارِ بقیه پیشرفتِ خودشان است
                $in = $p['rank']['in_class'];
                $up = $p['week_xp'] - $p['prev_week_xp'];

                return ($in && $in <= 3 && $p['xp'] > 0
                    ? "🏅 آفرین! الان نفرِ {$fa($in)} کلاسی 🎉\n"
                    : "🏁 من تو را با خودت مقایسه می‌کنم، نه با بقیه:\n")
                    . "• این هفته {$fa($p['week_xp'])} امتیاز گرفتی" . ($up > 0 ? "؛ {$fa($up)} تا بیشتر از هفته‌ی پیش 👏" : " (هفته‌ی پیش {$fa($p['prev_week_xp'])})") . "\n"
                    . "• امتیاز کل: {$fa($p['xp'])} · سطح {$fa($p['level'])} · تا سطحِ بعد {$fa($p['to_next'])} امتیاز\n"
                    . '• مأموریت‌های امروز بهترین راه برای جلو زدن از رکوردِ خودت است.';
            }

            // گزارشِ تحلیلی کامل
            if ($has(['گزارش', 'تحلیل', 'کارنامه', 'وضعیت', 'عملکرد', 'چطورم', 'پیشرفت', 'خلاصه'])) {
                $out = "📊 **گزارشِ تحلیلیِ تو**\n\n" . $a['headline'] . "\n\n" . $this->insight->asText($p, $a);
                $out .= "\n\n🎯 **گامِ بعدی:**\n";
                foreach ($a['actions'] as $x) {
                    $out .= "• {$x}\n";
                }
                if ($a['weak']) {
                    $out .= "\n💡 **درسی که تمرین می‌خواهد:**\n";
                    foreach ($a['weak'] as $w) {
                        $out .= "• {$w['subject']}: {$w['tip']}\n";
                    }
                }
                return trim($out) . "\n\nجزئیاتِ بیشتر را در بخشِ «کارنامه» می‌بینی.";
            }

            // درس‌های ضعیف + راهکار
            if ($has(['ضعیف', 'ضعف', 'پایین', 'تمرین می‌خو', 'تمرین می خو', 'نیازمند تمرین', 'چی بخونم', 'چه بخوانم', 'کدام درس', 'کدوم درس'])) {
                if (! $a['weak']) {
                    return "هیچ درسی زیرِ ۶۰٪ نداری 👏\n" . ($p['subjects']['rows']
                        ? 'درسی که هنوز جا برای رشد دارد: ' . $p['subjects']['rows'][0]['subject'] . ' ' . $fa($p['subjects']['rows'][0]['pct']) . '٪ — همین را کمی بالاتر ببر.'
                        : 'هنوز فعالیتِ نمره‌داری نداری؛ یک آزمونِ هوشمند بزن تا بدانیم تمرینِ بعدی چه باشد.');
                }
                $out = "🌱 درس‌هایی که با کمی تمرین زود رشد می‌کنند:\n";
                foreach ($a['weak'] as $w) {
                    $out .= "• **{$w['subject']}** — {$fa($w['pct'])}٪\n  {$w['tip']}\n";
                }
                return trim($out);
            }

            // چه کار کنم؟
            if ($has(['چه کار', 'چیکار', 'چکار', 'پیشنهاد', 'توصیه', 'برنامه', 'شروع کنم'])) {
                $out = "🎯 پیشنهادِ من برای همین حالا:\n";
                foreach ($a['actions'] as $x) {
                    $out .= "• {$x}\n";
                }
                return trim($out);
            }

            // امتیاز و سطح
            if ($has(['امتیاز', 'سطح', 'لول', 'ستاره', 'نشان', 'xp'])) {
                return "⚡ امتیاز کل: {$fa($p['xp'])} · سطح {$fa($p['level'])}\n"
                    . "• تا سطحِ بعد {$fa($p['to_next'])} امتیاز مانده\n"
                    . "• این هفته {$fa($p['week_xp'])} امتیاز · نشان‌ها: {$fa($p['badges'])}\n"
                    . '• بیشترین امتیازت از: ' . (collect($p['xp_by_type'])->pluck('label')->take(2)->implode('، ') ?: '—');
            }

            // مأموریت‌ها
            if ($has(['مأموریت', 'ماموریت', 'تمرین امروز'])) {
                if ($p['missions']['pending_today'] === 0) {
                    return "همه‌ی مأموریت‌های امروزت را انجام داده‌ای ✅ (در ۳۰ روزِ اخیر {$fa($p['missions']['done_30d'])} مأموریت). فردا دوباره سر بزن تا جعبه‌ی گنج را هم بگیری.";
                }
                return "🎯 امروز {$fa($p['missions']['pending_today'])} مأموریت مانده — "
                    . "{$fa($p['missions']['pending_xp'])} امتیاز:\n• " . implode("\n• ", $p['missions']['pending_titles'])
                    . "\nاز منو برو به «مأموریت‌های من».";
            }

            // نمره‌ها
            if ($has(['نمره', 'نمرات', 'دفتر نمره'])) {
                if (! $p['grades']) {
                    return 'هنوز نمره‌ی کلاسی برایت ثبت نشده. به‌محضِ ثبت، هم اینجا و هم در تبِ «نمرات کلاسی» کارنامه می‌بینی‌اش.';
                }
                $out = "📔 نمره‌های اخیرت:\n";
                foreach (array_slice($p['grades'], 0, 6) as $g) {
                    $out .= "• {$g['title']}: {$g['value']}  ({$g['date']})\n";
                }
                return trim($out) . "\nهمه‌اش در کارنامه → تبِ «نمرات کلاسی».";
            }

            // حضور و غیاب
            if ($has(['غیبت', 'حضور', 'غایب', 'تأخیر', 'تاخیر'])) {
                $at = $p['attendance'];
                if (! $at) {
                    return 'حضور و غیابی ثبت نشده است.';
                }
                return "🗓️ ۳۰ روزِ اخیر: حاضر {$fa($at['present'])} · غایب {$fa($at['absent'])} · تأخیر {$fa($at['late'])} · موجه {$fa($at['excused'])}";
            }
        }

        // ── معلم: تحلیلِ کلاس و پیشنهادِ عملی ─────────────────────────
        if ($user->hasRole(Roles::TEACHER)) {
            // اگر پرس‌وجو شکست بخورد (جدولِ نبوده، مهاجرتِ اجرانشده) باز هم
            // باید راهنماییِ کاربردی بدهیم، نه پیامِ خطا.
            $ids = $this->tryOr(
                fn () => User::whereHas('classrooms', fn ($q) => $q->where('teacher_id', $user->id))->pluck('id'),
                collect(), 'دانش‌آموزانِ کلاس');
            $rows = $ids->isEmpty() ? collect() : $this->tryOr(
                fn () => collect($this->cross->forStudents($ids)['subjects'] ?? [])->filter(fn ($r) => $r['pct'] !== null),
                collect(), 'درصدِ درس‌ها');

            if ($has(['کلاس', 'وضعیت', 'گزارش', 'تحلیل', 'عملکرد', 'ضعیف', 'ضعف'])) {
                if ($rows->isEmpty()) {
                    return 'هنوز فعالیتِ نمره‌داری در کلاس‌هایت ثبت نشده. با یک مأموریت یا آزمونِ کوتاه شروع کن تا معلوم شود کلاس در کدام درس‌ها قوی است و کجا تمرین می‌خواهد.';
                }
                // فقط درس‌هایی که واقعاً زیرِ ۷۰٪ هستند «ضعیف»اند؛ وگرنه
                // درسِ ۱۰۰٪ هم در فهرستِ ضعف می‌نشست و گمراه‌کننده بود.
                $weak = $rows->filter(fn ($r) => $r['pct'] < 70)->sortBy('pct')->take(3);
                $out = '📊 وضعیتِ کلاس‌های تو (' . $fa($ids->count()) . " دانش‌آموز)\n"
                    . '• میانگینِ کل: ' . $fa((int) round($rows->avg('pct'))) . "٪\n";

                if ($weak->isEmpty()) {
                    return $out . '• هیچ درسی زیرِ ۷۰٪ نیست 👏 کلاس وضعیتِ خوبی دارد.'
                        . "\n\n💡 برای بالاتر بردن: یک آزمونِ هوشمند بگذار تا نقاطِ ریزتر هم مشخص شود.";
                }

                $out .= '• درس‌هایی که بیشترین تمرین را می‌خواهند: ' . $weak->map(fn ($r) => $r['subject'] . ' ' . $fa($r['pct']) . '٪')->implode('، ') . "\n\n";
                $first = $weak->first();
                $out .= "💡 پیشنهادِ عملی برای «{$first['subject']}»:\n"
                    . "• یک مأموریتِ ۵ سؤالی از بانکِ سؤالِ همان درس بساز (سطح: آسان، امتیاز ۲۰)\n"
                    . "• یک پادکست یا ویدیوی کوتاه در «مطالب و محتوا» بگذار\n"
                    . '• یک کاربرگ بساز و منتشر کن تا تمرینِ نوشتاری هم داشته باشند';

                return $out;
            }
            if ($has(['مأموریت', 'ماموریت'])) {
                $weak = $rows->filter(fn ($r) => $r['pct'] < 70)->sortBy('pct')->first();
                return "🎯 ساختِ مأموریت: منو → «مأموریت‌های روزانه».\n"
                    . "• نوعش می‌تواند سؤالِ بانک، پادکست، ویدیو، کاربرگ، بازی یا آزمون باشد.\n"
                    . "• دوره‌اش را هم مشخص کن: تکرارِ روزانه، یک بازه‌ی چندروزه، یا فقط یک تاریخِ مشخص.\n"
                    . ($weak ? "• پیشنهادِ من: روی «{$weak['subject']}» ({$fa($weak['pct'])}٪) که بیش از همه تمرین می‌خواهد." : '');
            }
            if ($has(['کاربرگ'])) {
                return "🎨 کاربرگ: منو → «مطالب و محتوا» → تبِ کاربرگ، یا مستقیم «ساخت کاربرگ».\n"
                    . "• دستی، بارگذاریِ فایل، یا با هوش مصنوعی (به‌همراه تصویرِ تم‌دار).\n"
                    . '• هر سؤالی که بسازی خودکار در بانکِ سؤالت هم ذخیره می‌شود.';
            }
            if ($has(['پیامک', 'اس ام اس', 'sms'])) {
                return 'اگر مدیرِ مدرسه به شما دسترسیِ پیامک داده باشد، از منو → «پیامک به اولیا» می‌توانید به دانش‌آموزانِ کلاسِ خودتان و اولیای آن‌ها پیامک بدهید. سهمیه و سابقه‌ی ارسال همان‌جا دیده می‌شود.';
            }
        }

        // ── مدیرِ مدرسه: نمای کلی و اقدامِ مدیریتی ───────────────────
        if ($user->hasRole(Roles::SCHOOL_ADMIN)) {
            if ($has(['گزارش', 'وضعیت', 'تحلیل', 'مدرسه', 'عملکرد', 'ضعیف'])) {
                $ids = $this->tryOr(
                    fn () => User::role(Roles::STUDENT)->where('school_id', $user->school_id)->pluck('id'),
                    collect(), 'دانش‌آموزانِ مدرسه');
                $teachers = $this->tryOr(
                    fn () => User::role(Roles::TEACHER)->where('school_id', $user->school_id)->count(), 0, 'معلم‌ها');
                $rows = $ids->isEmpty() ? collect() : $this->tryOr(
                    fn () => collect($this->cross->forStudents($ids)['subjects'] ?? [])->filter(fn ($r) => $r['pct'] !== null),
                    collect(), 'درصدِ درس‌ها');
                $out = '🏫 نمای کلیِ مدرسه: ' . $fa($ids->count()) . ' دانش‌آموز · ' . $fa($teachers) . " معلم\n";
                if ($rows->isNotEmpty()) {
                    $weak = $rows->filter(fn ($r) => $r['pct'] < 70)->sortBy('pct')->take(3);
                    $out .= '• میانگینِ کل: ' . $fa((int) round($rows->avg('pct'))) . "٪\n"
                        . ($weak->isEmpty()
                            ? "• هیچ درسی زیرِ ۷۰٪ نیست 👏\n\n"
                            : '• درس‌هایی که بیشترین تمرین را می‌خواهند: ' . $weak->map(fn ($r) => $r['subject'] . ' ' . $fa($r['pct']) . '٪')->implode('، ') . "\n\n")
                        . "💡 اقدامِ پیشنهادی:\n"
                        . "• برای درسی که تمرین می‌خواهد، از معلمِ مربوطه بخواهید یک مأموریتِ هفتگی تعریف کند\n"
                        . "• یک اطلاعیه برای اولیا بگذارید (و در صورتِ نیاز پیامک هم بفرستید)\n"
                        . '• گزارشِ آزمون‌ها را در «گزارش آزمون‌ها» ببینید';
                } else {
                    $out .= 'هنوز فعالیتِ نمره‌داری ثبت نشده تا تحلیل بسازیم.';
                }

                return $out;
            }
            if ($has(['پیامک', 'اس ام اس', 'sms'])) {
                return "📩 منو → «سامانه‌ی پیامک». آنجا سه کار می‌کنید:\n"
                    . "• ارسالِ دستی به اولیا، دانش‌آموزان یا معلم‌ها\n"
                    . "• روشن‌کردنِ اعلان‌های خودکار (نمره، غیبت، تکلیف…) به‌صورتِ پیامک\n"
                    . '• دادنِ دسترسی و سهمیه به هر معلم';
            }
            if ($has(['دستیار', 'هوش مصنوعی'])) {
                return 'دسترسیِ دستیار را از «تنظیماتِ مدرسه» کنترل می‌کنید: می‌توانید دستیار را برای معلم‌ها یا دانش‌آموزان ببندید، یا فقط پاسخ‌های آماده‌ی سامانه را فعال بگذارید تا هزینه‌ی هوش مصنوعی مصرف نشود.';
            }
        }

        // ── راهنمای بخش‌ها (همه‌ی نقش‌ها) ──────────────────────────────
        if ($page) {
            return '📍 ' . \App\Support\MahooGuide::link($page) . "\n{$page['desc']}";
        }

        // سؤالِ درس بدونِ هوش مصنوعی: صادقانه بگو و یک راهِ واقعی نشان بده
        if ($user->hasRole(Roles::STUDENT) && preg_match('/چیست|چیه|یعنی چ|چرا|چطور|چگونه|چند|معنی|حل کن|توضیح|[?؟]/u', $m)) {
            return "🌱 جوابِ این سؤال را الان بلد نیستم و نمی‌خواهم حدس بزنم.\n"
                . "• درسش را در [محتوای کلاس](/class-content) دوباره ببین.\n"
                . "• یا از معلمت بپرس: بنویس «به معلم بگو: …» تا برایش بفرستم.\n"
                . '• یا بگو «یک سؤال از من بپرس» تا با هم تمرین کنیم.';
        }

        if ($user->hasRole(Roles::STUDENT)) {
            return "سلام {$user->name} 👋 من دستیارِ ستاره ماه‌ام — مثلِ یک معلمِ راهنما.\n"
                . "می‌توانی از من بپرسی:\n"
                . "• «پیشرفتم چطوره؟»  • «گزارش تحلیلی بده»  • «کدوم درسم تمرین می‌خواد؟»\n"
                . '• «امروز چه کار کنم؟»  • «نمره‌هام چیه؟»  • «چقدر امتیاز دارم؟»';
        }

        return "سلام {$user->name} 👋 من دستیارِ ستاره ماه‌ام. این خلاصه‌ی وضعیتِ توست:\n\n{$context}\n\n"
            . 'درباره‌ی هر بخشِ سایت هم بپرسی راهنمایی می‌کنم.';
    }

    /** فراخوانیِ LLM با system + گفت‌وگو. */
    private function llm(string $system, array $turns): string
    {
        if ($this->ai->provider() === 'openai' && $this->ai->openaiKey()) {
            $res = \App\Support\AiConfig::postChat($this->ai->openaiKey(), [
                'model' => \App\Support\AiConfig::model(),
                'max_tokens' => self::MAX_TOKENS,
                'messages' => array_merge([['role' => 'system', 'content' => $system]], $turns),
            ]);
            if (! $res->successful()) throw new \RuntimeException('openai ' . $res->status());
            return $this->finish((string) data_get($res->json(), 'choices.0.message.content', ''),
                data_get($res->json(), 'choices.0.finish_reason') === 'length');
        }

        $res = Http::withHeaders([
            'x-api-key' => $this->ai->anthropicKey(),
            'anthropic-version' => '2023-06-01',
            'content-type' => 'application/json',
        ])->timeout(40)->post('https://api.anthropic.com/v1/messages', [
            'model' => \App\Support\AiConfig::model('anthropic'),
            'max_tokens' => self::MAX_TOKENS,
            'system' => $system,
            'messages' => $turns,
        ]);
        if (! $res->successful()) throw new \RuntimeException('anthropic ' . $res->status());
        $text = collect(data_get($res->json(), 'content', []))->where('type', 'text')->pluck('text')->implode("\n");
        return $this->finish($text, data_get($res->json(), 'stop_reason') === 'max_tokens');
    }

    /** فارسی توکنِ زیادی می‌خورد؛ ۶۰۰ توکن گزارشِ کامل را وسطِ جمله می‌برید. */
    private const MAX_TOKENS = 1200;

    /**
     * تاریخچه را برای API آماده می‌کند.
     *
     * ویجت پیامِ خوش‌آمد (نقشِ assistant) را اولِ تاریخچه دارد و پیامِ خطا
     * هم ممکن است پشتِ سرِ هم بیاید؛ Anthropic گفت‌وگویی که با assistant
     * شروع شود یا دو پیامِ هم‌نقشِ پیاپی داشته باشد را رد می‌کرد و دستیار
     * بی‌صدا به پاسخِ آماده می‌افتاد.
     *
     * @return array<int,array{role:string,content:string}>
     */
    private function turns(array $history, string $message): array
    {
        $rows = collect($history)
            ->filter(fn ($h) => in_array($h['role'] ?? '', ['user', 'assistant'], true) && trim((string) ($h['content'] ?? '')) !== '')
            ->map(fn ($h) => ['role' => $h['role'], 'content' => mb_substr(trim((string) $h['content']), 0, 1500)])
            ->take(-8)->values()->all();
        $rows[] = ['role' => 'user', 'content' => $message];

        $out = [];
        foreach ($rows as $r) {
            if (! $out && $r['role'] !== 'user') {
                continue;
            }
            $last = count($out) - 1;
            if ($last >= 0 && $out[$last]['role'] === $r['role']) {
                $out[$last]['content'] .= "\n\n" . $r['content'];
            } else {
                $out[] = $r;
            }
        }

        return $out;
    }

    /** اگر پاسخ به سقف رسید، تا آخرین سطرِ کامل نگه‌دار تا جمله‌ی نیمه نماند. */
    private function finish(string $text, bool $truncated): string
    {
        $text = trim($text);
        if ($truncated && ($cut = mb_strrpos($text, "\n")) !== false && $cut > mb_strlen($text) / 2) {
            $text = rtrim(mb_substr($text, 0, $cut)) . "\n…";
        }

        return $text;
    }

    private function roleLabel(User $u): string
    {
        return match (true) {
            $u->hasRole(Roles::SCHOOL_ADMIN) => 'مدیرِ مدرسه',
            $u->hasRole(Roles::TEACHER) => 'معلم',
            $u->hasRole(Roles::PARENT) => 'والد',
            $u->hasRole(Roles::STUDENT) => 'دانش‌آموز',
            default => 'کاربر',
        };
    }
}
