<?php

namespace App\Services;

use App\Http\Controllers\Teacher\SmartExamController as TeacherExams;
use App\Models\OnlineExam;
use App\Models\OnlineParticipant;
use App\Models\OnlineRoom;
use App\Models\SmartExam;
use App\Models\SmartExamAttempt;
use App\Models\SmartExamQuestion;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * «آزمونِ کلاسی»: اجرای زنده‌ی یک آزمونِ هوشمند در کلاسِ آنلاین.
 *
 * - هم‌گام (sync): همه با هم سؤال‌به‌سؤال؛ زمانِ هر مرحله از started_ms و plan حساب می‌شود
 *   (قطع‌ووصلِ اینترنت یا تازه‌سازیِ صفحه برنامه را به هم نمی‌ریزد).
 * - آزاد (free): هر دانش‌آموز با سرعتِ خودش، هر سؤال زمانِ خودش را دارد و کلِ آزمون سرِ ends_ms بسته می‌شود.
 *
 * پاسخ‌ها در progressِ همان تلاشِ آزمونِ هوشمند جمع می‌شوند و در پایان با SmartExamGrader تصحیح می‌شوند؛
 * پس گزارش‌ها، کارنامه، امتیاز و مرورِ اشتباه‌ها همان آزمونِ هوشمند است.
 */
class OnlineExamService
{
    public const LEAD_MS = 3000;    // «آماده باش!» پیش از سؤالِ اول
    public const REVEAL_MS = 4000;  // نمایشِ جوابِ درست بعد از هر سؤال
    public const GAP_MS = 1200;     // فاصله‌ی کوتاه وقتی جواب نشان داده نمی‌شود
    public const GRACE_MS = 1500;   // جوابی که با تأخیرِ اینترنت می‌رسد

    public function __construct(private SmartExamGrader $grader) {}

    /** زمانِ پیش‌فرضِ هر سؤال بر اساسِ نوعش (ثانیه). */
    public static function defaultSeconds(string $type): int
    {
        return ['tf' => 15, 'mc' => 20, 'blank' => 30, 'desc' => 90][$type] ?? 20;
    }

    /** کشِ سبکِ کلاس (فایل)، فقط وقتی استفاده‌ی دوباره روشن است (در آزمون‌های خودکار خاموش). */
    private static function fastCache(): ?\Illuminate\Contracts\Cache\Repository
    {
        return (float) config('cache.online_reuse', 0.8) > 0 ? OnlineClassService::cache() : null;
    }

    public static function nowMs(): int
    {
        return (int) now()->getTimestampMs();
    }

    /** آزمونِ در جریان یا تمام‌شده‌ای که هنوز روی کلاس است. */
    public function active(OnlineRoom $room): ?OnlineExam
    {
        $id = (int) $room->opt('exam', 0);
        if (! $id || ! OnlineExam::ready()) {
            return null;
        }
        $oe = OnlineExam::where('room_id', $room->id)->find($id);
        if ($oe) {
            // سؤال‌های آزمونِ در جریان عوض نمی‌شوند: یک بار خوانده و برای همه‌ی همگام‌سازی‌ها نگه داشته می‌شوند
            // (کش فقط داده‌ی ساده نگه می‌دارد، نه شیء — مدل‌ها از روی ردیف‌ها دوباره ساخته می‌شوند)
            $store = self::fastCache();
            $raw = $store ? rescue(fn () => $store->remember('oc:exq:' . $oe->id . ':' . $oe->smart_exam_id, 600, function () use ($oe) {
                $e = SmartExam::with('questions')->find($oe->smart_exam_id);

                return $e ? ['e' => $e->getAttributes(), 'q' => $e->questions->map(fn ($q) => $q->getAttributes())->all()] : null;
            }), null, false) : null;
            if (is_array($raw)) {
                $exam = (new SmartExam)->newFromBuilder($raw['e']);
                $exam->setRelation('questions', SmartExamQuestion::hydrate($raw['q']));
            } else {
                $exam = SmartExam::with('questions')->find($oe->smart_exam_id);
            }
            $oe->setRelation('exam', $exam);
        }
        if (! $oe || ! $oe->exam) {
            // آزمون (یا آزمونِ هوشمندش) پاک شده: کلاس روی آن گیر نکند
            $room->setOpts(['exam' => null]);

            return null;
        }

        return $oe;
    }

    // ── شروع ──────────────────────────────────────────────────────────────

    /**
     * @param  array{exam_id?:int, questions?:array, title?:string, mode?:string, seconds?:int, total_min?:int, reveal?:bool, chat_off?:bool, shuffle?:bool}  $d
     */
    public function start(OnlineRoom $room, User $teacher, array $d): OnlineExam
    {
        abort_unless(OnlineExam::ready(), 503, 'جدولِ آزمونِ کلاسی هنوز ساخته نشده است (php artisan migrate).');
        $exam = ! empty($d['exam_id'])
            ? SmartExam::with('questions')->where('teacher_id', $teacher->id)->findOrFail((int) $d['exam_id'])
            : $this->saveClassExam($room, $teacher, (array) ($d['questions'] ?? []), (string) ($d['title'] ?? ''), $d, null, (array) ($d['ctx'] ?? []));
        $qs = $exam->questions->values();
        abort_if($qs->isEmpty(), 422, 'این آزمون سؤالی ندارد.');
        abort_if($qs->count() > 60, 422, 'آزمونِ کلاسی حداکثر ۶۰ سؤال دارد.');

        // آزمونِ قبلیِ همین کلاس (اگر هنوز باز است) تمام شود
        // — اگر تصحیحِ آن خطا بدهد، آزمونِ تازه باز هم شروع می‌شود (کلاس قفل نمی‌شود)
        if ($prev = $this->active($room)) {
            $this->wrapUp($prev);
            $room->refresh();   // گفت‌وگو شاید همین حالا به حالتِ پیش از آزمونِ قبلی برگشته باشد
        }

        $mode = ($d['mode'] ?? 'sync') === 'free' ? 'free' : 'sync';
        $override = (int) ($d['seconds'] ?? 0);
        $rules = $exam->rules ?? [];
        $plan = $qs->map(fn (SmartExamQuestion $q, $i) => ['i' => $i, 'sec' => max(5, min(600,
            $override ?: ((int) $q->time_limit ?: ((int) ($rules['q_seconds'] ?? 0) ?: self::defaultSeconds($q->type)))))])->values();
        if (! empty($d['shuffle']) && $mode === 'sync') {
            $plan = $plan->shuffle()->values();
        }
        $start = self::nowMs() + self::LEAD_MS;
        $sum = (int) $plan->sum('sec');
        $total = (int) ($d['total_min'] ?? 0);
        $ends = $mode === 'free' ? $start + ($total > 0 ? $total * 60000 : (int) ceil($sum * 1.25 / 60 + 1) * 60000) : null;

        $prevChat = (bool) $room->opt('chat', true);
        $oe = OnlineExam::create([
            'room_id' => $room->id, 'smart_exam_id' => $exam->id, 'mode' => $mode, 'status' => 'running',
            'started_ms' => $start, 'ends_ms' => $ends, 'plan' => $plan->all(),
            'settings' => ['reveal' => (bool) ($d['reveal'] ?? true), 'chat_off' => (bool) ($d['chat_off'] ?? false),
                'shuffle' => (bool) ($d['shuffle'] ?? false), 'chat_before' => $prevChat,
                'title' => mb_substr(trim((string) ($d['title'] ?? '')), 0, 150) ?: $exam->title],
        ]);
        // همه‌ی دانش‌آموزانِ حاضر از همین حالا در فهرستِ نظارت باشند
        foreach (OnlineParticipant::with('user')->where('room_id', $room->id)->where('role', 'student')->where('kicked', false)->get() as $p) {
            if ($p->online() && $p->user) {
                $this->attempt($oe, $p->user);
            }
        }
        $room->setOpts(['exam' => $oe->id] + ($oe->opt('chat_off') ? ['chat' => false] : []));

        return $oe;
    }

    /** تنظیماتِ اجرای آزمونِ کلاسی (برای ذخیره در قالب). */
    public static function cleanSettings(array $d): array
    {
        return [
            'mode' => ($d['mode'] ?? 'sync') === 'free' ? 'free' : 'sync',
            'seconds' => max(0, min(600, (int) ($d['seconds'] ?? 0))),
            'total_min' => max(0, min(180, (int) ($d['total_min'] ?? 0))),
            'reveal' => (bool) ($d['reveal'] ?? true), 'chat_off' => (bool) ($d['chat_off'] ?? false),
            'shuffle' => (bool) ($d['shuffle'] ?? false),
        ];
    }

    /**
     * ساخت یا به‌روزرسانیِ یک «آزمونِ کلاسی» (پیش‌نویسِ دیده‌نشده برای بچه‌ها) از سؤال‌های انتخاب‌شده.
     * - $examId آزمونِ «کلاسیِ» همین معلم و هنوز اجرانشده → همان به‌روز می‌شود؛
     * - آزمونِ غیرکلاسی، یا کلاسیِ اجراشده (تا نتیجه‌های قبلی دست نخورند) → نسخه‌ی تازه.
     *
     * @param  array  $ctx  زمینه‌ی درسی (کلاس، درس، فصل، مبحث) برای دسته‌بندیِ سؤال‌ها در بانک
     */
    public function saveClassExam(OnlineRoom $room, User $teacher, array $questions, string $title, array $settings = [],
        ?int $examId = null, array $ctx = [], bool $saved = false): SmartExam
    {
        $qs = TeacherExams::normalizeQuestions($questions);
        abort_if(! $qs, 422, 'هیچ سؤالی انتخاب نشده است.');
        abort_if(count($qs) > 60, 422, 'آزمونِ کلاسی حداکثر ۶۰ سؤال دارد.');
        $exam = $examId ? SmartExam::where('teacher_id', $teacher->id)->where('kind', 'class')->where('status', '!=', 'archived')->find($examId) : null;
        if ($exam && SmartExamAttempt::where('smart_exam_id', $exam->id)->exists()) {
            $exam = null;
        }
        $rules = $exam?->rules ?? ['duration' => 30, 'attempts' => 50, 'show_answer' => true, 'show_result' => true,
            'shuffle' => false, 'one_per_page' => true];
        $set = self::cleanSettings($settings);
        $rules['shuffle_choices'] = $set['shuffle'];
        $rules['class'] = $set;
        if ($saved) {
            $rules['saved'] = true;
        }
        $meta = [];
        if ($ctx) {
            $c = rescue(fn () => \App\Support\Curriculum::resolve($ctx, $teacher), [], false);
            $meta = array_filter(array_intersect_key($c, array_flip(['level', 'grade', 'subject', 'book', 'chapter_id', 'chapter', 'topic'])),
                fn ($v) => $v !== null && $v !== '');
        }
        $data = ['title' => mb_substr(trim($title) ?: ('آزمونِ کلاسی — ' . $room->title), 0, 150), 'rules' => $rules] + $meta;
        if ($exam) {
            $exam->update($data);
        } else {
            $exam = SmartExam::create($data + ['school_id' => $room->school_id ?: (\App\Support\OnlineSpaces::examSchool($room) ?? $teacher->school_id), 'teacher_id' => $teacher->id,
                'kind' => 'class', 'status' => 'draft']);
        }
        app(TeacherExams::class)->syncQuestions($exam, $qs);

        return $exam->load('questions');
    }

    /**
     * عددِ تصادفیِ پایدار برای (آزمون، نفر، چیز): برای هر نفر و هر آزمون متفاوت، ولی در هر درخواست یکسان.
     * (crc32 خطی است و برای شناسه‌های هم‌طول تقریباً یک ترتیب می‌داد؛ sha256 واقعاً پخش می‌کند.)
     */
    private static function seeded(OnlineExam $oe, int $uid, string $what): string
    {
        return hash('sha256', $oe->id . ':' . $uid . ':' . $what);
    }

    /** ترتیبِ سؤال‌ها برای این نفر: آزاد + به‌هم‌ریخته → ترتیبِ جدا برای هر نفر؛ وگرنه همان برنامه. */
    private function orderFor(OnlineExam $oe, int $uid): array
    {
        $keys = array_keys($oe->plan ?? []);
        if ($oe->mode === 'free' && $oe->opt('shuffle')) {
            usort($keys, fn ($a, $b) => strcmp(self::seeded($oe, $uid, 'q' . $a), self::seeded($oe, $uid, 'q' . $b)));
        }

        return $keys;
    }

    /** تلاشِ این دانش‌آموز در این آزمونِ کلاسی (اگر نیست ساخته می‌شود). */
    public function attempt(OnlineExam $oe, User $user): SmartExamAttempt
    {
        $a = SmartExamAttempt::where('online_exam_id', $oe->id)->where('student_id', $user->id)->first();
        if ($a) {
            return $a;
        }
        $n = SmartExamAttempt::where('smart_exam_id', $oe->smart_exam_id)->where('student_id', $user->id)->count();
        $order = collect($this->orderFor($oe, (int) $user->id));

        $a = SmartExamAttempt::create([
            'smart_exam_id' => $oe->smart_exam_id, 'student_id' => $user->id, 'attempt_no' => $n + 1,
            'token' => (string) Str::uuid(), 'token_expires_at' => now()->addHours(3),
            'started_at' => now(), 'status' => 'in_progress', 'online_exam_id' => $oe->id,
            'max_score' => (int) $oe->exam->questions->sum('points'),
            'progress' => ['order' => $order->all(), 'cur' => 0, 'qs' => max(self::nowMs(), (int) $oe->started_ms), 'ans' => [], 'away' => 0],
        ]);
        return $a;
    }

    /**
     * «👻 ثبت نشود» برای یک دانش‌آموز در همین آزمون (فقط معلم).
     * تا آزمون باز است روشن/خاموش می‌شود؛ بعد از تصحیح فقط «باطل» می‌شود (امتیازِ داده‌شده پس گرفته می‌شود).
     *
     * @return array{on: bool, voided?: int}
     */
    public function shadow(OnlineExam $oe, int $studentId, bool $on): array
    {
        abort_unless(ShadowService::ready('smart_exam_attempts'), 422, 'اول به‌روزرسانیِ پایگاه‌داده (migrate) را اجرا کنید.');
        $a = SmartExamAttempt::where('online_exam_id', $oe->id)->where('student_id', $studentId)->first();
        if (! $a) {
            abort_if(! $on, 422);
            abort_if($oe->status === 'ended', 422, 'این دانش‌آموز در آزمون شرکت نکرده است.');
            $user = User::find($studentId);
            abort_unless($user, 404);
            $a = $this->attempt($oe, $user);
        }
        $graded = ! in_array($a->status, ['in_progress', 'grading'], true);
        $out = ['on' => $on];
        if ($graded) {
            abort_if(! $on, 422, 'نمره‌ی باطل‌شده دوباره ثبت نمی‌شود.');
            $out['voided'] = (bool) $a->shadow ? 0 : ShadowService::voidExam($a);
        } else {
            $a->forceFill(['shadow' => $on])->save();
        }
        if ($oe->status === 'ended') {
            $this->storeFinal($oe);
        }

        return $out;
    }

    // ── زمان‌بندی ─────────────────────────────────────────────────────────

    /** «اکنونِ» آزمون: هنگامِ مکث، زمان می‌ایستد. */
    private function clock(OnlineExam $oe, ?int $now = null): int
    {
        return $oe->status === 'paused' && $oe->paused_ms ? (int) $oe->paused_ms : ($now ?? self::nowMs());
    }

    /**
     * هم‌گام: مرحله‌ی فعلی.
     *
     * @return array{phase:string,k:int,from:int,ends:int}
     */
    public function timeline(OnlineExam $oe, ?int $now = null): array
    {
        $plan = $oe->plan;
        $n = count($plan);
        if ($oe->status === 'ended') {
            return ['phase' => 'end', 'k' => $n, 'from' => 0, 'ends' => 0];
        }
        $t = $this->clock($oe, $now);
        $at = (int) $oe->started_ms;
        if ($t < $at) {
            return ['phase' => 'ready', 'k' => 0, 'from' => $at - self::LEAD_MS, 'ends' => $at];
        }
        if ($oe->mode === 'free') {
            return $t < (int) $oe->ends_ms
                ? ['phase' => 'question', 'k' => 0, 'from' => $at, 'ends' => (int) $oe->ends_ms]
                : ['phase' => 'end', 'k' => $n, 'from' => (int) $oe->ends_ms, 'ends' => (int) $oe->ends_ms];
        }
        $gap = $oe->opt('reveal', true) ? self::REVEAL_MS : self::GAP_MS;
        foreach ($plan as $k => $step) {
            $q = (int) $step['sec'] * 1000;
            if ($t < $at + $q) {
                return ['phase' => 'question', 'k' => $k, 'from' => $at, 'ends' => $at + $q];
            }
            $at += $q;
            if ($t < $at + $gap) {
                return ['phase' => 'reveal', 'k' => $k, 'from' => $at, 'ends' => $at + $gap];
            }
            $at += $gap;
        }

        return ['phase' => 'end', 'k' => $n, 'from' => $at, 'ends' => $at];
    }

    /** آزاد: جلو بردنِ دانش‌آموزی که وقتِ سؤالش تمام شده (حتی اگر صفحه‌اش بسته بوده). */
    private function advance(OnlineExam $oe, array $pr, int $now): array
    {
        $order = $pr['order'] ?? [];
        while (($pr['cur'] ?? 0) < count($order)) {
            $sec = (int) ($oe->plan[$order[$pr['cur']]]['sec'] ?? 20);
            $deadline = (int) $pr['qs'] + $sec * 1000 + self::GRACE_MS;
            if ($now <= $deadline) {
                break;
            }
            $pr['qs'] = $deadline;
            $pr['cur']++;
        }

        return $pr;
    }

    // ── پاسخ ─────────────────────────────────────────────────────────────

    /** پاسخِ یک دانش‌آموز به سؤالِ kام. پاسخِ اول قطعی است؛ دیر یا بی‌جا رد می‌شود. */
    public function answer(OnlineExam $oe, User $user, int $k, mixed $value, bool $skip = false): array
    {
        abort_if($oe->status === 'ended', 423, 'آزمون تمام شده است.');
        abort_if($oe->status === 'paused', 423, 'معلم آزمون را چند لحظه نگه داشته است.');
        $now = self::nowMs();
        $value = is_string($value) ? mb_substr(trim($value), 0, 300) : (is_scalar($value) ? (string) $value : null);

        return DB::transaction(function () use ($oe, $user, $k, $value, $skip, $now) {
            $a = $this->attempt($oe, $user);
            $a = SmartExamAttempt::whereKey($a->id)->lockForUpdate()->first();
            abort_if($a->status !== 'in_progress', 423, 'پاسخ‌هایت ثبت شده است.');
            $pr = $a->progress ?? [];
            $pr += ['order' => $this->orderFor($oe, (int) $user->id), 'cur' => 0, 'qs' => (int) $oe->started_ms, 'ans' => [], 'away' => 0];

            if ($oe->mode === 'sync') {
                $tl = $this->timeline($oe, $now);
                $late = $tl['phase'] === 'reveal' && $tl['k'] === $k && $now <= $tl['from'] + self::GRACE_MS;
                abort_unless(($tl['phase'] === 'question' && $tl['k'] === $k) || $late, 423, 'وقتِ این سؤال تمام شده است.');
                $from = $this->questionStart($oe, $k);
            } else {
                abort_if($now >= (int) $oe->ends_ms + self::GRACE_MS, 423, 'وقتِ آزمون تمام شده است.');
                $pr = $this->advance($oe, $pr, $now);
                abort_unless(($pr['order'][$pr['cur']] ?? null) === $k, 409, 'وقتِ این سؤال تمام شده است.');
                $from = (int) $pr['qs'];
            }
            $i = (int) $oe->plan[$k]['i'];
            if (! $skip && ! isset($pr['ans'][$i]) && $value !== null && $value !== '') {
                $q = $oe->exam->questions->values()[$i];
                $pr['ans'][$i] = ['v' => $value, 'ok' => SmartExamGrader::check($q, $value), 'ms' => max(0, $now - $from)];
            }
            if ($oe->mode === 'free') {
                $pr['cur']++;
                $pr['qs'] = $now;
            }
            $a->forceFill(['progress' => $pr])->save();

            return ['ok' => true, 'mine' => $pr['ans'][$i]['v'] ?? null];
        });
    }

    /** هم‌گام: لحظه‌ی شروعِ سؤالِ kام. */
    private function questionStart(OnlineExam $oe, int $k): int
    {
        $gap = $oe->opt('reveal', true) ? self::REVEAL_MS : self::GAP_MS;
        $at = (int) $oe->started_ms;
        foreach ($oe->plan as $j => $step) {
            if ($j === $k) {
                break;
            }
            $at += (int) $step['sec'] * 1000 + $gap;
        }

        return $at;
    }

    /** بیرون رفتن از صفحه (به معلم نشان داده می‌شود). */
    public function away(OnlineExam $oe, User $user): void
    {
        if ($oe->status === 'ended') {
            return;
        }
        DB::transaction(function () use ($oe, $user) {
            $a = SmartExamAttempt::where('online_exam_id', $oe->id)->where('student_id', $user->id)->lockForUpdate()->first();
            if ($a && $a->status === 'in_progress') {
                $pr = $a->progress ?? [];
                $pr['away'] = (int) ($pr['away'] ?? 0) + 1;
                $a->forceFill(['progress' => $pr])->save();
            }
        });
    }

    // ── فرمان‌های معلم ─────────────────────────────────────────────────────

    public function control(OnlineExam $oe, string $action): void
    {
        $now = self::nowMs();
        if ($action === 'end') {
            // فوری: تصحیح در همگام‌سازی‌های بعدی پخش می‌شود (هر دانش‌آموز مالِ خودش)
            $this->finish($oe, false);

            return;
        }
        if ($action === 'close') {
            // اول کلاس آزاد شود؛ تصحیح (اگر هنوز مانده) بعد — و خطایش «بستن» را نمی‌شکند
            $oe->room()->first()?->setOpts(['exam' => null]);
            $this->wrapUp($oe);

            return;
        }
        abort_if($oe->status === 'ended', 423, 'آزمون تمام شده است.');
        DB::transaction(function () use ($oe, $action, $now) {
            $oe->refresh();
            switch ($action) {
                case 'pause':
                    if ($oe->status === 'running') {
                        $oe->forceFill(['status' => 'paused', 'paused_ms' => $now])->save();
                    }
                    break;
                case 'resume':
                    if ($oe->status === 'paused') {
                        $d = max(0, $now - (int) $oe->paused_ms);
                        $oe->forceFill(['status' => 'running', 'paused_ms' => null, 'started_ms' => (int) $oe->started_ms + $d,
                            'ends_ms' => $oe->ends_ms ? (int) $oe->ends_ms + $d : null])->save();
                        if ($oe->mode === 'free') {
                            $this->shiftStudents($oe, $d);
                        }
                    }
                    break;
                case 'next':
                    abort_unless($oe->mode === 'sync' && $oe->status === 'running', 422);
                    $tl = $this->timeline($oe, $now);
                    if (in_array($tl['phase'], ['ready', 'question', 'reveal'], true)) {
                        $oe->forceFill(['started_ms' => (int) $oe->started_ms - max(0, $tl['ends'] - $now)])->save();
                    }
                    break;
                case 'extend':
                    if ($oe->mode === 'free') {
                        $oe->forceFill(['ends_ms' => (int) $oe->ends_ms + 30000])->save();
                        $this->shiftStudents($oe, 30000);
                    } elseif (($tl = $this->timeline($oe, $now))['phase'] === 'question') {
                        // فقط همین سؤال طولانی‌تر می‌شود (سؤال‌های بعدی هم به همان اندازه عقب می‌روند)
                        $plan = $oe->plan;
                        $plan[$tl['k']]['sec'] = (int) $plan[$tl['k']]['sec'] + 30;
                        $oe->forceFill(['plan' => $plan])->save();
                    }
                    break;
            }
        });
    }

    /** آزاد: زمانِ سؤالِ فعلیِ همه جلو برود (ادامه بعد از مکث، یا «+۳۰ ثانیه»). */
    private function shiftStudents(OnlineExam $oe, int $d): void
    {
        foreach (SmartExamAttempt::where('online_exam_id', $oe->id)->where('status', 'in_progress')->lockForUpdate()->get() as $a) {
            $pr = $a->progress ?? [];
            if (isset($pr['qs'])) {
                $pr['qs'] = (int) $pr['qs'] + $d;
                $a->forceFill(['progress' => $pr])->save();
            }
        }
    }

    /**
     * پایانِ آزمون — فقط یک بار (حتی با چند درخواستِ هم‌زمان).
     *
     * ترتیب مهم است: اول آزمون «تمام‌شده» و گفت‌وگو آزاد می‌شود، بعد تصحیح.
     * اگر تصحیح نیمه‌کاره بماند (زمانِ PHP تمام شود یا خطا بدهد) کلاس قفل نمی‌ماند؛
     * باقی‌مانده را همگام‌سازی‌های بعدی (خودِ دانش‌آموز یا معلم) تصحیح می‌کنند.
     *
     * @param  bool  $gradeAll  false: فقط پایان (از همگام‌سازیِ یک دانش‌آموز) — تصحیح پخش می‌شود
     */
    public function finish(OnlineExam $oe, bool $gradeAll = true): void
    {
        if (! OnlineExam::whereKey($oe->id)->where('xp_done', false)->update(['xp_done' => true, 'status' => 'ended'])) {
            $oe->refresh();

            return;
        }
        @ignore_user_abort(true);
        @set_time_limit(120);
        $oe->forceFill(['xp_done' => true, 'status' => 'ended'])->syncOriginalAttributes(['xp_done', 'status']);

        $away = [];
        foreach (SmartExamAttempt::where('online_exam_id', $oe->id)->get(['id', 'student_id', 'progress']) as $a) {
            $away[$a->student_id] = (int) (($a->progress ?? [])['away'] ?? 0);
        }
        $this->mergeSettings($oe, ['away' => $away]);
        // گفت‌وگو به حالتِ پیش از آزمون برمی‌گردد
        if ($oe->opt('chat_off')) {
            rescue(fn () => $oe->room()->first()?->setOpts(['chat' => (bool) $oe->opt('chat_before', true)]), null, true);
        }
        $this->storeFinal($oe);
        if ($gradeAll) {
            $this->gradePending($oe);
        }
    }

    /**
     * کنار گذاشتنِ آزمون (بستن/آزمونِ تازه): پایانِ فوری + تصحیحِ هر چه مانده — بی‌آنکه خطایش چیزی را قفل کند.
     *
     * تصحیحِ باقی‌مانده (در کلاسِ بزرگ چند ثانیه) پس از فرستادنِ پاسخ انجام می‌شود
     * تا «بستن» / «آزمونِ تازه» معطلِ آن نماند و مرورگرِ معلم به مهلت نخورد.
     */
    private function wrapUp(OnlineExam $oe): void
    {
        rescue(fn () => $this->finish($oe, false), null, true);
        $id = $oe->id;
        \Illuminate\Support\defer(function () use ($id) {
            @ignore_user_abort(true);
            @set_time_limit(180);
            rescue(fn () => ($e = OnlineExam::find($id)) ? $this->gradePending($e) : 0, null, true);
        });
    }

    /**
     * تلاش‌های تصحیح‌نشده‌ی یک آزمونِ تمام‌شده را تصحیح می‌کند (هر کدام فقط یک بار).
     * «grading»ی که بیش از ۲ دقیقه مانده (درخواستی که وسطِ کار قطع شده) دوباره برداشته می‌شود.
     *
     * @return int  تعدادِ تصحیح‌شده‌ها
     */
    public function gradePending(OnlineExam $oe, ?int $limit = null, ?int $studentId = null): int
    {
        $exam = $oe->exam()->with('questions', 'teacher')->first();
        if (! $exam) {
            return 0;
        }
        $stale = now()->subMinutes(2);
        $q = SmartExamAttempt::with('student')->where('online_exam_id', $oe->id)
            ->where(fn ($w) => $w->where('status', 'in_progress')->orWhere(fn ($g) => $g->where('status', 'grading')->where('updated_at', '<', $stale)));
        if ($studentId) {
            $q->where('student_id', $studentId);
        }
        $done = 0;
        foreach ($q->orderBy('id')->limit($limit ?? 1000)->get() as $a) {
            // ادعای اتمیِ همین یک نفر
            if (! SmartExamAttempt::whereKey($a->id)->where('status', $a->status)->where('updated_at', $a->updated_at)->update(['status' => 'grading', 'updated_at' => now()])) {
                continue;
            }
            if (! $a->student) {
                SmartExamAttempt::whereKey($a->id)->update(['status' => 'completed', 'finished_at' => now()]);

                continue;
            }
            $pr = $a->progress ?? [];
            $given = collect($pr['ans'] ?? [])->map(fn ($x) => $x['v'] ?? null)->all();
            $sec = (int) round(collect($pr['ans'] ?? [])->sum('ms') / 1000);
            try {
                $this->grader->finalize($exam, $a, $a->student, $given, $sec, '📝 آزمونِ کلاسی — ');
            } catch (\Throwable $e) {
                report($e);
                // گیر نکند: معلم می‌تواند از گزارشِ آزمون دستی بررسی کند
                SmartExamAttempt::whereKey($a->id)->update(['status' => 'needs_review', 'finished_at' => now()]);
            }
            $done++;
        }
        if ($done) {
            $this->storeFinal($oe);
        }

        return $done;
    }

    /** نتیجه‌ی پایانی یک بار حساب و ذخیره می‌شود؛ همگام‌سازی‌ها فقط همین را می‌خوانند. */
    private function storeFinal(OnlineExam $oe): array
    {
        $rank = $this->ranking($oe);
        $wait = SmartExamAttempt::where('online_exam_id', $oe->id)->whereIn('status', ['in_progress', 'grading'])->count();
        $ids = SmartExamAttempt::where('online_exam_id', $oe->id)->pluck('id');
        $byQ = \App\Models\SmartExamAnswer::whereIn('attempt_id', $ids)->whereNotNull('correct')->get(['q_index', 'correct'])->groupBy('q_index');
        $hard = $byQ->map(fn ($g, $i) => ['i' => (int) $i, 'pct' => (int) round(100 * $g->where('correct', true)->count() / max(1, $g->count()))])
            ->sortBy('pct')->first();
        $prompt = '';
        if ($hard) {
            $oe->loadMissing('exam.questions');
            $prompt = (string) ($oe->exam?->questions->values()[$hard['i']]->prompt ?? '');
        }
        $final = ['rank' => $rank->where('sh', false)->values()->all(), 'shadow' => $rank->where('sh', true)->values()->all(), 'wait' => $wait,
            'hardest' => $hard ? ['prompt' => mb_substr($prompt, 0, 120), 'pct' => $hard['pct']] : null];
        $this->mergeSettings($oe, ['final' => $final]);

        return $final;
    }

    /** نوشتنِ چند کلید در settings بدونِ پاک کردنِ نوشته‌ی هم‌زمانِ دیگران. */
    private function mergeSettings(OnlineExam $oe, array $add): void
    {
        DB::transaction(function () use ($oe, $add) {
            $row = OnlineExam::whereKey($oe->id)->lockForUpdate()->first();
            $settings = array_merge($row?->settings ?? [], $add);
            OnlineExam::whereKey($oe->id)->update(['settings' => json_encode($settings, JSON_UNESCAPED_UNICODE)]);
            $oe->forceFill(['settings' => $settings])->syncOriginalAttributes(['settings']);
        });
    }

    /** نتیجه‌ی ذخیره‌شده؛ اگر کهنه است (کسی در این میان تصحیح شده) از نو. */
    private function final(OnlineExam $oe): array
    {
        $f = $oe->opt('final');
        if (! is_array($f) || ! isset($f['rank'])) {
            return $this->storeFinal($oe);
        }
        if ((int) ($f['wait'] ?? 0) > 0) {
            $wait = SmartExamAttempt::where('online_exam_id', $oe->id)->whereIn('status', ['in_progress', 'grading'])->count();
            if ($wait !== (int) $f['wait']) {
                return $this->storeFinal($oe);
            }
        }

        return $f;
    }

    /** اگر زمان تمام شده (یا در حالتِ آزاد همه تمام کرده‌اند) آزمون بسته شود. */
    private function settle(OnlineExam $oe, bool $gradeAll): void
    {
        if ($oe->status === 'ended') {
            return;
        }
        $now = self::nowMs();
        if ($this->timeline($oe, $now)['phase'] === 'end' && $oe->status !== 'paused') {
            $this->finish($oe, $gradeAll);

            return;
        }
        if ($oe->mode === 'free' && $oe->status === 'running' && $now > (int) $oe->started_ms) {
            // «همه تمام کرده‌اند؟» — برای کلاسِ بزرگ، حداکثر یک بار در ثانیه (نه در همگام‌سازیِ هر نفر)
            $store = self::fastCache();
            if ($store && ! rescue(fn () => $store->add('oc:exs:' . $oe->id . ':' . intdiv($now, 1000), 1, 5), true, false)) {
                return;
            }
            $rows = SmartExamAttempt::where('online_exam_id', $oe->id)->get(['id', 'progress', 'status']);
            $left = $rows->contains(fn ($a) => $a->status === 'in_progress'
                && ($this->advance($oe, $a->progress ?? [], $now)['cur'] ?? 0) < count($oe->plan));
            if ($rows->isNotEmpty() && ! $left) {
                $this->finish($oe, $gradeAll);
            }
        }
    }

    // ── داده برای صفحه‌ی کلاس ───────────────────────────────────────────────

    /** آنچه هر نفر در هر همگام‌سازی می‌گیرد (دانش‌آموز: فقط سؤالِ خودش، بدونِ جواب). */
    public function payload(OnlineRoom $room, OnlineParticipant $p): ?array
    {
        $oe = $this->active($room);
        if (! $oe || ! $oe->exam) {
            return null;
        }
        $user = $p->user ?? User::find($p->user_id);
        $mod = in_array($p->role, ['host', 'observer'], true);
        // پایانی که در همگام‌سازیِ یک دانش‌آموز رخ دهد کسی را منتظرِ تصحیحِ همه نگه نمی‌دارد
        $this->settle($oe, false);
        if ($oe->status === 'ended') {
            // تصحیحِ پخش‌شده: هر دانش‌آموز تلاشِ خودش را، معلم هر بار چند نفرِ باقی‌مانده را
            // (دانش‌آموز: اول مالِ خودش، وگرنه یکی از جامانده‌ها — تا رتبه‌بندی زود کامل شود)
            rescue(fn () => $mod ? ($p->role === 'host' ? $this->gradePending($oe, 5) : 0)
                : ($this->gradePending($oe, 1, $user->id) ?: $this->gradePending($oe, 1)), null, true);
        }
        $now = self::nowMs();
        $tl = $this->timeline($oe, $now);
        $qs = $oe->exam->questions->values();
        $base = [
            'id' => $oe->id, 'exam_id' => $oe->smart_exam_id, 'title' => $oe->opt('title', $oe->exam->title), 'mode' => $oe->mode,
            'status' => $oe->status, 'phase' => $tl['phase'], 'k' => $tl['k'], 'n' => count($oe->plan), 'ends' => $tl['ends'],
            'dur' => max(0, $tl['ends'] - $tl['from']), 'now' => $now,
            'end_all' => $oe->ends_ms ? (int) $oe->ends_ms : null, 'reveal_on' => (bool) $oe->opt('reveal', true),
            'paused' => $oe->status === 'paused',
        ];

        return array_merge($base, $mod ? $this->monitor($oe, $tl, $qs) : $this->forStudent($oe, $tl, $qs, $user));
    }

    private function forStudent(OnlineExam $oe, array $tl, Collection $qs, User $user): array
    {
        if ($oe->status === 'ended') {
            return ['result' => $this->resultOf($oe, $user)];
        }
        $a = SmartExamAttempt::where('online_exam_id', $oe->id)->where('student_id', $user->id)->first()
            ?? ($tl['phase'] !== 'end' ? $this->attempt($oe, $user) : null);
        $pr = $a?->progress ?? [];
        $ans = $pr['ans'] ?? [];
        $out = ['answered' => count($ans)];
        if ($oe->mode === 'free') {
            $pr = $this->advance($oe, $pr + ['order' => $this->orderFor($oe, (int) $user->id), 'cur' => 0, 'qs' => (int) $oe->started_ms], $this->clock($oe));
            $cur = (int) ($pr['cur'] ?? 0);
            if ($tl['phase'] === 'ready') {
                return $out;
            }
            if ($cur >= count($oe->plan)) {
                return $out + ['phase' => 'done'];
            }
            $k = (int) $pr['order'][$cur];

            return $out + ['phase' => 'question', 'k' => $k, 'pos' => $cur, 'dur' => (int) $oe->plan[$k]['sec'] * 1000,
                'ends' => min((int) $oe->ends_ms, (int) $pr['qs'] + (int) $oe->plan[$k]['sec'] * 1000),
                'q' => $this->question($oe, $qs[(int) $oe->plan[$k]['i']], $user, (int) $oe->plan[$k]['i'])];
        }
        if (! in_array($tl['phase'], ['question', 'reveal'], true)) {
            return $out;
        }
        $i = (int) $oe->plan[$tl['k']]['i'];
        $q = $qs[$i];
        $mine = $ans[$i] ?? null;
        $out += ['pos' => $tl['k'], 'q' => $this->question($oe, $q, $user, $i), 'mine' => $mine['v'] ?? null];
        if ($tl['phase'] === 'reveal' && $oe->opt('reveal', true)) {
            $out['reveal'] = ['correct' => SmartExamGrader::correctValue($q), 'ok' => $mine['ok'] ?? null,
                'counts' => $this->counts($oe, $i), 'explanation' => $q->explanation];
        }

        return $out;
    }

    /** سؤال برای دانش‌آموز: بدونِ جوابِ درست؛ ترتیبِ گزینه‌ها برای هر نفر ثابت ولی متفاوت (اگر خواسته شده). */
    private function question(OnlineExam $oe, SmartExamQuestion $q, User $user, int $i): array
    {
        $choices = collect($q->choices ?? [])->map(fn ($c) => (string) ($c['value'] ?? ''))->filter(fn ($v) => $v !== '')->values();
        // تیکِ «به‌هم‌ریخته»ی همین اجرا (نه تنظیمِ قالبِ ذخیره‌شده)
        if ($q->type === 'mc' && $oe->opt('shuffle')) {
            $choices = $choices->sortBy(fn ($v) => self::seeded($oe, (int) $user->id, 'c' . $i . ':' . $v))->values();
        }

        return ['i' => $i, 'type' => $q->type, 'prompt' => $q->prompt, 'media' => \App\Support\QuestionMedia::url($q->media_path),
            'choices' => $choices->all(), 'points' => (int) $q->points];
    }

    /** چند نفر کدام گزینه را زده‌اند (برای نمایشِ نتیجه‌ی هر سؤال). */
    private function counts(OnlineExam $oe, int $i): array
    {
        // در «نمایشِ جواب» همه‌ی بچه‌ها هم‌زمان می‌پرسند: یک بار در ثانیه حساب می‌شود
        $store = self::fastCache();

        return $store ? $store->remember('oc:exc:' . $oe->id . ':' . $i . ':' . intdiv(self::nowMs(), 1000), 5, fn () => $this->countsNow($oe, $i))
            : $this->countsNow($oe, $i);
    }

    private function countsNow(OnlineExam $oe, int $i): array
    {
        $out = [];
        foreach (SmartExamAttempt::where('online_exam_id', $oe->id)->pluck('progress') as $pr) {
            $v = $pr['ans'][$i]['v'] ?? ($pr['ans'][(string) $i]['v'] ?? null);
            if ($v !== null) {
                $out[$v] = ($out[$v] ?? 0) + 1;
            }
        }

        return $out;
    }

    /** نظارتِ معلم: هر دانش‌آموز + سؤالِ فعلی با جواب و آمار + خلاصه‌ی پایان. */
    private function monitor(OnlineExam $oe, array $tl, Collection $qs): array
    {
        $now = $this->clock($oe);
        $attempts = SmartExamAttempt::with('student:id,name')->where('online_exam_id', $oe->id)->get();
        $online = OnlineParticipant::where('room_id', $oe->room_id)->where('role', 'student')->get()->keyBy('user_id');
        $n = count($oe->plan);
        $rows = $attempts->map(function ($a) use ($oe, $now, $n, $online) {
            $pr = $a->progress ?? [];
            $ans = collect($pr['ans'] ?? []);
            $pos = $oe->mode === 'free' && $a->status === 'in_progress'
                ? (int) ($this->advance($oe, $pr + ['order' => $this->orderFor($oe, (int) $a->student_id), 'cur' => 0, 'qs' => (int) $oe->started_ms], $now)['cur'] ?? 0) : null;

            return ['id' => (int) $a->student_id, 'name' => $a->student?->name ?? '—', 'online' => (bool) $online[$a->student_id]?->online(),
                'answered' => $ans->count(), 'correct' => $ans->where('ok', true)->count(),
                'pos' => $pos, 'done' => $a->status !== 'in_progress' || ($pos !== null && $pos >= $n),
                'away' => (int) ($pr['away'] ?? ($oe->opt('away')[$a->student_id] ?? 0)),
                'score' => $a->status !== 'in_progress' ? (int) $a->score : null, 'max' => (int) $a->max_score,
                'sec' => (int) $a->duration_sec, 'shadow' => ShadowService::is($a)];
        })->sortBy([['correct', 'desc'], ['name', 'asc']])->values();

        $out = ['rows' => $rows];
        if ($oe->mode === 'sync' && in_array($tl['phase'], ['question', 'reveal'], true)) {
            $i = (int) $oe->plan[$tl['k']]['i'];
            $q = $qs[$i];
            $out['q'] = ['i' => $i, 'type' => $q->type, 'prompt' => $q->prompt, 'media' => \App\Support\QuestionMedia::url($q->media_path),
                'choices' => collect($q->choices ?? [])->map(fn ($c) => (string) ($c['value'] ?? ''))->values()->all(),
                'correct' => SmartExamGrader::correctValue($q), 'counts' => $this->counts($oe, $i),
                'answered' => $attempts->filter(fn ($a) => isset(($a->progress['ans'] ?? [])[$i]))->count()];
        }
        if ($oe->status === 'ended') {
            $out['summary'] = $this->summary($oe);
        }

        return $out;
    }

    /** نتیجه‌ی پایانی برای یک دانش‌آموز (از نتیجه‌ی ذخیره‌شده؛ بدونِ کوئریِ سنگین). */
    private function resultOf(OnlineExam $oe, User $user): ?array
    {
        $f = $this->final($oe);
        $rank = collect($f['rank'] ?? []);
        // «👻»: برای خودش، جدول طوری چیده می‌شود که انگار او هم شمرده شده (بقیه او را نمی‌بینند)
        $mine = collect($f['shadow'] ?? [])->first(fn ($r) => (int) $r['id'] === (int) $user->id);
        if ($mine) {
            $rank = $rank->push($mine)->sortBy([['score', 'desc'], ['sec', 'asc']])->values();
        }
        $rank = $rank->map(fn ($r) => collect($r)->except('sh')->all());
        $at = $rank->search(fn ($r) => (int) $r['id'] === (int) $user->id);
        if ($at === false) {
            // هنوز تصحیح نشده؟ («⏳ در حالِ تصحیح…»)؛ اگر اصلاً شرکت نکرده null
            return SmartExamAttempt::where('online_exam_id', $oe->id)->where('student_id', $user->id)->whereIn('status', ['in_progress', 'grading'])->exists()
                ? ['grading' => true] : null;
        }

        if ((int) ($f['wait'] ?? 0) > 0) {
            // هنوز برگه‌ی چند نفر تصحیح نشده: نمره‌ی خودش آری، رتبه‌ی ناقص نه
            return $rank[$at] + ['ranking' => 'pending'];
        }

        return $rank[$at] + ['place' => $at + 1, 'of' => $rank->count(),
            'top' => $rank->take(3)->map(fn ($r) => ['name' => $r['name'], 'score' => $r['score'], 'max' => $r['max']])->values()->all()];
    }

    /** ردیف‌ها به ترتیب: نمره (فقط درستی)، و در نمره‌ی برابر آن‌که زودتر جواب داده. */
    private function ranking(OnlineExam $oe): Collection
    {
        return SmartExamAttempt::with('student:id,name')->withCount(['answers as correct_n' => fn ($q) => $q->where('correct', true)])
            ->where('online_exam_id', $oe->id)->whereNotIn('status', ['in_progress', 'grading'])->get()
            ->map(fn ($a) => ['id' => (int) $a->student_id, 'name' => $a->student?->name ?? '—', 'score' => (int) $a->score,
                'max' => (int) $a->max_score, 'pending' => $a->status === 'needs_review', 'sec' => (int) $a->duration_sec,
                'correct' => (int) $a->correct_n, 'sh' => ShadowService::is($a)])
            ->sortBy([['score', 'desc'], ['sec', 'asc']])->values();
    }

    private function summary(OnlineExam $oe): array
    {
        $f = $this->final($oe);
        $rank = collect($f['rank'] ?? []);
        $max = max(1, (int) ($rank->first()['max'] ?? 1));

        return [
            'count' => $rank->count(),
            'wait' => (int) ($f['wait'] ?? 0),
            'avg' => $rank->isEmpty() ? 0 : (int) round(100 * $rank->avg('score') / $max),
            'top' => $rank->take(3)->values()->all(),
            'hardest' => $f['hardest'] ?? null,
            'shadow' => collect($f['shadow'] ?? [])->map(fn ($r) => ['name' => $r['name'], 'score' => $r['score'], 'max' => $r['max']])->values()->all(),
            'report' => route('teacher.smart.report', $oe->smart_exam_id),
        ];
    }

    /** برای گزارشِ کلاس: هر آزمونِ کلاسیِ این کلاس با نمره‌ی هر نفر. */
    public function reportFor(OnlineRoom $room): array
    {
        if (! OnlineExam::ready()) {
            return [];
        }

        return OnlineExam::with('exam:id,title')->where('room_id', $room->id)->where('status', 'ended')->orderBy('id')->get()
            ->map(fn ($oe) => ['id' => $oe->id, 'title' => $oe->opt('title', $oe->exam?->title), 'mode' => $oe->mode,
                'report' => route('teacher.smart.report', $oe->smart_exam_id),
                'rows' => $this->ranking($oe)->map(fn ($r) => ['name' => $r['name'], 'score' => $r['score'], 'max' => $r['max'],
                    'pending' => $r['pending'], 'shadow' => $r['sh']])->values()])->values()->all();
    }
}
