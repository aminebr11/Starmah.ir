<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\Classroom;
use App\Models\SmartExam;
use App\Models\SmartExamAnswer;
use App\Models\SmartExamAttempt;
use App\Models\SmartExamReward;
use App\Models\User;
use App\Services\SmartExamAnalyticsService;
use App\Support\Jalali;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/** آزمایشگاه هوشمند آزمون — سمت دانش‌آموز (اجرای امنِ آزمون + تلاش‌های مستقل). */
class SmartExamController extends Controller
{
    /** آزمون‌هایی که این دانش‌آموز مجاز به دیدن آن‌هاست. */
    private function visibleFor(User $user)
    {
        $classroomIds = $user->classrooms()->pluck('classrooms.id');
        $teacherIds = Classroom::whereIn('id', $classroomIds)->pluck('teacher_id')->filter()->unique();

        return SmartExam::whereIn('teacher_id', $teacherIds)
            ->where('status', 'published')
            ->with(['targets', 'questions'])
            ->withCount('questions')
            ->get()
            ->filter(fn ($e) => $this->targeted($e, $user, $classroomIds));
    }

    private function targeted(SmartExam $exam, User $user, $classroomIds): bool
    {
        if ($exam->targets->isEmpty()) {
            // بدون هدفِ صریح → همه‌ی دانش‌آموزانِ کلاسِ همان معلم
            return true;
        }
        return $exam->targets->contains(fn ($t) => $t->student_id === $user->id)
            || $exam->targets->contains(fn ($t) => $t->theme_id && $t->theme_id === $user->theme_id)
            || $exam->targets->contains(fn ($t) => $t->classroom_id && $classroomIds->contains($t->classroom_id));
    }

    public function index(Request $request): Response
    {
        $user = $request->user();
        $exams = $this->visibleFor($user);
        $all = SmartExamAttempt::where('student_id', $user->id)->whereIn('smart_exam_id', $exams->pluck('id'))->get();
        // ارسالی که هرگز نرسید (اینترنتِ قطع، بستنِ گوشی): بعد از پایانِ مهلت، جواب‌های ذخیره‌شده خودکار ثبت می‌شود
        foreach ($all->where('status', 'in_progress') as $a) {
            $pr = $a->progress ?? [];
            if (! $a->online_exam_id && ($pr['v'] ?? 0) >= SmartExamAttempt::PROGRESS_V && $a->token_expires_at?->isPast() && self::given($pr)) {
                rescue(fn () => $this->finish($exams->firstWhere('id', $a->smart_exam_id), $a, $user, self::given($pr)), null, true);
                $a->refresh();
            }
        }
        $attempts = $all->groupBy('smart_exam_id');

        $cards = $exams->map(function ($e) use ($attempts) {
            $mine = $attempts->get($e->id) ?? collect();
            $best = $mine->where('status', 'completed')->sortByDesc('score')->first();
            $lastDone = $mine->whereIn('status', ['completed', 'needs_review'])->sortByDesc('id')->first();
            $inProgress = $mine->firstWhere('status', 'in_progress');
            $rules = $e->rules ?? [];
            $maxAttempts = (int) ($rules['attempts'] ?? 1);
            $completedCount = $mine->whereIn('status', SmartExamAttempt::DONE)->count();
            $live = $e->isLive();
            $notYet = $e->opens_at && now()->lessThan($e->opens_at); // زمان‌بندی‌شده برای آینده
            $status = ! $live
                ? ($e->closes_at && now()->greaterThan($e->closes_at) ? 'expired' : ($notYet ? 'scheduled' : 'locked'))
                : ($inProgress ? 'in_progress' : ($completedCount ? 'done' : 'new'));
            return [
                'id' => $e->id, 'title' => $e->title, 'subject' => $e->subject, 'topic' => $e->topic,
                'grade' => $e->grade, 'kind' => $e->kind, 'adaptive' => $e->adaptive,
                'count' => $e->questions_count, 'duration' => $rules['duration'] ?? null,
                'status' => $status,
                'attemptsLeft' => max(0, $maxAttempts - $completedCount),
                'lastScore' => $best?->score, 'lastMax' => $best?->max_score,
                'lastAttemptId' => $lastDone?->id,
                'published' => $e->publishedOnJalali(),
                'opens' => $notYet ? Jalali::format($e->opens_at, true) : null,
                'closes' => $e->closes_at ? Jalali::format($e->closes_at, true) : null,
                'showResult' => (bool) ($rules['show_result'] ?? true),
            ];
        })->sortBy(fn ($c) => ['in_progress' => 0, 'new' => 1, 'done' => 2, 'locked' => 3, 'expired' => 4][$c['status']] ?? 9)->values();

        return Inertia::render('Student/SmartExams', ['exams' => $cards]);
    }

    /** کارنامه‌ی هوشمند: امتیاز و پیشرفتِ دانش‌آموز به تفکیک درس و سرفصل (نقاط قوت/ضعف). */
    public function performance(Request $request): Response
    {
        return Inertia::render('Student/SmartPerformance', $this->performanceData($request->user()));
    }

    /** داده‌ی خامِ کارنامه‌ی هوشمند — قابلِ استفاده در صفحه‌ی کارنامه‌ی یکپارچه. */
    public function performanceData(\App\Models\User $user, bool $withAi = true): array
    {
        $attemptIds = SmartExamAttempt::where('student_id', $user->id)->where('status', '!=', 'in_progress')
            ->when(\App\Services\ShadowService::ready('smart_exam_attempts'), fn ($q) => $q->where('shadow', false))->pluck('id');

        $rows = SmartExamAnswer::whereIn('attempt_id', $attemptIds)
            ->join('smart_exam_questions as q', 'q.id', '=', 'smart_exam_answers.question_id')
            ->join('smart_exam_attempts as a', 'a.id', '=', 'smart_exam_answers.attempt_id')
            ->join('smart_exams as e', 'e.id', '=', 'a.smart_exam_id')
            ->selectRaw("COALESCE(NULLIF(e.subject,''),'عمومی') as subject, COALESCE(NULLIF(q.topic,''), NULLIF(e.topic,''),'عمومی') as topic, smart_exam_answers.correct as correct, smart_exam_answers.awarded as awarded, q.points as points")
            // تشریحیِ منتظرِ تصحیح هنوز نه درست است نه غلط
            ->where(fn ($q) => $q->whereNotNull('smart_exam_answers.correct')->orWhere('a.status', 'completed'))
            ->get()
            ->each(fn ($r) => $r->part = $r->correct !== null ? (float) (bool) $r->correct : ($r->points > 0 ? $r->awarded / $r->points : 0.0));

        // درس → سرفصل → درصد
        $subjects = [];
        foreach ($rows as $r) {
            $subjects[$r->subject] ??= ['name' => $r->subject, 'correct' => 0, 'total' => 0, 'topics' => []];
            $subjects[$r->subject]['total']++;
            $subjects[$r->subject]['topics'][$r->topic] ??= ['topic' => $r->topic, 'correct' => 0, 'total' => 0];
            $subjects[$r->subject]['topics'][$r->topic]['total']++;
            $subjects[$r->subject]['correct'] += $r->part;
            $subjects[$r->subject]['topics'][$r->topic]['correct'] += $r->part;
        }
        $out = collect($subjects)->map(function ($s) {
            $topics = collect($s['topics'])->map(fn ($t) => [
                'topic' => $t['topic'], 'pct' => $t['total'] ? (int) round($t['correct'] / $t['total'] * 100) : 0, 'total' => $t['total'],
            ])->sortByDesc('pct')->values();
            return [
                'name' => $s['name'],
                'pct' => $s['total'] ? (int) round($s['correct'] / $s['total'] * 100) : 0,
                'total' => $s['total'],
                'topics' => $topics,
                'strengths' => $topics->where('pct', '>=', 70)->pluck('topic')->take(4)->values(),
                'weaknesses' => $topics->where('pct', '<', 60)->sortBy('pct')->pluck('topic')->take(4)->values(),
            ];
        })->sortByDesc('total')->values();

        $overall = $rows->count() ? (int) round($rows->sum('part') / $rows->count() * 100) : 0;
        $examCount = \App\Services\ShadowService::scope(SmartExamAttempt::where('student_id', $user->id), 'smart_exam_attempts')->whereIn('status', SmartExamAttempt::DONE)->count();

        // روند: آزمون‌های انجام‌شده به‌تفکیک درس (برای دیدنِ سیرِ پیشرفت)
        $history = SmartExamAttempt::where('student_id', $user->id)
            ->where('status', 'completed')
            ->when(\App\Services\ShadowService::ready('smart_exam_attempts'), fn ($q) => $q->where('shadow', false))
            ->with('exam:id,title,subject')
            ->latest('finished_at')->limit(40)->get()
            ->map(fn ($a) => [
                'exam' => $a->exam?->title,
                'subject' => $a->exam?->subject ?: 'عمومی',
                'percent' => $a->max_score ? (int) round($a->score / $a->max_score * 100) : 0,
                'date' => Jalali::format($a->finished_at ?? $a->created_at),
            ])->values();
        $trend = $history->groupBy('subject')->map(fn ($g, $s) => [
            'subject' => $s,
            'exams' => $g->reverse()->values(), // قدیمی → جدید برای نمودار روند
            'avg' => (int) round($g->avg('percent')),
        ])->values();

        return [
            'student' => ['name' => $user->name],
            'subjects' => $out,
            'totalAnswered' => $rows->count(),
            'examCount' => $examCount,
            'overallPct' => $overall,
            'trend' => $trend,
            'aiSummary' => $withAi ? $this->aiSummary($user->name, $out, $overall, $examCount) : null,
            'parent' => $this->parentGuidance($out, $overall, $examCount),
        ];
    }

    /** خلاصه‌ی هوش مصنوعی از عملکرد — با کلیدِ ادمین از AI واقعی، وگرنه خلاصه‌ی محلیِ هوشمند. */
    private function aiSummary(string $name, $subjects, int $overall, int $examCount): string
    {
        if ($examCount === 0) {
            return "{$name} هنوز آزمونی نداده است. با شرکت در چند آزمونِ کوتاه، تحلیلِ دقیقی از نقاط قوت و ضعف در این‌جا نمایش داده می‌شود.";
        }
        $strong = collect($subjects)->flatMap(fn ($s) => collect($s['strengths'])->map(fn ($t) => "{$s['name']}:{$t}"))->take(4)->implode('، ');
        $weak = collect($subjects)->flatMap(fn ($s) => collect($s['weaknesses'])->map(fn ($t) => "{$s['name']}:{$t}"))->take(4)->implode('، ');

        // اگر کلیدِ هوش مصنوعی تنظیم شده باشد، تحلیلِ واقعی؛ وگرنه خلاصه‌ی محلیِ هوشمندِ متناسب با عملکرد
        $ai = app(\App\Services\AiContentService::class);
        if ($ai->isConfigured()) {
            // نامِ بچه به بیرون فرستاده نمی‌شود؛ جایش [نام] می‌رود و در جواب برمی‌گردد
            $prompt = "دانش‌آموزی در {$examCount} آزمونِ هوشمند شرکت کرده و میانگین درستیِ او {$overall}٪ است. "
                . ($strong ? "نقاط قوت: {$strong}. " : '')
                . ($weak ? "نقاط نیازمندِ تمرین: {$weak}. " : '')
                . 'یک تحلیلِ کوتاه، دلگرم‌کننده و راه‌گشا (۳ تا ۴ جمله، خطاب به خودِ دانش‌آموز) بنویس؛ اگر خواستی صدایش کنی فقط بنویس [نام]. فقط متنِ تحلیل، بدون عنوان و امضا.';
            try {
                $out = trim(str_replace('[نام]', $name, $ai->generate($prompt, 'تحلیل عملکرد')));
                if ($out !== '') {
                    return $out;
                }
            } catch (\Throwable $e) {
                // به خلاصه‌ی محلی می‌رویم
            }
        }

        $tone = $overall >= 80 ? 'عملکردت واقعاً درخشان است' : ($overall >= 50 ? 'در مسیرِ خوبی هستی' : 'با کمی تمرینِ بیشتر پیشرفت می‌کنی');
        return "{$name} عزیز، {$tone}! میانگین درستیِ تو {$overall}٪ است."
            . ($weak ? " برای این هفته روی «{$weak}» تمرکز کن." : ' همین‌طور عالی ادامه بده!')
            . ($strong ? " نقطه‌ی قوتت ({$strong}) را هم قوی‌تر نگه‌دار." : '');
    }

    /** راهنمای والدین: ارزیابی کلی + توصیه‌های عملیِ حمایت از مسیر آموزشی. */
    private function parentGuidance($subjects, int $overall, int $examCount): array
    {
        $strong = collect($subjects)->flatMap(fn ($s) => collect($s['strengths'])->map(fn ($t) => "{$s['name']}: {$t}"))->take(6)->values();
        $weak = collect($subjects)->flatMap(fn ($s) => collect($s['weaknesses'])->map(fn ($t) => "{$s['name']}: {$t}"))->take(6)->values();

        $tips = [];
        if ($examCount === 0) {
            $tips[] = ['icon' => '🌱', 'tone' => 'mid', 'text' => 'فرزندتان هنوز آزمونی نداده است. با یک برنامه‌ی کوتاه و منظم، او را به شرکت در آزمون‌ها تشویق کنید.'];
        } else {
            if ($overall >= 80) {
                $tips[] = ['icon' => '🌟', 'tone' => 'good', 'text' => 'عملکرد کلی فرزندتان عالی است. با تشویق و هدف‌گذاریِ تازه، این انگیزه را زنده نگه دارید و او را به کمک به هم‌کلاسی‌ها ترغیب کنید.'];
            } elseif ($overall >= 50) {
                $tips[] = ['icon' => '📈', 'tone' => 'mid', 'text' => 'فرزندتان در مسیر پیشرفت است. ۱۵ تا ۲۰ دقیقه مرور روزانه و مرور اشتباهاتِ هر آزمون، تفاوت بزرگی ایجاد می‌کند.'];
            } else {
                $tips[] = ['icon' => '🤝', 'tone' => 'low', 'text' => 'فرزندتان به همراهیِ بیشتری نیاز دارد. کنارش بنشینید، بدون سرزنش سؤال‌های اشتباه را با هم مرور کنید و پیشرفت‌های کوچک را جشن بگیرید.'];
            }
        }
        if ($weak->isNotEmpty()) {
            $tips[] = ['icon' => '🎯', 'tone' => 'mid', 'text' => 'تمرکز این هفته را روی این حوزه‌ها بگذارید: ' . $weak->take(3)->implode('، ') . '. برای هرکدام چند تمرینِ ساده و کوتاه انتخاب کنید.'];
        }
        if ($strong->isNotEmpty()) {
            $tips[] = ['icon' => '💪', 'tone' => 'good', 'text' => 'نقاط قوت فرزندتان (' . $strong->take(3)->implode('، ') . ') را یادآوری کنید؛ اعتمادبه‌نفسِ ناشی از آن به بهبودِ حوزه‌های ضعیف کمک می‌کند.'];
        }
        $tips[] = ['icon' => '🗣️', 'tone' => 'mid', 'text' => 'به‌جای تمرکز روی «نمره»، درباره‌ی «چه چیزی یاد گرفتی؟» صحبت کنید تا یادگیری برایش لذت‌بخش بماند.'];
        $tips[] = ['icon' => '⏰', 'tone' => 'mid', 'text' => 'یک زمان و مکانِ آرامِ ثابت برای مطالعه تعیین کنید و از پاداش‌های کوچک (نه لزوماً مادی) برای تلاش — نه فقط نتیجه — استفاده کنید.'];

        return [
            'assessment' => $examCount === 0 ? 'شروع مسیر' : ($overall >= 80 ? 'عالی' : ($overall >= 50 ? 'رو به رشد' : 'نیازمند حمایت')),
            'strong' => $strong, 'weak' => $weak, 'tips' => $tips,
        ];
    }

    public function take(Request $request, SmartExam $smartExam): Response|RedirectResponse
    {
        $user = $request->user();
        $classroomIds = $user->classrooms()->pluck('classrooms.id');
        $smartExam->load('targets', 'questions');

        // ── امنیت دسترسی ──
        abort_unless($this->canAccess($smartExam, $user, $classroomIds), 403, 'این آزمون برای شما نیست.');
        if (! $smartExam->isLive()) {
            return redirect()->route('student.smart.index')->with('flash', 'این آزمون هم‌اکنون در دسترس نیست.');
        }

        $rules = $smartExam->rules ?? [];
        $maxAttempts = (int) ($rules['attempts'] ?? 1);
        $mine = SmartExamAttempt::where('smart_exam_id', $smartExam->id)->where('student_id', $user->id)->get();
        $completed = $mine->whereIn('status', SmartExamAttempt::DONE)->count();
        $open = $mine->first(fn ($a) => $a->status === 'in_progress' && ! $a->online_exam_id);

        if (! $open && $completed >= $maxAttempts) {
            return redirect()->route('student.smart.index')->with('flash', 'سقفِ تعدادِ تلاش‌های مجاز تمام شده است.');
        }

        // تلاشِ باز (ادامه) یا تلاشِ جدید — هر تلاش رکوردِ مستقل؛ دو بار زدنِ «شروع» دو تلاش نمی‌سازد
        $attempt = $open ?: \App\Services\GamificationService::oneAtATime($user->id, fn () => SmartExamAttempt::where('smart_exam_id', $smartExam->id)
            ->where('student_id', $user->id)->where('status', 'in_progress')->whereNull('online_exam_id')->first() ?? SmartExamAttempt::create([
            'smart_exam_id' => $smartExam->id, 'student_id' => $user->id,
            'attempt_no' => $mine->count() + 1,
            'token' => (string) Str::uuid(),
            'token_expires_at' => now()->addSeconds(self::seconds($smartExam) + self::LATE),
            'started_at' => now(), 'status' => 'in_progress',
            'max_score' => (int) $smartExam->questions->sum('points'),
            'progress' => ['v' => SmartExamAttempt::PROGRESS_V, 'answers' => []],
            'ip' => $request->ip(),
        ]));
        $questions = $this->ordered($smartExam, $attempt);
        if ($open) {
            $progress = $attempt->progress ?? [];
            $old = ($progress['v'] ?? 0) < SmartExamAttempt::PROGRESS_V;
            if ($old) {
                $progress = ['v' => SmartExamAttempt::PROGRESS_V, 'answers' => $this->convertOld($smartExam, $progress['answers'] ?? [])];
            }
            if ($old || ! $attempt->started_at || (self::left($smartExam, $attempt) <= 0 && ! self::given($progress))) {
                // نیمه‌کاره‌ی نسخه‌ی قبل (تایمرش روی سرور نبود)، یا آزمونی که بی‌هیچ جوابی مانده: زمان از نو
                $attempt->update(['progress' => $progress, 'started_at' => now(),
                    'token' => $attempt->token ?: (string) Str::uuid(), 'token_expires_at' => now()->addSeconds(self::seconds($smartExam) + self::LATE)]);
            } elseif ($attempt->token_expires_at && now()->greaterThan($attempt->token_expires_at)) {
                // وقت تمام شده ولی ارسال نرسیده: همان جواب‌های ذخیره‌شده ثبت می‌شود، چیزی از بین نمی‌رود
                $msg = $this->finish($smartExam, $attempt, $user, self::given($progress));

                return redirect()->route('student.smart.result', [$smartExam->id, $attempt->id])
                    ->with('flash', '⏱ وقتِ این آزمون تمام شده بود؛ همان جواب‌هایی که داده بودی ثبت شد. ' . $msg);
            }
        }

        return Inertia::render('Student/SmartExamTake', [
            'exam' => ['id' => $smartExam->id, 'title' => $smartExam->title, 'subject' => $smartExam->subject,
                'rules' => $rules, 'onePerPage' => (bool) ($rules['one_per_page'] ?? true)],
            'token' => $attempt->token,
            'attemptId' => $attempt->id,
            'questions' => $questions,
            'saved' => ['answers' => (object) (($attempt->progress ?? [])['answers'] ?? [])],
            'leftSec' => self::left($smartExam, $attempt),
        ]);
    }

    /** مهلتِ رسیدنِ پاسخ‌ها بعد از پایانِ وقت (اینترنتِ قطع‌شده) — ثانیه. */
    private const LATE = 1800;

    private static function seconds(SmartExam $exam): int
    {
        return max(1, (int) round(((float) (($exam->rules ?? [])['duration'] ?? 0) ?: 60) * 60));
    }

    /** ثانیه‌های باقی‌مانده از دیدِ سرور؛ تازه‌کردنِ صفحه زمان را برنمی‌گرداند. */
    private static function left(SmartExam $exam, SmartExamAttempt $attempt): int
    {
        return $attempt->started_at ? max(0, self::seconds($exam) - (int) $attempt->started_at->diffInSeconds(now(), true)) : 0;
    }

    /** @return array<int,mixed>  شماره‌ی سؤال => پاسخ */
    private static function given(array $progress): array
    {
        return collect($progress['answers'] ?? [])->filter(fn ($a) => is_array($a) && isset($a['i']))
            ->mapWithKeys(fn ($a) => [(int) $a['i'] => $a['value'] ?? null])
            ->filter(fn ($v) => is_scalar($v) && (string) $v !== '')->all();
    }

    /**
     * سؤال‌ها به ترتیبِ نمایش. «i» همیشه شماره‌ی خودِ سؤال در آزمون است و پاسخ با همان ذخیره و تصحیح می‌شود.
     * ترتیبِ تصادفی از شماره‌ی تلاش ساخته می‌شود تا با تازه‌کردنِ صفحه عوض نشود.
     */
    private function ordered(SmartExam $exam, SmartExamAttempt $attempt): \Illuminate\Support\Collection
    {
        $rules = $exam->rules ?? [];
        $mix = fn (string $k) => crc32($attempt->id . '|' . $k);
        $list = $exam->questions->values()->map(function ($q, $i) use ($rules, $mix) {
            $choices = collect($q->choices ?? [])->map(fn ($c) => ['value' => $c['value'] ?? ''])->values();
            if (! empty($rules['shuffle_choices'])) {
                $choices = $choices->sortBy(fn ($c, $k) => $mix("c{$i}.{$k}"))->values();
            }

            return ['i' => $i, 'type' => $q->type, 'prompt' => $q->prompt, 'media' => \App\Support\QuestionMedia::url($q->media_path),
                'choices' => $choices, 'points' => $q->points];
        });
        if ($exam->adaptive) {
            // تطبیقی: آسان → دشوار
            $list = collect(\App\Services\SmartExamGrader::easyFirst($exam))->map(fn ($i) => $list[$i]);
        } elseif (! empty($rules['shuffle'])) {
            $list = $list->sortBy(fn ($q) => $mix('q' . $q['i']));
        }

        return $list->values();
    }

    /** پاسخ‌های نیمه‌کاره‌ی نسخه‌ی قبل: تطبیقی قابلِ تبدیل است؛ ترتیبِ تصادفی معلوم نیست، پس خالی می‌شود. */
    private function convertOld(SmartExam $exam, array $answers): array
    {
        if ($exam->adaptive) {
            $map = \App\Services\SmartExamGrader::easyFirst($exam);

            return collect($answers)->filter(fn ($a) => isset($a['i'], $map[$a['i']]))
                ->mapWithKeys(fn ($a) => [$map[$a['i']] => ['i' => $map[$a['i']], 'value' => $a['value'] ?? null]])->all();
        }

        return empty(($exam->rules ?? [])['shuffle']) ? $answers : [];
    }

    /** ذخیره‌ی خودکار (ادامه‌ی آزمون بعد از قطع اینترنت). */
    public function save(Request $request, SmartExam $smartExam): \Illuminate\Http\JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string'], 'progress' => ['required', 'array'], 'progress.answers' => ['present', 'array']]);
        $attempt = $this->tokenAttempt($smartExam, $request->user(), $data['token']);
        abort_if(! $attempt, 403);
        if ($attempt->status === 'in_progress') {
            // شرطِ وضعیت در خودِ کوئری: ذخیره‌ی دیررسیده روی تلاشِ تصحیح‌شده ننشیند
            SmartExamAttempt::whereKey($attempt->id)->where('status', 'in_progress')->update([
                'progress' => json_encode(['v' => SmartExamAttempt::PROGRESS_V, 'answers' => (object) $data['progress']['answers']], JSON_UNESCAPED_UNICODE)]);
        }

        return response()->json(['ok' => true, 'left' => self::left($smartExam, $attempt)]);
    }

    public function submit(Request $request, SmartExam $smartExam): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        $user = $request->user();
        $data = $request->validate([
            'token' => ['required', 'string'],
            'answers' => ['present', 'array'],
        ]);
        $attempt = $this->tokenAttempt($smartExam, $user, $data['token']);
        abort_if(! $attempt, 403, 'توکن معتبر نیست.');

        // خیلی دیرتر از پایانِ وقت رسیده → همان جواب‌های ذخیره‌شده‌ی داخلِ وقت حساب می‌شود
        $late = $attempt->token_expires_at && now()->greaterThan($attempt->token_expires_at);
        $given = self::given($late ? ($attempt->progress ?? []) : ['answers' => $data['answers']]);
        $msg = $this->finish($smartExam, $attempt, $user, $given);

        $url = route('student.smart.result', [$smartExam->id, $attempt->id]);
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            $request->session()->flash('flash', $msg);

            return response()->json(['url' => $url]);
        }

        return redirect($url)->with('flash', $msg);
    }

    /** ثبتِ نهایی، دقیقاً یک‌بار؛ ارسالِ دوباره (پاسخِ گم‌شده در شبکه) فقط همان نتیجه را نشان می‌دهد. */
    private function finish(SmartExam $exam, SmartExamAttempt $attempt, User $user, array $given): string
    {
        $exam->loadMissing('questions');
        $r = \Illuminate\Support\Facades\DB::transaction(function () use ($exam, $attempt, $user, $given) {
            $row = SmartExamAttempt::whereKey($attempt->id)->lockForUpdate()->first();
            if (! $row || $row->status !== 'in_progress') {
                return null;
            }
            $sec = $row->started_at ? min((int) $row->started_at->diffInSeconds(now(), true), self::seconds($exam) + self::LATE) : 0;

            return app(\App\Services\SmartExamGrader::class)->finalize($exam, $row, $user, $given, $sec);
        });
        if ($r === null) {
            return 'این آزمون قبلاً ثبت شده است.';
        }
        $msg = $r['hasDesc']
            ? 'پاسخ‌هایت ثبت شد؛ بخشِ تشریحی را معلم تصحیح می‌کند و خبرت می‌کنیم.'
            : "آزمون تمام شد — نتیجه: {$r['auto']} از {$r['autoMax']}" . (! empty($r['shadow']) ? '' : ($r['alreadyRewarded'] ? ' (امتیازش را قبلاً گرفته‌ای)' : " (+{$r['xp']} امتیاز)"));
        if ($r['remedial'] > 0) {
            $msg .= ' — 🔁 برای ' . \App\Support\Jalali::fa((string) $r['remedial']) . ' اشتباه، مرور ساخته شد (منوی «مرورِ اشتباه‌های من»)';
        }

        return $msg;
    }

    public function result(Request $request, SmartExam $smartExam, SmartExamAttempt $attempt, SmartExamAnalyticsService $analytics): Response|RedirectResponse
    {
        $user = $request->user();
        abort_unless($attempt->student_id === $user->id && $attempt->smart_exam_id === $smartExam->id, 403);
        $rules = $smartExam->rules ?? [];
        if (empty($rules['show_result'] ?? true)) {
            return redirect()->route('student.smart.index')->with('flash', 'نمایش نتیجه توسط معلم غیرفعال شده است.');
        }

        abort_if($attempt->status === 'in_progress', 404);

        $analysisOn = \App\Support\SmartLab::flag('smart_analysis_enabled');
        $analysis = $analysisOn ? $analytics->studentAnalysis($attempt) : null;
        // تا فرصتِ دیگری مانده، جواب‌های درست نشان داده نمی‌شود (در کدِ صفحه هم فرستاده نمی‌شود)
        $used = SmartExamAttempt::where('smart_exam_id', $smartExam->id)->where('student_id', $user->id)->whereIn('status', SmartExamAttempt::DONE)->count();
        $again = $smartExam->isLive() && $used < (int) ($rules['attempts'] ?? 1);
        $show = (bool) ($rules['show_answer'] ?? true) && ! $again;
        if ($analysis && ! $show) {
            $analysis = array_diff_key($analysis, ['wrong' => 1, 'review' => 1]);
        }
        return Inertia::render('Student/SmartExamResult', [
            'exam' => ['id' => $smartExam->id, 'title' => $smartExam->title, 'subject' => $smartExam->subject],
            'attempt' => [
                'score' => $attempt->score, 'max' => $attempt->max_score,
                'percent' => $attempt->max_score ? (int) round($attempt->score / $attempt->max_score * 100) : 0,
                'status' => $attempt->status, 'duration' => $attempt->duration_sec,
                'xp' => optional(SmartExamReward::where('attempt_id', $attempt->id)->first())->xp,
            ],
            'analysis' => $analysis,
            'showAnswers' => $show,
            'tryAgain' => $again,
        ]);
    }

    /** توکنِ گره‌خورده به آزمون + دانش‌آموز + تلاش. */
    private function tokenAttempt(SmartExam $exam, User $user, string $token): ?SmartExamAttempt
    {
        return SmartExamAttempt::where('smart_exam_id', $exam->id)
            ->where('student_id', $user->id)->where('token', $token)->first();
    }

    private function canAccess(SmartExam $exam, User $user, $classroomIds): bool
    {
        $teacherIds = Classroom::whereIn('id', $classroomIds)->pluck('teacher_id');
        if (! $teacherIds->contains($exam->teacher_id)) {
            return false;
        }
        return $this->targeted($exam, $user, $classroomIds);
    }
}
