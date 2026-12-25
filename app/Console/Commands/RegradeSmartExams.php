<?php

namespace App\Console\Commands;

use App\Models\SmartExam;
use App\Models\SmartExamAttempt;
use App\Models\SmartExamReward;
use App\Services\GamificationService;
use App\Services\MasteryService;
use App\Services\RemediationService;
use App\Services\ShadowService;
use App\Services\SmartExamGrader;
use App\Support\XpRules;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * تصحیحِ دوباره‌ی آزمون‌های هوشمندی که پیش از نسخه‌ی ۱۲۵ اشتباه تصحیح شده‌اند:
 *  - «تطبیقی»: جواب‌ها به پای سؤالِ دیگری نوشته شده بود (جای روی صفحه به‌جای شماره‌ی سؤال)؛
 *  - جای خالی: «12» با «۱۲» یا «ي» با «ی» غلط حساب شده بود.
 * «ترتیبِ تصادفی» جایی ذخیره نشده بود و قابلِ بازسازی نیست؛ فقط فهرست می‌شود.
 *
 * بدونِ ‎--apply فقط پیش‌نمایش است و چیزی تغییر نمی‌کند. امتیاز فقط بالا می‌رود، هیچ‌وقت کم نمی‌شود.
 */
class RegradeSmartExams extends Command
{
    protected $signature = 'smart:regrade {--apply : تغییرها واقعاً ثبت شوند}';

    protected $description = 'تصحیحِ دوباره‌ی آزمون‌های هوشمندِ تطبیقی و جای‌خالی (اول پیش‌نمایش)';

    public function handle(GamificationService $game): int
    {
        $apply = (bool) $this->option('apply');
        $rows = []; $lost = []; $n = 0;

        SmartExam::withoutGlobalScopes()->with(['questions', 'teacher'])->whereHas('attempts')->chunkById(50, function ($exams) use ($game, $apply, &$rows, &$lost, &$n) {
            foreach ($exams as $exam) {
                $attempts = $exam->attempts()->with(['answers', 'student'])->whereNull('online_exam_id')->whereIn('status', SmartExamAttempt::DONE)->get()
                    ->filter(fn ($a) => (($a->progress ?? [])['v'] ?? 0) < SmartExamAttempt::PROGRESS_V);
                if ($attempts->isEmpty()) {
                    continue;
                }
                $shuffled = ! $exam->adaptive && ! empty(($exam->rules ?? [])['shuffle']);
                foreach ($attempts as $a) {
                    if ($shuffled) {
                        $lost[] = [$exam->id, $exam->title, $exam->teacher?->name, $a->student?->name];

                        continue;
                    }
                    $new = $this->regrade($exam, $a);
                    if ($new === null || $new['score'] === (int) $a->score && ! $new['changed']) {
                        continue;
                    }
                    $n++;
                    $rows[] = [$exam->id, $exam->title, $a->student?->name, "{$a->score} / {$a->max_score}", "{$new['score']} / {$a->max_score}"];
                    if ($apply) {
                        DB::transaction(fn () => $this->save($exam, $a, $new, $game));
                    }
                }
            }
        });

        $rows ? $this->table(['آزمون', 'عنوان', 'دانش‌آموز', 'نمره‌ی قبلی', 'نمره‌ی درست'], $rows) : $this->info('هیچ برگه‌ای نیاز به تصحیحِ دوباره ندارد.');
        if ($lost) {
            $this->newLine();
            $this->warn('این برگه‌ها «ترتیبِ تصادفی» داشته‌اند و قابلِ بازسازی نیستند؛ معلم از گزارشِ آزمون «🔁 دوباره» را بزند:');
            $this->table(['آزمون', 'عنوان', 'معلم', 'دانش‌آموز'], $lost);
        }
        if ($rows) {
            $apply ? $this->info("{$n} برگه اصلاح شد.") : $this->warn('این فقط پیش‌نمایش بود. برای ثبت: php artisan smart:regrade --apply');
        }

        return self::SUCCESS;
    }

    /** @return array{score:int,auto:int,changed:bool,answers:array<int,array>}|null  null = سؤال‌ها بعداً عوض شده‌اند */
    private function regrade(SmartExam $exam, SmartExamAttempt $a): ?array
    {
        $questions = $exam->questions->values();
        $byIndex = $a->answers->keyBy('q_index');
        foreach ($questions as $i => $q) {
            if ((int) ($byIndex[$i]->question_id ?? 0) !== (int) $q->id) {
                return null;
            }
        }
        $map = $exam->adaptive ? SmartExamGrader::easyFirst($exam) : range(0, max(0, $questions->count() - 1));
        $out = []; $auto = 0; $changed = false;
        foreach ($map as $pos => $i) {
            $value = $byIndex[$pos]->value['value'] ?? null;
            $ok = SmartExamGrader::check($questions[$i], $value);
            $auto += $ok ? (int) $questions[$i]->points : 0;
            $out[$i] = ['value' => $value, 'ok' => $ok];
            $changed = $changed || $byIndex[$i]->correct !== $ok || (string) ($byIndex[$i]->value['value'] ?? '') !== (string) $value;
        }

        return ['auto' => $auto, 'score' => $auto + (int) $a->desc_score, 'changed' => $changed, 'answers' => $out];
    }

    private function save(SmartExam $exam, SmartExamAttempt $a, array $new, GamificationService $game): void
    {
        $questions = $exam->questions->values();
        $right = [];
        foreach ($a->answers as $ans) {
            $x = $new['answers'][$ans->q_index];
            $q = $questions[$ans->q_index];
            $ans->update(['value' => ['value' => $x['value']], 'correct' => $x['ok'], 'awarded' => $x['ok'] ? $q->points : 0]);
            if ($x['ok']) {
                $right[] = $q->bank_id ? 'b' . $q->bank_id : 'e' . $q->id;
            }
        }
        $a->update(['auto_score' => $new['auto'], 'score' => $new['score'], 'progress' => ['v' => SmartExamAttempt::PROGRESS_V]]);
        if (RemediationService::ready() && $right) {
            // مروری که برای یک جوابِ درست ساخته شده بود
            \App\Models\Remediation::where('source', 'exam')->where('source_id', $a->id)->where('status', 'open')->where('tries', 0)->whereIn('q_key', $right)->delete();
        }
        // مابه‌التفاوتِ امتیاز؛ فقط رو به بالا و فقط برای تلاشی که امتیازش حساب شده بود
        $max = (int) $questions->whereIn('type', ['mc', 'tf', 'blank'])->sum('points');
        $student = $a->student;
        if ($student && $a->status === 'completed' && $max > 0 && ! ShadowService::is($a)) {
            $rewards = SmartExamReward::whereIn('attempt_id', SmartExamAttempt::where('smart_exam_id', $exam->id)->where('student_id', $student->id)->pluck('id'))->get();
            $mine = $rewards->firstWhere('attempt_id', $a->id);
            if ($mine || $rewards->isEmpty()) {
                $xp = XpRules::apply($student, 'smart_exam', (int) round($new['auto'] / $max * 100));
                $diff = $xp - (int) ($mine?->xp ?? 0);
                if ($diff > 0) {
                    SmartExamReward::updateOrCreate(['attempt_id' => $a->id], ['student_id' => $student->id, 'xp' => $xp]);
                    $a->update(['rewarded' => true]);
                    $game->award($student, $diff, '🧪 اصلاحِ نمره‌ی آزمون — ' . $exam->title, $exam->teacher, SmartExamReward::class, $a->id);
                }
            }
        }
        MasteryService::forgetMany([(int) $a->student_id]);
    }
}
