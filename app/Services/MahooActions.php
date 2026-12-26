<?php

namespace App\Services;

use App\Models\Announcement;
use App\Models\Classroom;
use App\Models\EduGame;
use App\Models\User;
use App\Support\Jalali;
use App\Support\MahooAbilities;
use App\Support\MahooGuide;
use App\Support\Roles;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * «ماهو، این کار را بکن» — فهمیدنِ درخواست، ساختنِ پیشنهادِ کار و انجامِ آن پس از تأیید.
 *
 * دو راه برای فهمیدن: الگوهای فارسیِ روشن (بی‌هزینه و فوری)، و اگر هوش مصنوعی روشن است،
 * خطِ «<<ACTION {...}>>» در پاسخِ آن. هر دو به یک «پیشنهاد» می‌رسند که دوباره اعتبارسنجی
 * می‌شود. کارهای سمتِ سرور (امتیاز، پیام، اطلاعیه، آزمون) فقط با «✅ انجام بده»ِ خودِ کاربر
 * و یک توکنِ رمزشده‌ی کوتاه‌عمر اجرا می‌شوند؛ هر بار دوباره دسترسی بررسی می‌شود.
 */
class MahooActions
{
    private const TTL = 900;   // توکنِ تأیید ۱۵ دقیقه معتبر است

    public function __construct(private GamificationService $game, private RemedialGameService $remedial, private MahooPractice $practice, private MahooDesk $desk) {}

    /** عدد و حروفِ عربی → فارسیِ یکدست؛ برای مقایسه‌ی نام‌ها. */
    public static function norm(string $s): string
    {
        $s = strtr($s, ['ي' => 'ی', 'ك' => 'ک', 'ة' => 'ه', "\u{200C}" => ' ', 'ۀ' => 'ه', 'أ' => 'ا', 'إ' => 'ا']);
        $digits = array_map('strval', range(0, 9));
        $s = strtr($s, array_combine(preg_split('//u', '۰۱۲۳۴۵۶۷۸۹', -1, PREG_SPLIT_NO_EMPTY), $digits));
        $s = strtr($s, array_combine(preg_split('//u', '٠١٢٣٤٥٦٧٨٩', -1, PREG_SPLIT_NO_EMPTY), $digits));
        $s = preg_replace('/[\x{064B}-\x{0652}]/u', '', $s) ?? $s;

        return trim(preg_replace('/\s+/u', ' ', $s) ?? $s);
    }

    private static function fa($n): string
    {
        return Jalali::fa((string) $n);
    }

    /** متنِ پیام همان‌طور که کاربر نوشته (نیم‌فاصله، رقم و نشانه‌ها)، نه شکلِ ساده‌شده‌اش برای تشخیص. */
    private static function verbatim(string $message, string $tail): string
    {
        $tail = trim($tail);
        $words = preg_split('/(?<=[\s:：])/u', $message) ?: [];
        for ($i = count($words) - 1, $end = ''; $tail !== '' && $i >= 0; $i--) {
            $end = $words[$i] . $end;
            if (self::norm($end) === $tail) {
                return trim($end);
            }
        }

        return $tail;
    }

    /**
     * درخواستِ روشنِ کاربر (بدونِ هوش مصنوعی). null یعنی «کار نیست، گفت‌وگوی معمولی است».
     *
     * @return array{reply:string,action?:array}|null
     */
    public function understand(User $user, string $message): ?array
    {
        $m = self::norm($message);

        // ⏱️ تایمر: «تایمر ۲۰ دقیقه» / «۲۵ دقیقه درس بخونم» / «پومودورو»
        if (preg_match('/(تایمر|زمان ?سنج|پومودورو|کرنومتر)/u', $m) || preg_match('/(\d{1,2}) ?دقیقه.{0,20}(درس|مطالعه|تمرین|بخونم|بخوانم|استراحت)/u', $m)) {
            if (! MahooAbilities::allowed($user, 'timer')) {
                return null;
            }
            preg_match('/(\d{1,2}) ?دقیقه/u', $m, $mm);
            $min = max(1, min(90, (int) ($mm[1] ?? (str_contains($m, 'پومودورو') ? 25 : 15))));
            $rest = str_contains($m, 'استراحت');

            return ['reply' => $rest
                ? "⏱️ تایمرِ استراحتِ **".self::fa($min)." دقیقه‌ای** را روشن کردم. بدن را کش بده و آب بخور 💧 سرِ وقت صدایت می‌کنم."
                : "⏱️ تایمرِ **".self::fa($min)." دقیقه‌ای** شروع شد! با تمرکز بخوان؛ من این‌جا مراقبم و سرِ وقت خبرت می‌کنم 💪",
                'action' => ['type' => 'timer', 'minutes' => $min, 'label' => $rest ? 'استراحت' : 'درس']];
        }

        // 🧩 چیستان و جمله‌ی انرژی
        if (preg_match('/(چیستان|معما|جوک|لطیفه)/u', $m) && MahooAbilities::allowed($user, 'fun')) {
            [$q, $a] = self::RIDDLES[array_rand(self::RIDDLES)];

            return ['reply' => "🧩 **چیستان:** {$q}\n\nفکر کن، بعد دکمه‌ی «جواب» را بزن!", 'action' => ['type' => 'riddle', 'answer' => $a]];
        }
        // «انرژی جنبشی چیست؟» سؤالِ علوم است؛ فقط درخواستِ دلگرمی این‌جا می‌آید
        if (preg_match('/(انرژی|انگیزه)\s?(ام|م)?\s?(ی )?(بده|بدی|بهم بده|بگیرم|ندارم|می ?خوام|می ?خواهم|لازم دارم|کم دارم)|(بهم|به من) (انرژی|انگیزه|روحیه)|جمله ?(ی )?(انرژی|انگیزشی|انگیزه)|حوصله ?(ام|م)? ?(ندارم|سر رفت)|(?<!\p{L})خسته ?(ام|م|شدم)(?!\p{L})/u', $m) && MahooAbilities::allowed($user, 'fun')) {
            return ['reply' => self::BOOSTS[array_rand(self::BOOSTS)]];
        }

        // 🧠 تمرینِ بی‌نمره: «یک سؤال از من بپرس» / «سؤالِ ریاضی بده» / «با هم تمرین کنیم»
        if (MahooAbilities::allowed($user, 'practice')
            && preg_match('/(سوال|سؤال|پرسش).{0,30}(بپرس|بده|بگو|می ?خوام|دیگ|دیگر)|(?<!\p{L})(بپرس ازم|ازم بپرس|از من بپرس)|(با هم|بیا|بریم|می ?خوام|می ?خواهم).{0,20}تمرین|تمرین (ریاضی|علوم|فارسی|مطالعات)\s?(بده|کنیم)?$/u', $m)
            && ! preg_match('/معلم|چرا|چطور/u', $m)) {
            return $this->practice->ask($user, $m);
        }

        // 🧭 باز کردنِ صفحه: «برو به کارنامه» / «کارنامه را باز کن»
        if (MahooAbilities::allowed($user, 'navigate')
            && (preg_match('/^(برو|ببر|بریم|منو ببر|مرا ببر|نشون بده|نشان بده|باز کن)\s*(به|سراغ)?\s*(صفحه ی|صفحه|بخش)?\s*(.{2,40}?)[.!؟?]*$/u', $m, $nm)
                || preg_match('/^(صفحه ی|صفحه|بخش)?\s*(.{2,40}?)\s*(را|رو)\s*(باز کن|نشون بده|نشان بده|بیار)[.!؟?]*$/u', $m, $nm2))) {
            $target = trim($nm[4] ?? $nm2[2] ?? '');
            if ($target !== '' && count(preg_split('/\s+/u', $target)) <= 4) {
                return $this->proposeNavigate($user, $target);
            }
        }

        $role = MahooAbilities::roleOf($user);

        // 🔐 پیام به خانواده (معلم و مدیر): «به خانواده‌ی سارا بگو: …»
        if (in_array($role, ['teacher', 'school_admin'], true)
            && preg_match('/^به\s+(?:خانواده|والدین|مادر|پدر|اولیا|اولیای|ولی)\s?(?:ی\s)?(.{2,40}?)\s+(?:بگو|بگویید|پیام بده|پیام بفرست|بنویس|خبر بده|اطلاع بده)\s*(?:که(?=\s)|:|：)?\s*(.*)$/su', $m, $fm)) {
            if (! MahooAbilities::allowed($user, 'parent_note')) {
                return ['reply' => 'فرستادنِ پیام به خانواده از طریقِ ماهو بسته است؛ از [پیامِ محرمانه به والدین](/messages) بفرستید.'];
            }

            return $this->proposeParentNote($user, $fm[1], self::verbatim($message, $fm[2]));
        }

        // ✉️ پیام به معلم (دانش‌آموز و والد): «به معلم بگو: …»
        if (in_array($role, ['student', 'parent'], true)
            && preg_match('/^به\s+(?:خانم معلم|آقا معلم|آقای معلم|معلم)\s?(\p{L}{0,3}(?:\s\p{L}{2,20}){0,2}?)\s*(?:بگو|بگویید|پیام بده|پیام بفرست|بنویس|خبر بده|اطلاع بده)\s*(?:که(?=\s)|:|：)?\s*(.*)$/su', $m, $tm)) {
            if (! MahooAbilities::allowed($user, 'message_teacher')) {
                return ['reply' => 'فرستادنِ پیام از طریقِ ماهو بسته است؛ از [پیام‌ها](/messages) بفرست.'];
            }

            return $this->proposeTeacherMessage($user, self::verbatim($message, $tm[2]), $tm[1]);
        }

        // 🎯 مأموریت (معلم): «از کسرها مأموریت بساز»
        if ($role === 'teacher' && preg_match('/(مأموریت|ماموریت)/u', $m) && preg_match('/(بساز|درست کن|طراحی کن|ایجاد کن|آماده کن)(?!\p{L})/u', $m)) {
            if (! MahooAbilities::allowed($user, 'mission')) {
                return ['reply' => 'ساختِ مأموریت از طریقِ ماهو بسته است؛ از [مأموریت‌های روزانه](/teacher/missions) بسازید.'];
            }

            return $this->proposeMission($user, $m);
        }

        // 📋 حضور و غیاب (معلم): «امروز علی و سارا غایب‌اند» (پرسشِ «کی غایب بود؟» به میزِ کار می‌رود)
        if ($role === 'teacher' && \App\Support\Bot\BotParser::looksAttendance($m) && MahooAbilities::allowed($user, 'attendance')
            && ! preg_match('/(?<!\p{L})(کی|کیا|چه کس|کدام|کدوم|چند|لیست|فهرست|چطور|از کجا|پیام|بگو|برو)(?!\p{L})|[?؟]/u', $m)
            && ($r = $this->proposeAttendance($user, $m))) {
            return $r;
        }

        // ⭐ امتیاز: «به سارا ۵ امتیاز بده» / «۳ امتیاز از علی کم کن»
        if ($role === 'teacher' && preg_match('/(\d{1,3}) ?(امتیاز|ستاره)/u', $m) && preg_match('/(بده|اضافه کن|ثبت کن|کم کن|کسر کن|بزن)/u', $m)) {
            if (! MahooAbilities::allowed($user, 'award')) {
                return ['reply' => 'امتیازدادن از طریقِ ماهو در مدرسه‌ی شما بسته است؛ از «مرکزِ امتیاز» استفاده کنید.'];
            }
            preg_match('/(\d{1,3}) ?(امتیاز|ستاره)/u', $m, $am);
            $minus = (bool) preg_match('/(کم کن|کسر کن|منفی)/u', $m);
            $name = '';
            if (preg_match('/(?<!\p{L})(?:به|از|برای)\s+(.{2,40}?)\s+(?:\d{1,3}\s?(?:امتیاز|ستاره)|امتیاز|ستاره|بده|کم کن|کسر کن)/u', $m, $nn)) {
                $name = $nn[1];
            } elseif (preg_match('/(?:امتیاز|ستاره)\s+(?:به|از|برای)\s+(.{2,40}?)\s+(?:بده|کم کن|کسر کن|بزن|ثبت کن)/u', $m, $nn)) {
                $name = $nn[1];
            }
            $reason = preg_match('/(?:بابت|برای اینکه|به خاطر|بخاطر)\s+(.{2,60})$/u', $m, $rm) ? trim($rm[1]) : null;

            return $this->proposeAward($user, $name, ((int) $am[1]) * ($minus ? -1 : 1), $reason);
        }

        // 📣 پیام به کلاس (معلم): «به کلاس بگو: فردا کتاب علوم بیارید»
        if ($role === 'teacher' && preg_match('/^(به )?(بچه ها|کلاس|دانش ?آموزا?ن?ها?)(ی?\s?.{0,20}?)\s*(بگو|پیام بده|پیام بفرست|اطلاع بده|اعلان بده|بنویس)\s*(که|:|：)?\s*(.+)$/u', $m, $cm)) {
            if (! MahooAbilities::allowed($user, 'class_notice')) {
                return ['reply' => 'فرستادنِ پیام از طریقِ ماهو در مدرسه‌ی شما بسته است.'];
            }

            return $this->proposeClassNotice($user, self::verbatim($message, $cm[6]), trim($cm[3]));
        }

        // 📢 اطلاعیه‌ی مدرسه (مدیر): «اطلاعیه بده برای معلم‌ها: جلسه ساعت ۱۰»
        if ($role === 'school_admin' && preg_match('/اطلاعیه\s*(بده|بذار|بگذار|بفرست|منتشر کن|بزن)\s*(برای\s*(همه|معلم ?ها|دانش ?آموزان|دانش ?آموزها|بچه ها))?\s*(که|:|：)?\s*(.+)$/u', $m, $sm)) {
            if (! MahooAbilities::allowed($user, 'school_notice')) {
                return ['reply' => 'انتشارِ اطلاعیه از طریقِ ماهو بسته است.'];
            }
            $aud = match (true) {
                str_contains($sm[3] ?? '', 'معلم') => 'teachers',
                str_contains($sm[3] ?? '', 'آموز') || str_contains($sm[3] ?? '', 'بچه') => 'students',
                default => 'all',
            };

            return $this->proposeSchoolNotice($user, self::verbatim($message, $sm[5]), $aud);
        }

        // 🔁 آزمونِ جبرانی (معلم)
        if ($role === 'teacher' && preg_match('/(آزمون|بازی)\s*(ی)?\s*جبرانی/u', $m) && preg_match('/(بساز|درست کن|ایجاد کن|آماده کن)/u', $m)) {
            if (! MahooAbilities::allowed($user, 'remedial')) {
                return ['reply' => 'ساختِ آزمونِ جبرانی از طریقِ ماهو بسته است؛ از «گزارشِ بازی» استفاده کنید.'];
            }

            return $this->proposeRemedial($user);
        }

        return null;
    }

    /**
     * پیشنهادی که هوش مصنوعی در پاسخش گذاشته: «<<ACTION {"type":"award","student":"سارا","amount":5}>>».
     *
     * @return array{0:string,1:?array} [متنِ بدونِ خطِ کار، پیشنهاد یا پیام]
     */
    public function fromAi(User $user, string $reply): array
    {
        if (! preg_match('/<<ACTION\s+(\{.*?\})\s*>>/su', $reply, $m)) {
            return [$reply, null, null];
        }
        $text = trim(str_replace($m[0], '', $reply));
        $p = json_decode($m[1], true);
        $res = is_array($p) ? $this->propose($user, $p) : null;
        if (! $res) {
            return [$text, null, null];
        }
        // اگر پیشنهاد به‌جای کار، پیامِ «نشد» یا پرسش داد، همان را به متن اضافه کن
        if (empty($res['action'])) {
            return [trim($text . "\n\n" . ($res['reply'] ?? '')), null, $res['next'] ?? null];
        }

        return [$text !== '' ? $text : ($res['reply'] ?? ''), $res['action'], $res['next'] ?? null];
    }

    /**
     * کاری که هوش مصنوعی خواسته → پیشنهادِ بررسی‌شده (یا null اگر مجاز یا شناخته نیست).
     *
     * @return array{reply?:string,action?:array}|null
     */
    public function propose(User $user, array $p): ?array
    {
        $type = (string) ($p['type'] ?? '');
        if (! MahooAbilities::allowed($user, $type)) {
            return null;
        }

        return match ($type) {
            'navigate' => ! empty($p['target']) ? $this->proposeNavigate($user, (string) $p['target']) : null,
            'timer' => ['action' => ['type' => 'timer', 'minutes' => max(1, min(90, (int) ($p['minutes'] ?? 15))), 'label' => 'درس']],
            'practice' => $this->practice->ask($user, (string) ($p['subject'] ?? '')),
            'award' => $this->proposeAward($user, (string) ($p['student'] ?? ''), (int) ($p['amount'] ?? 0), $p['reason'] ?? null),
            'attendance' => $this->proposeAttendance($user, '', $p),
            'mission' => $this->proposeMission($user, (string) ($p['topic'] ?? ''), (int) ($p['count'] ?? 0)),
            'parent_note' => $this->proposeParentNote($user, (string) ($p['student'] ?? ''), (string) ($p['text'] ?? '')),
            'message_teacher' => $this->proposeTeacherMessage($user, (string) ($p['text'] ?? '')),
            'class_notice' => $this->proposeClassNotice($user, (string) ($p['text'] ?? ''), (string) ($p['classroom'] ?? '')),
            'school_notice' => $this->proposeSchoolNotice($user, (string) ($p['text'] ?? ''), (string) ($p['audience'] ?? 'all')),
            'remedial' => $this->proposeRemedial($user),
            default => null,
        };
    }

    // ── ساختِ پیشنهادها ────────────────────────────────────────────────

    private function token(User $user, string $type, array $params): string
    {
        return Crypt::encryptString(json_encode(['u' => $user->id, 't' => $type, 'p' => $params, 'x' => time() + self::TTL], JSON_UNESCAPED_UNICODE));
    }

    private function confirmCard(User $user, string $type, string $title, array $lines, array $params, string $button = '✅ انجام بده'): array
    {
        return ['type' => 'confirm', 'kind' => $type, 'title' => $title, 'lines' => $lines, 'button' => $button, 'token' => $this->token($user, $type, $params)];
    }

    /** @return array<int,int> شناسه‌ی دانش‌آموزانِ کلاس‌های این معلم */
    private function myStudentIds(User $teacher): array
    {
        return Classroom::where('teacher_id', $teacher->id)->with('students:id')->get()
            ->flatMap(fn ($c) => $c->students->pluck('id'))->unique()->values()->all();
    }

    private function proposeAward(User $user, string $name, int $amount, ?string $reason): array
    {
        $name = trim(preg_replace('/^(دانش ?آموز|خانم|آقای?)\s+/u', '', self::norm($name)) ?? '');
        if ($amount === 0 || abs($amount) > 500) {
            return ['reply' => 'چند امتیاز؟ عددی بین ۱ تا ۵۰۰ بگویید، مثلاً «به سارا ۵ امتیاز بده».'];
        }
        if ($name === '') {
            return ['reply' => 'به کدام دانش‌آموز؟ مثلاً بگویید «به سارا محمدی ۵ امتیاز بده».'];
        }
        $students = User::whereIn('id', $this->myStudentIds($user))->get(['id', 'name']);
        $hits = $students->filter(fn ($s) => str_contains(self::norm($s->name), $name))->values();
        if ($hits->count() > 1) {
            $exact = $hits->filter(fn ($s) => self::norm($s->name) === $name)->values();
            $hits = $exact->count() === 1 ? $exact : $hits;
        }
        if ($hits->isEmpty()) {
            return ['reply' => "دانش‌آموزی به نامِ «{$name}» در کلاس‌های شما پیدا نکردم. نامِ کامل‌تر را بگویید."];
        }
        if ($hits->count() > 1) {
            return ['reply' => "چند نفر با این نام هست: " . $hits->take(6)->pluck('name')->map(fn ($n) => "«{$n}»")->implode('، ') . ". نامِ کامل را بگویید."];
        }
        $s = $hits->first();
        $reason = trim((string) $reason) ?: ($amount > 0 ? '⭐ تشویقِ معلم' : 'کسرِ امتیاز توسطِ معلم');

        return [
            'reply' => $amount > 0 ? "حاضر است! این امتیاز را برای **{$s->name}** ثبت کنم؟" : "این کسرِ امتیاز را برای **{$s->name}** ثبت کنم؟",
            'action' => $this->confirmCard($user, 'award', $amount > 0 ? '⭐ دادنِ امتیاز' : '➖ کسرِ امتیاز', [
                "دانش‌آموز: {$s->name}", 'امتیاز: ' . ($amount > 0 ? '+' : '−') . self::fa(abs($amount)), "بابتِ: {$reason}",
            ], ['student' => $s->id, 'amount' => $amount, 'reason' => mb_substr($reason, 0, 120)]),
        ];
    }

    private function proposeClassNotice(User $user, string $text, string $classHint): array
    {
        $text = trim($text, " :：\t\n");
        if (mb_strlen($text) < 3) {
            return ['reply' => 'متنِ پیام را بگویید، مثلاً «به کلاس بگو: فردا کتابِ علوم را بیاورید».'];
        }
        $rooms = Classroom::where('teacher_id', $user->id)->get(['id', 'name']);
        if ($rooms->isEmpty()) {
            return ['reply' => 'شما هنوز کلاسی ندارید که برایش پیام بفرستم.'];
        }
        $hint = self::norm($classHint);
        $pick = $hint !== '' ? $rooms->filter(fn ($r) => str_contains(self::norm($r->name), $hint) || str_contains($hint, self::norm($r->name)))->values() : collect();
        $pick = $pick->isNotEmpty() ? $pick : $rooms;
        $n = \Illuminate\Support\Facades\DB::table('classroom_student')->whereIn('classroom_id', $pick->pluck('id'))->distinct()->count('student_id');

        return [
            'reply' => 'این پیام را برای بچه‌ها بفرستم؟',
            'action' => $this->confirmCard($user, 'class_notice', '📣 پیام به کلاس', [
                'کلاس: ' . $pick->pluck('name')->implode('، ') . ' (' . self::fa($n) . ' دانش‌آموز)', "متن: {$text}",
            ], ['classes' => $pick->pluck('id')->all(), 'text' => mb_substr($text, 0, 1500)], '📨 بفرست'),
        ];
    }

    private function proposeSchoolNotice(User $user, string $text, string $audience): array
    {
        $text = trim($text, " :：\t\n");
        if (mb_strlen($text) < 3) {
            return ['reply' => 'متنِ اطلاعیه را بگویید، مثلاً «اطلاعیه بده برای معلم‌ها: جلسه ساعت ۱۰».'];
        }
        $audience = in_array($audience, ['all', 'teachers', 'students'], true) ? $audience : 'all';
        $fa = ['all' => 'همه', 'teachers' => 'معلم‌ها', 'students' => 'دانش‌آموزان'][$audience];

        return [
            'reply' => 'این اطلاعیه را منتشر کنم؟',
            'action' => $this->confirmCard($user, 'school_notice', '📢 اطلاعیه‌ی مدرسه', ["برای: {$fa}", "متن: {$text}"],
                ['audience' => $audience, 'text' => mb_substr($text, 0, 3000)], '📢 منتشر کن'),
        ];
    }

    private function proposeNavigate(User $user, string $target): array
    {
        $page = MahooGuide::find($user, $target);
        if (! $page) {
            $some = collect(MahooGuide::pages($user))->slice(1, 5)->map(fn ($p) => ['t' => $p['label'], 'href' => $p['href']])->values()->all();

            return ['reply' => "بخشی به نامِ «{$target}» در منوی شما پیدا نکردم. شاید یکی از این‌ها باشد:", 'next' => $some];
        }

        return ['reply' => "🧭 الان «{$page['label']}» را باز می‌کنم…", 'action' => ['type' => 'navigate', 'target' => $page['label'], 'href' => $page['href']]];
    }

    /** حضور و غیاب؛ $p از هوش مصنوعی: absent/late/excused/class/date. */
    private function proposeAttendance(User $user, string $text, array $p = []): ?array
    {
        [$classes] = $this->desk->staff($user);
        if ($classes->isEmpty()) {
            return ['reply' => 'هنوز کلاسی به نامِ شما ثبت نشده است.'];
        }
        $rosters = $classes->mapWithKeys(fn ($c) => [$c->id => $c->students()->orderBy('name')->pluck('name', 'users.id')->all()]);
        $all = $rosters->reduce(fn ($a, $r) => $a + $r, []);
        $warn = [];
        if ($p) {
            $marks = [];
            foreach (['absent', 'late', 'excused'] as $k) {
                foreach ((array) ($p[$k] ?? []) as $n) {
                    $r = \App\Support\Bot\BotParser::namesIn((string) $n, $all);
                    $id = count($r['ids']) === 1 ? $r['ids'][0] : \App\Support\Bot\NameMatch::best((string) $n, $all)['id'];
                    $id ? $marks[$id] = $k : $warn[] = "«{$n}» را پیدا نکردم یا چند نفرند.";
                }
            }
        } else {
            $r = \App\Support\Bot\BotParser::attendance($text, $all);
            $marks = array_filter($r['status'], fn ($s) => $s !== 'present');
            foreach ($r['ambiguous'] as $w => $list) {
                $warn[] = "«{$w}» چند نفرند: " . implode('، ', $list) . '؛ نامِ کامل را بگویید.';
            }
            if (! $marks && ! $warn && ! preg_match('/همه.{0,12}(حاضر|آمد|هستند|بودند)/u', $text)) {
                // «امروز نیکا غایب است» ولی نیکا در کلاس نیست: بگو، نه اینکه موضوع را عوض کنی
                if (preg_match('/^(?:امروز|دیروز)?\s*(\p{L}[\p{L}\s]{1,40}?)\s+(?:امروز |دیروز )?(?:غایب|غیبت|نیامد|نیومد|دیر|با تاخیر|تاخیر)/u', $text, $who)) {
                    $near = \App\Support\Bot\NameMatch::best($who[1], $all)['id'];

                    return ['reply' => "«{$who[1]}» را در فهرستِ کلاس‌های شما پیدا نکردم." . ($near ? '' : ' نام را همان‌طور که در فهرست است بگویید.')]
                        + ($near ? ['next' => [['t' => "منظورم {$all[$near]} بود", 'q' => str_replace($who[1], $all[$near], $text)]]] : []);
                }

                return null;   // حرفی درباره‌ی حضور بود، نه دستورِ ثبت
            }
        }
        if ($warn) {
            return ['reply' => '🤔 ' . implode("\n", $warn)];
        }
        $hint = self::norm((string) ($p['class'] ?? $text));
        $pick = $classes->filter(fn ($c) => ! array_diff_key($marks, $rosters[$c->id]))->values();
        if ($pick->count() > 1) {
            $named = $pick->filter(fn ($c) => $hint !== '' && str_contains($hint, self::norm($c->name)))->values();
            $pick = $named->isNotEmpty() ? $named : $pick;
        }
        if ($pick->isEmpty()) {
            return ['reply' => 'این بچه‌ها در یک کلاس نیستند؛ برای هر کلاس جدا بگویید.'];
        }
        if ($pick->count() > 1) {
            $say = $text !== '' ? $text : 'همه حاضر';

            return ['reply' => 'برای کدام کلاس ثبت کنم؟', 'next' => $pick->take(6)->map(fn ($c) => ['t' => "🏫 {$c->name}", 'q' => "{$say} — کلاس {$c->name}"])->all()];
        }
        $class = $pick->first();
        if (! $rosters[$class->id]) {
            return ['reply' => 'این کلاس هنوز دانش‌آموزی ندارد.'];
        }
        $date = str_contains($text, 'دیروز') ? now()->subDay()->toDateString() : (string) ($p['date'] ?? '');
        [$view, $payload, $note] = (new \App\Services\Bot\TeacherBot('site'))->previewAttendance($class, ['status' => $marks, 'date' => $date]);
        if ($payload === null) {
            return ['reply' => $view];
        }
        $lines = array_values(array_filter(array_map('trim', explode("\n", $view . "\n" . $note)), fn ($l) => $l !== '' && ! str_starts_with($l, '📋')));

        return [
            'reply' => 'این‌طور ثبت کنم؟',
            'action' => $this->confirmCard($user, 'attendance', trim(explode("\n", $view)[0]), $lines, ['class' => $class->id, 'date' => $payload['date'], 'marks' => $marks], '✅ ثبت کن'),
        ];
    }

    private function proposeMission(User $user, string $text, int $count = 0): array
    {
        $m = self::norm($text);
        $count = $count ?: (preg_match('/(\d{1,2}) ?(سوال|سؤال|تایی)/u', $m, $c) ? (int) $c[1] : 5);
        $count = max(3, min(15, $count));
        $topic = trim(preg_replace('/\s+/u', ' ', preg_replace('/(?<!\p{L})(یک|یه|از|روی|برای|درباره|مورد|در|با|و|را|رو|که|لطفا|درس|درسی|مبحث|موضوع|مأموریت|ماموریت|بساز|درست|طراحی|ایجاد|آماده|کن|کوتاه|تازه|جدید|امروز|فردا|سوال|سؤال|سوالی|سؤالی|ی|بچه|ها|های|کلاس|کلاسم|بیشتر|بیشترین|تمرین|می|خواد|خواهد|میخواد|نیازمند|\d+)(?!\p{L})/u', ' ', $m) ?? '') ?? '');
        $why = null;
        if (mb_strlen($topic) < 2) {
            // درس نگفته: درسی که کلاس بیشترین تمرین را در آن می‌خواهد
            $rows = collect(rescue(fn () => app(CrossSubjectService::class)->forStudents(collect($this->myStudentIds($user)))['subjects'] ?? [], [], false))->filter(fn ($r) => $r['pct'] !== null)->sortBy('pct');
            if (! ($w = $rows->first())) {
                return ['reply' => 'از کدام درس یا مبحث؟ مثلاً بگویید «از کسرها یک مأموریت بساز».', 'next' => [['t' => '➗ ریاضی', 'q' => 'از ریاضی یک مأموریت بساز'], ['t' => '📖 فارسی', 'q' => 'از فارسی یک مأموریت بساز'], ['t' => '🔬 علوم', 'q' => 'از علوم یک مأموریت بساز']]];
            }
            $topic = self::norm($w['subject']);
            $why = "میانگینِ کلاس در این درس " . self::fa($w['pct']) . '٪ است.';
        }
        // «کسرها» و «کسر» یکی‌اند
        $stem = preg_replace('/ ?(های|ها|ی)$/u', '', $topic) ?: $topic;
        $like = '%' . str_replace(['%', '_'], '', $stem) . '%';
        $rows = \App\Support\BankAccess::visibleQuery($user)->whereIn('type', ['mc', 'tf'])
            ->where(fn ($q) => $q->whereNull('approval')->orWhere('approval', 'approved'))
            ->where(function ($q) use ($like) {
                foreach (['subject', 'book', 'chapter', 'topic', 'goal'] as $col) {
                    $q->orWhere($col, 'like', $like);
                }
            })->inRandomOrder()->limit(60)->get()->filter(fn ($q) => RemediationService::playable(['type' => $q->type, 'choices' => $q->choices]))->take($count)->values();
        if ($rows->count() < 3) {
            return ['reply' => "درباره‌ی «{$topic}» در بانکِ سؤال‌های شما " . ($rows->isEmpty() ? 'سؤالی پیدا نکردم' : 'فقط ' . self::fa($rows->count()) . ' سؤال هست') . '. اول چند سؤال اضافه کنید:',
                'next' => [['t' => '📦 بسته‌ی آغازین', 'href' => '/teacher/starter'], ['t' => '🗄️ بانکِ سؤالاتِ من', 'href' => '/teacher/my-bank']]];
        }
        $topics = $rows->pluck('topic')->filter()->unique();
        $title = 'مأموریتِ ' . ($topics->count() === 1 ? $topics->first() : ($rows->pluck('subject')->filter()->first() ?: $topic));

        return [
            'reply' => 'این مأموریت را از بانکِ سؤالِ خودتان بسازم؟' . ($why ? " {$why}" : ''),
            'action' => $this->confirmCard($user, 'mission', '🎯 مأموریتِ تازه', array_merge([
                "عنوان: {$title}", 'سؤال‌ها: ' . self::fa($rows->count()) . ' سؤال، ۲۰ امتیاز',
            ], $rows->take(3)->map(fn ($q) => '«' . Str::limit(strip_tags((string) $q->prompt), 70) . '»')->all(), [
                'به‌صورتِ خاموش ساخته می‌شود؛ بعد از بازبینی روشنش کنید تا بچه‌ها ببینند.',
            ]), ['title' => Str::limit($title, 110, ''), 'ids' => $rows->pluck('id')->all(), 'subject' => $rows->pluck('subject')->filter()->first()], '🎯 بساز'),
        ];
    }

    /** دانش‌آموزی که این معلم یا مدیر به پرونده‌اش دسترسی دارد. @return array{0:?User,1:?array} */
    private function oneStudent(User $user, string $name): array
    {
        $ids = $user->hasRole(Roles::TEACHER) ? $this->myStudentIds($user) : User::role(Roles::STUDENT)->where('school_id', $user->school_id)->pluck('id')->all();
        $roster = User::whereIn('id', $ids)->pluck('name', 'id')->all();
        $r = \App\Support\Bot\BotParser::namesIn($name, $roster);
        $id = count($r['ids']) === 1 ? $r['ids'][0] : null;
        if (! $id && ! $r['ambiguous']) {
            $id = \App\Support\Bot\NameMatch::best($name, $roster)['id'];
        }
        if ($id) {
            return [User::find($id), null];
        }

        return [null, ['reply' => $r['ambiguous']
            ? 'چند نفر با این نام هست: ' . implode('، ', array_slice(array_unique(array_merge(...array_values($r['ambiguous']))), 0, 6)) . '. نامِ کامل را بگویید.'
            : "دانش‌آموزی به نامِ «{$name}» پیدا نکردم. نامِ کامل‌تر را بگویید."]];
    }

    private function proposeParentNote(User $user, string $name, string $text): array
    {
        [$s, $err] = $this->oneStudent($user, trim($name));
        if (! $s) {
            return $err;
        }
        $text = trim($text, " :：\t\n");
        if (mb_strlen($text) < 3) {
            return ['reply' => "متنِ پیام برای خانواده‌ی {$s->name} چیست؟", 'next' => [['t' => '✍️ بنویسم', 'fill' => "به خانواده‌ی {$s->name} بگو: "]]];
        }

        return [
            'reply' => 'این پیام را برای خانواده بفرستم؟',
            'action' => $this->confirmCard($user, 'parent_note', '🔐 پیام به خانواده', ["دانش‌آموز: {$s->name}", "متن: {$text}", 'فقط در بخشِ والدین (پشتِ رمز) دیده می‌شود.'],
                ['student' => $s->id, 'text' => mb_substr($text, 0, 1500)], '📨 بفرست'),
        ];
    }

    /** @return \Illuminate\Support\Collection<int,Classroom> کلاس‌های خودِ دانش‌آموز یا فرزندانِ والد، با معلم */
    private function classesOf(User $user)
    {
        $kids = $user->isStudent() ? [$user->id] : $user->children()->pluck('users.id')->all();

        return Classroom::withoutGlobalScopes()->whereHas('students', fn ($q) => $q->whereIn('users.id', $kids))->whereNotNull('teacher_id')->with('teacher:id,name,school_id')->get()->filter(fn ($c) => $c->teacher)->values();
    }

    private function proposeTeacherMessage(User $user, string $text, string $hint = ''): array
    {
        $teachers = $this->classesOf($user)->pluck('teacher')->unique('id')->values();
        if ($teachers->isEmpty()) {
            return ['reply' => 'هنوز معلمی برای این حساب ثبت نشده است.'];
        }
        $text = trim($text, " :：\t\n");
        if (mb_strlen($text) < 3) {
            return ['reply' => 'چه پیامی بفرستم؟', 'next' => [['t' => '✍️ نوشتنِ پیام', 'fill' => 'به معلم بگو: ']]];
        }
        if ($teachers->count() > 1) {
            $h = trim(self::norm($hint));
            $hit = $teachers->filter(fn ($t) => mb_strlen($h) >= 3 && str_contains(self::norm($t->name), $h))->values();
            if ($hit->count() !== 1) {
                return ['reply' => 'برای کدام معلم؟', 'next' => $teachers->take(5)->map(fn ($t) => ['t' => "👩‍🏫 {$t->name}", 'q' => 'به معلم ' . collect(preg_split('/\s+/u', trim($t->name)))->last() . " بگو: {$text}"])->all()];
            }
            $teachers = $hit;
        }
        $t = $teachers->first();

        return [
            'reply' => 'این پیام را بفرستم؟',
            'action' => $this->confirmCard($user, 'message_teacher', '✉️ پیام به معلم', ["به: {$t->name}", "متن: {$text}"], ['to' => $t->id, 'text' => mb_substr($text, 0, 1500)], '📨 بفرست'),
        ];
    }

    private function proposeRemedial(User $user): array
    {
        $games = EduGame::where('teacher_id', $user->id)->whereHas('attempts')->latest('id')->limit(10)->get();
        foreach ($games as $g) {
            $ids = $this->remedial->hardQuestionIds($g);
            if ($ids) {
                $n = count(array_unique(array_merge(...array_values($this->remedial->wrongMap($g)))));

                return [
                    'reply' => "در بازیِ «{$g->title}» " . self::fa(count($ids)) . ' سؤال را دستِ‌کم یک نفر اشتباه زده. از همین‌ها آزمونِ جبرانی بسازم؟',
                    'action' => $this->confirmCard($user, 'remedial', '🔁 آزمونِ جبرانی', [
                        "از بازی: {$g->title}", 'سؤال‌ها: ' . self::fa(count($ids)) . ' سؤالِ دشوار', 'برای: ' . self::fa($n) . ' دانش‌آموزی که اشتباه زده‌اند',
                        'به‌صورتِ پیش‌نویس ساخته می‌شود تا بازبینی و منتشر کنید.',
                    ], ['game' => $g->id, 'questions' => $ids], '🔁 بساز'),
                ];
            }
        }

        return ['reply' => 'در بازی‌های اخیرِ شما سؤالی نیست که کسی اشتباه زده باشد 🎉 آزمونِ جبرانی لازم نیست.'];
    }

    // ── اجرا ────────────────────────────────────────────────────────────

    /** @return array{ok:bool,reply:string,href?:string} */
    public function execute(User $user, string $token): array
    {
        try {
            $d = json_decode(Crypt::decryptString($token), true);
        } catch (\Throwable) {
            return ['ok' => false, 'reply' => 'این کار دیگر معتبر نیست؛ دوباره از من بخواهید.'];
        }
        if (! is_array($d) || (int) ($d['u'] ?? 0) !== (int) $user->id || ($d['x'] ?? 0) < time()) {
            return ['ok' => false, 'reply' => 'زمانِ تأییدِ این کار گذشته است؛ دوباره از من بخواهید.'];
        }
        $type = (string) ($d['t'] ?? '');
        if (! MahooAbilities::allowed($user, $type)) {
            return ['ok' => false, 'reply' => 'اجازه‌ی این کار برای ماهو بسته شده است.'];
        }
        $p = (array) ($d['p'] ?? []);

        return match ($type) {
            'award' => $this->doAward($user, $p),
            'class_notice' => $this->doClassNotice($user, $p),
            'school_notice' => $this->doSchoolNotice($user, $p),
            'remedial' => $this->doRemedial($user, $p),
            'attendance' => $this->doAttendance($user, $p),
            'mission' => $this->doMission($user, $p),
            'parent_note' => $this->doParentNote($user, $p),
            'message_teacher' => $this->doTeacherMessage($user, $p),
            default => ['ok' => false, 'reply' => 'این کار را نمی‌شناسم.'],
        };
    }

    private function doAward(User $user, array $p): array
    {
        $sid = (int) ($p['student'] ?? 0);
        if (! in_array($sid, $this->myStudentIds($user), true)) {
            return ['ok' => false, 'reply' => 'این دانش‌آموز در کلاس‌های شما نیست.'];
        }
        $student = User::findOrFail($sid);
        $want = (int) ($p['amount'] ?? 0);
        $amount = \App\Support\XpRules::apply($student, 'teacher_manual', $want);
        if ($amount === 0) {
            return ['ok' => false, 'reply' => '⛔ امتیازدهیِ دستی در مدرسه‌ی شما توسطِ مدیر غیرفعال شده است.'];
        }
        $this->game->award($student, $amount, (string) ($p['reason'] ?? '⭐ تشویقِ معلم'), $user, null, null, true);
        $cap = $amount !== $want ? ' (سقفِ مدرسه ' . self::fa(abs($amount)) . ' امتیاز است)' : '';

        return ['ok' => true, 'reply' => ($amount > 0 ? "🎉 ثبت شد! " . self::fa($amount) . " امتیاز به {$student->name} رسید." : "✅ " . self::fa(abs($amount)) . " امتیاز از {$student->name} کم شد.") . $cap,
            'href' => '/teacher/points'];
    }

    private function doClassNotice(User $user, array $p): array
    {
        $classes = Classroom::where('teacher_id', $user->id)->whereIn('id', array_map('intval', (array) ($p['classes'] ?? [])))->pluck('id');
        $ids = \Illuminate\Support\Facades\DB::table('classroom_student')->whereIn('classroom_id', $classes)->distinct()->pluck('student_id')->all();
        $text = trim((string) ($p['text'] ?? ''));
        if (! $ids || $text === '') {
            return ['ok' => false, 'reply' => 'کلاس یا متنِ پیام پیدا نشد.'];
        }
        $ann = Announcement::create([
            'school_id' => $user->school_id, 'sender_id' => $user->id, 'audience' => 'personal',
            'title' => '📣 ' . Str::limit($text, 60), 'body' => $text,
        ]);
        $ann->recipients()->sync($ids);

        return ['ok' => true, 'reply' => '📨 فرستاده شد! پیام برای ' . self::fa(count($ids)) . ' دانش‌آموز رفت.'];
    }

    private function doSchoolNotice(User $user, array $p): array
    {
        $text = trim((string) ($p['text'] ?? ''));
        if ($text === '' || ! $user->school_id) {
            return ['ok' => false, 'reply' => 'متنِ اطلاعیه خالی است.'];
        }
        Announcement::create([
            'school_id' => $user->school_id, 'sender_id' => $user->id, 'audience' => in_array($p['audience'] ?? '', ['all', 'teachers', 'students'], true) ? $p['audience'] : 'all',
            'title' => '📢 ' . Str::limit($text, 60), 'body' => $text,
        ]);

        return ['ok' => true, 'reply' => '📢 اطلاعیه منتشر شد.', 'href' => '/school/announcements'];
    }

    private function doRemedial(User $user, array $p): array
    {
        $g = EduGame::where('teacher_id', $user->id)->find((int) ($p['game'] ?? 0));
        if (! $g) {
            return ['ok' => false, 'reply' => 'بازی پیدا نشد.'];
        }
        $res = $this->remedial->build($g, (array) ($p['questions'] ?? []), true);
        if (is_string($res)) {
            return ['ok' => false, 'reply' => $res];
        }

        return ['ok' => true, 'reply' => '🔁 آزمونِ جبرانی با ' . self::fa($res['questions']) . ' سؤال برای ' . self::fa($res['students']) . ' دانش‌آموز ساخته شد (پیش‌نویس). بازش کن، نگاهی بینداز و منتشر کن.',
            'href' => route('teacher.studio.edit', $res['game']->id, false)];
    }

    private function doAttendance(User $user, array $p): array
    {
        $bot = new \App\Services\Bot\TeacherBot('site');
        $class = $bot->classes($user)->firstWhere('id', (int) ($p['class'] ?? 0));
        if (! $class) {
            return ['ok' => false, 'reply' => 'این کلاس در فهرستِ شما نیست.'];
        }
        $roster = $class->students()->pluck('users.id')->all();
        $status = array_replace(array_fill_keys($roster, 'present'), array_intersect_key((array) ($p['marks'] ?? []), array_flip($roster)));
        [$done] = $bot->doAttendance($user, $class, ['status' => $status, 'date' => (string) $p['date']]);

        return ['ok' => true, 'reply' => $done, 'href' => '/teacher/attendance?classroom_id=' . $class->id . '&date=' . $p['date']];
    }

    private function doMission(User $user, array $p): array
    {
        $ids = \App\Support\BankAccess::visibleQuery($user)->whereIn('type', ['mc', 'tf'])->whereIn('id', array_map('intval', (array) ($p['ids'] ?? [])))->pluck('id')->all();
        if (! $ids) {
            return ['ok' => false, 'reply' => 'سؤال‌های این مأموریت دیگر در بانک نیست؛ دوباره بخواهید.'];
        }
        \App\Models\Mission::create([
            'school_id' => $user->school_id, 'teacher_id' => $user->id, 'title' => (string) $p['title'], 'type' => 'quiz', 'subject' => $p['subject'] ?? null,
            'question_ids' => $ids, 'question_count' => count($ids), 'pass_percent' => 60, 'xp_reward' => 20, 'is_active' => false, 'repeat_mode' => 'daily',
        ]);

        return ['ok' => true, 'reply' => '🎯 مأموریت با ' . self::fa(count($ids)) . ' سؤال ساخته شد و فعلاً خاموش است. بازش کنید، نگاهی بیندازید و روشنش کنید.', 'href' => '/teacher/missions'];
    }

    private function doParentNote(User $user, array $p): array
    {
        $s = User::find((int) ($p['student'] ?? 0));
        $mine = $s && ($user->hasRole(Roles::TEACHER) ? in_array($s->id, $this->myStudentIds($user), true) : $s->isStudent() && (int) $s->school_id === (int) $user->school_id);
        if (! $mine) {
            return ['ok' => false, 'reply' => 'این دانش‌آموز در فهرستِ شما نیست.'];
        }
        $key = Inbox::noteKey($s->id, $user->id);
        Inbox::for($user)->send($key, (string) $p['text']);

        return ['ok' => true, 'reply' => "📨 پیام برای خانواده‌ی {$s->name} فرستاده شد.", 'href' => '/messages?t=' . $key];
    }

    private function doTeacherMessage(User $user, array $p): array
    {
        $t = $this->classesOf($user)->pluck('teacher')->firstWhere('id', (int) ($p['to'] ?? 0));
        if (! $t) {
            return ['ok' => false, 'reply' => 'این معلم دیگر معلمِ کلاس نیست.'];
        }
        $box = Inbox::for($user);
        // والد: گفت‌وگوی همان فرزندی که این معلم معلمش است
        $key = isset($box->people()['u' . $t->id]) ? 'u' . $t->id : collect(array_keys($box->people()))->first(fn ($k) => str_ends_with($k, '-' . $t->id));
        if (! $key) {
            return ['ok' => false, 'reply' => 'به این معلم نمی‌شود پیام داد.'];
        }
        $box->send($key, (string) $p['text']);

        return ['ok' => true, 'reply' => "📨 پیام برای {$t->name} فرستاده شد.", 'href' => '/messages?t=' . $key];
    }

    /** راهنمای کارها برای پرامپتِ هوش مصنوعی. */
    public static function aiGuide(User $user): string
    {
        $ab = array_column(MahooAbilities::forUser($user), 'key');
        if (! $ab) {
            return '';
        }
        $lines = [
            'navigate' => '• باز کردنِ صفحه: <<ACTION {"type":"navigate","target":"نامِ بخش دقیقاً مثلِ راهنما"}>>',
            'timer' => '• تایمرِ درس: <<ACTION {"type":"timer","minutes":20}>>',
            'award' => '• امتیاز به دانش‌آموز: <<ACTION {"type":"award","student":"نامِ دانش‌آموز","amount":5,"reason":"بابتِ ..."}>> (amount منفی = کسر)',
            'class_notice' => '• پیام به کلاس: <<ACTION {"type":"class_notice","text":"متنِ پیام","classroom":"نامِ کلاس یا خالی"}>>',
            'school_notice' => '• اطلاعیه‌ی مدرسه: <<ACTION {"type":"school_notice","text":"متن","audience":"all|teachers|students"}>>',
            'practice' => '• پرسیدنِ یک سؤالِ تمرینی از بانکِ معلم: <<ACTION {"type":"practice","subject":"ریاضی یا خالی"}>>',
            'attendance' => '• ثبتِ حضور و غیاب: <<ACTION {"type":"attendance","absent":["نام"],"late":[],"excused":[],"class":"نامِ کلاس یا خالی"}>>',
            'mission' => '• پیش‌نویسِ مأموریت از بانکِ سؤال: <<ACTION {"type":"mission","topic":"کسر","count":5}>>',
            'parent_note' => '• پیام به خانواده‌ی یک دانش‌آموز: <<ACTION {"type":"parent_note","student":"نام","text":"متن"}>>',
            'message_teacher' => '• پیام به معلم: <<ACTION {"type":"message_teacher","text":"متن"}>>',
            'remedial' => '• آزمونِ جبرانی از سؤال‌های دشوارِ آخرین بازی: <<ACTION {"type":"remedial"}>>',
        ];
        $out = array_values(array_intersect_key($lines, array_flip($ab)));

        return $out ? "کارهایی که می‌توانی برای کاربر انجام بدهی (فقط وقتی صریحاً خواست، حداکثر یک خطِ ACTION در پایانِ پاسخ؛ اجرا بعد از تأییدِ خودِ کاربر است، پس بگو «تأیید کنید»):\n" . implode("\n", $out) : '';
    }

    public const RIDDLES = [
        ['آن چیست که هرچه از آن برداری، بزرگ‌تر می‌شود؟', 'چاله 🕳️'],
        ['آن چیست که دندان دارد ولی گاز نمی‌گیرد؟', 'شانه 🪮'],
        ['آن چیست که پر از سوراخ است ولی آب را نگه می‌دارد؟', 'اسفنج 🧽'],
        ['آن چیست که همیشه جلوی توست ولی نمی‌بینی‌اش؟', 'آینده 🔮'],
        ['کدام ماه از سال ۲۸ روز دارد؟', 'همه‌ی ماه‌ها ۲۸ روز دارند! 😄'],
        ['آن چیست که شب‌ها می‌آید بی‌آنکه صدایش کنی و صبح‌ها می‌رود بی‌آنکه بدزدندش؟', 'ستاره‌ها ✨'],
        ['آن چیست که پا ندارد ولی راه می‌رود؟', 'ساعت ⏰'],
        ['چه چیزی را می‌توانی بشکنی بی‌آنکه دست بزنی؟', 'قول 🤝'],
        ['آن چیست که هر چه خشک‌تر می‌کند، خیس‌تر می‌شود؟', 'حوله 🧺'],
        ['سه تا سیب داری، دو تا را برمی‌داری؛ چند سیب داری؟', 'دو تا! همان‌هایی که برداشتی 🍎'],
        ['آن چیست که گوش ندارد ولی می‌شنود و دهان ندارد ولی جواب می‌دهد؟', 'پژواک (انعکاسِ صدا) 🏔️'],
        ['عددی که اگر دو برابرش کنی و ۴ تا اضافه کنی، ۱۰ می‌شود؟', '۳ 🔢'],
    ];

    public const BOOSTS = [
        "🌟 **تو می‌تونی!** هر قهرمانی یک روز اولین قدم را برداشته. فقط ۵ دقیقه شروع کن؛ بقیه‌اش خودش می‌آید 💪",
        "🌙 خستگی یعنی داری تلاش می‌کنی! یک لیوان آب بخور، ۱۰ تا نفسِ عمیق بکش و دوباره بیا. من منتظرتم ✨",
        "🚀 مغزِ تو مثلِ عضله است؛ هر تمرین قوی‌ترش می‌کند. امروز فقط یک مأموریتِ کوچک انجام بده و جشن بگیر 🎉",
        "⭐ اشتباه کردن یعنی داری یاد می‌گیری. ستاره‌ها هم یک‌شبه نمی‌درخشند! یک قدمِ کوچک بردار 🌈",
        "🎯 یک هدفِ کوچک برای امروز بگذار: فقط یک درس، فقط ۱۵ دقیقه. بگو «تایمر ۱۵ دقیقه» تا با هم شروع کنیم ⏱️",
    ];
}
