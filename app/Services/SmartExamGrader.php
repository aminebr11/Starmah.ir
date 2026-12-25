<?php

namespace App\Services;

use App\Models\SmartExam;
use App\Models\SmartExamAnswer;
use App\Models\SmartExamAttempt;
use App\Models\SmartExamQuestion;
use App\Models\SmartExamReward;
use App\Models\User;

/**
 * تصحیحِ یک تلاشِ «آزمونِ هوشمند» — مشترک بینِ صفحه‌ی آزمون و «آزمونِ کلاسیِ» کلاسِ آنلاین،
 * تا نمره، امتیاز، مرورِ فاصله‌دار و یادآوریِ جبرانی همیشه یکسان حساب شود.
 */
class SmartExamGrader
{
    public function __construct(private GamificationService $game) {}

    /** درست/غلطِ یک پاسخ (تشریحی = null: تصحیحِ دستی). */
    public static function check(SmartExamQuestion $q, mixed $given): ?bool
    {
        if (in_array($q->type, ['mc', 'tf'], true)) {
            $correctIdx = collect($q->choices ?? [])->search(fn ($c) => ! empty($c['correct']));
            $correctVal = $correctIdx !== false ? ($q->choices[$correctIdx]['value'] ?? null) : null;

            return is_scalar($given) && (string) $given === (string) $correctVal;
        }
        if ($q->type === 'blank') {
            $expected = is_array($q->answer) ? ($q->answer[0] ?? '') : (string) $q->answer;

            // «12» و «۱۲»، «ي» و «ی»، نیم‌فاصله و فاصله یکی‌اند
            return is_scalar($given) && \App\Support\FaText::same($given, $expected);
        }

        return null;
    }

    /** ترتیبِ «تطبیقی»: شماره‌ی سؤال‌ها از آسان به دشوار. @return array<int,int>  جای روی صفحه => شماره‌ی سؤال */
    public static function easyFirst(SmartExam $exam): array
    {
        $rank = ['easy' => 0, 'medium' => 1, 'hard' => 2];

        return $exam->questions->values()->map(fn ($q, $i) => ['i' => $i, 'r' => $rank[$q->difficulty] ?? 1])
            ->sortBy('r')->pluck('i')->values()->all();
    }

    /** پاسخِ درستِ یک سؤال برای نمایش (گزینه‌ی درست یا متنِ جای خالی). */
    public static function correctValue(SmartExamQuestion $q): ?string
    {
        if (in_array($q->type, ['mc', 'tf'], true)) {
            $c = collect($q->choices ?? [])->first(fn ($c) => ! empty($c['correct']));

            return $c ? (string) ($c['value'] ?? '') : null;
        }
        if ($q->type === 'blank') {
            return is_array($q->answer) ? (string) ($q->answer[0] ?? '') : (string) $q->answer;
        }

        return null;
    }

    /**
     * ثبت و تصحیحِ تلاش.
     *
     * @param  array<int,mixed>  $given  q_index => پاسخ
     * @return array{auto:int,autoMax:int,score:int,xp:int,hasDesc:bool,alreadyRewarded:bool,remedial:int}
     */
    public function finalize(SmartExam $exam, SmartExamAttempt $attempt, User $user, array $given, int $durationSec, string $xpLabel = '🧪 آزمون هوشمند — '): array
    {
        $exam->loadMissing('questions');
        $questions = $exam->questions->values();

        $auto = 0; $autoMax = 0; $score = 0; $hasDesc = false; $graded = [];
        $attempt->answers()->delete();
        foreach ($questions as $i => $q) {
            $value = $given[$i] ?? null;
            $correct = self::check($q, $value);
            $awarded = 0;
            if ($correct === null) {
                $hasDesc = true;
            } else {
                $autoMax += $q->points;
                if ($correct) { $auto += $q->points; $awarded = $q->points; $score += $q->points; }
            }
            SmartExamAnswer::create([
                'attempt_id' => $attempt->id, 'question_id' => $q->id, 'q_index' => $i,
                'value' => ['value' => $value], 'correct' => $correct, 'awarded' => $awarded,
            ]);
            $graded[$i] = $correct;
        }

        // زمان‌بندیِ مرورِ فاصله‌دار — هر پاسخ به فصلِ خودِ سؤال می‌رود
        // (تسلط را موتورِ تسلط از خودِ پاسخ‌های آزمون می‌خواند). کارِ جانبی است: ثبتِ آزمون نباید بشکند.
        $objOf = [];
        // مهمانِ کلاسِ آنلاینِ مستقل: فقط نمره؛ بی‌امتیاز، بی‌مرور و بی‌یادآوری (عضوِ مدرسه نیست)
        $guest = \App\Support\OnlineSpaces::of($user) !== null;
        // «👻 ثبت نشود»: برای خودش عادی، ولی بی‌امتیاز، بی‌مرور و بی‌یادآوری (مثلِ مهمان)
        if (! $attempt->online_exam_id) {
            // علامتی که بعد از شروعِ آزمون گذاشته شده هم حساب شود (آزمونِ کلاسی را معلم زنده کنترل می‌کند)
            ShadowService::stamp($attempt, (int) $exam->teacher_id, 'exam');
        }
        $shadow = ShadowService::is($attempt);
        $guest = $guest || $shadow;
        rescue(function () use ($questions, $graded, $exam, $user, $attempt, &$objOf, $guest) {
            if ($guest || ! LearningService::bankReady()) {
                return;
            }
            $objectiveOf = \App\Models\SmartQuestionBank::withoutGlobalScopes()
                ->whereIn('id', $questions->pluck('bank_id')->filter()->unique())->pluck('objective_id', 'id');
            $events = [];
            foreach ($questions as $i => $q) {
                $oid = \App\Support\Objectives::forQuestion($exam, $q, $q->bank_id ? ($objectiveOf[$q->bank_id] ?? null) : null);
                $objOf[$i] = $oid;
                $ok = $graded[$i] ?? null;
                if ($oid && $ok !== null) {
                    $events[] = ['objective_id' => $oid, 'bank_id' => $q->bank_id, 'correct' => (bool) $ok];
                }
            }
            app(LearningService::class)->record($user, $events, 'smart_exam', $attempt->id, false);
        }, null, true);

        $attempt->update([
            'finished_at' => now(), 'duration_sec' => $durationSec,
            'score' => $score, 'auto_score' => $auto, 'max_score' => (int) $questions->sum('points'),
            'status' => $hasDesc ? 'needs_review' : 'completed',
            // نشانه‌ی نسخه می‌ماند تا «smart:regrade» تلاش‌های سالم را دوباره دست نزند
            'progress' => $attempt->online_exam_id ? null : ['v' => SmartExamAttempt::PROGRESS_V],
        ]);

        // ── XP فقط یک‌بار (بهترین نتیجه) — idempotent با smart_exam_rewards ──
        $alreadyRewarded = SmartExamReward::whereIn('attempt_id',
            SmartExamAttempt::where('smart_exam_id', $exam->id)->where('student_id', $user->id)->pluck('id'))->exists();

        $xp = $autoMax ? (int) round($auto / $autoMax * 100) : 0;
        if (! $guest && ! $alreadyRewarded && ! $hasDesc && $xp > 0) {
            // قاعده‌ی امتیازِ مدرسه (ضریب یا خاموش)؛ ردیفِ پاداش در هر حال ثبت می‌شود تا یک‌بار بودن حفظ شود
            $xp = \App\Support\XpRules::apply($user, 'smart_exam', $xp);
            SmartExamReward::create(['attempt_id' => $attempt->id, 'student_id' => $user->id, 'xp' => $xp]);
            $attempt->update(['rewarded' => true]);
            if ($xp > 0) {
                $this->game->award($user, $xp, $xpLabel . $exam->title, $exam->teacher, SmartExamReward::class, $attempt->id);
            }
        }

        // یادآوریِ جبرانی برای سؤال‌هایی که اشتباه زده (فقط تلاشی که امتیازش حساب می‌شود)
        $remedial = 0;
        if (! $guest && ! $alreadyRewarded && $autoMax > 0) {
            $remedial = (int) rescue(function () use ($questions, $graded, $objOf, $autoMax, $exam, $user, $attempt) {
                $rules = $exam->rules ?? [];
                $stillOpen = $exam->closes_at && $exam->closes_at->isFuture();
                // تا آزمون برای بقیه باز است، پاسخِ درست نباید از راهِ یادآوری لو برود
                $dueOn = $stillOpen ? $exam->closes_at->copy()->addDay()->toDateString() : null;
                $hideOriginal = ! $stillOpen && empty($rules['show_answer'] ?? true);
                $items = [];
                foreach ($questions as $i => $q) {
                    if (($graded[$i] ?? null) === false) {
                        $snap = RemediationService::snapshot($q) + ($hideOriginal ? ['no_original' => true] : []);
                        $items[] = ['q_key' => $q->bank_id ? 'b' . $q->bank_id : 'e' . $q->id, 'bank_id' => $q->bank_id,
                            'objective_id' => $objOf[$i] ?? null, 'question' => $snap,
                            'lost_xp' => (int) round(100 * max(1, (int) $q->points) / $autoMax)];
                    }
                }

                return app(RemediationService::class)->create($user, 'exam', $attempt->id, $exam->id, $exam->title, $exam->teacher_id, $items, $dueOn);
            }, 0, true);
        }

        return ['auto' => $auto, 'autoMax' => $autoMax, 'score' => $score, 'xp' => $xp, 'hasDesc' => $hasDesc,
            'alreadyRewarded' => $alreadyRewarded, 'remedial' => $remedial, 'shadow' => $shadow];
    }

    /**
     * تصحیحِ تشریحیِ معلم: نمره‌ی سؤال‌های تشریحی ثبت و آزمون «تمام‌شده» می‌شود و همان‌جا (فقط یک‌بار) امتیاز می‌گیرد.
     * دوباره صدا زدنش فقط نمره را اصلاح می‌کند و امتیازِ پرداخت‌شده را تغییر نمی‌دهد.
     *
     * @param  array<int,float>  $marks  شناسه‌ی پاسخ => نمره
     * @return array{score:int,max:int,xp:int,first:bool}
     */
    public function gradeDescriptive(SmartExam $exam, SmartExamAttempt $attempt, array $marks): array
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($exam, $attempt, $marks) {
            $attempt = SmartExamAttempt::whereKey($attempt->id)->lockForUpdate()->firstOrFail();
            $first = $attempt->status === 'needs_review';
            $exam->loadMissing('questions', 'teacher');
            $questions = $exam->questions->values();
            $desc = 0.0;
            foreach ($attempt->answers()->get() as $a) {
                $q = $questions[$a->q_index] ?? null;
                if (! $q || $q->type !== 'desc') {
                    continue;
                }
                $max = (float) $q->points;
                $mark = max(0.0, min($max, (float) ($marks[$a->id] ?? $a->awarded)));
                // نمره‌ی کامل = درست، صفر = نادرست، بینِ این دو = null با awarded (تسلط از نسبتِ نمره حساب می‌شود)
                $a->update(['awarded' => $mark, 'correct' => $mark >= $max ? true : ($mark <= 0 ? false : null)]);
                $desc += $mark;
            }
            $desc = (int) round($desc);
            $score = (int) $attempt->auto_score + $desc;
            $attempt->update(['desc_score' => $desc, 'score' => $score, 'status' => 'completed']);

            $student = $attempt->student;
            $xp = 0;
            if ($first && $student && ! ShadowService::is($attempt) && \App\Support\OnlineSpaces::of($student) === null
                && ! SmartExamReward::whereIn('attempt_id', SmartExamAttempt::where('smart_exam_id', $exam->id)->where('student_id', $student->id)->pluck('id'))->exists()) {
                $base = $attempt->max_score ? (int) round($score / $attempt->max_score * 100) : 0;
                if ($base > 0) {
                    $xp = \App\Support\XpRules::apply($student, 'smart_exam', $base);
                    SmartExamReward::create(['attempt_id' => $attempt->id, 'student_id' => $student->id, 'xp' => $xp]);
                    $attempt->update(['rewarded' => true]);
                    if ($xp > 0) {
                        $this->game->award($student, $xp, ($attempt->online_exam_id ? '📝 آزمونِ کلاسی — ' : '🧪 آزمون هوشمند — ') . $exam->title, $exam->teacher, SmartExamReward::class, $attempt->id);
                    }
                }
            }
            MasteryService::forgetMany([(int) $attempt->student_id]);

            return ['score' => $score, 'max' => (int) $attempt->max_score, 'xp' => $xp, 'first' => $first];
        });
    }
}
