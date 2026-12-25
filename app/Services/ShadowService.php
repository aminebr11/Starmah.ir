<?php

namespace App\Services;

use App\Models\EduGameAttempt;
use App\Models\ShadowMark;
use App\Models\SmartExamAttempt;
use App\Models\SmartExamReward;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * «👻 ثبت نشود» — تلاشِ «سایه» برای خودِ دانش‌آموز کاملاً عادی است، ولی:
 * در رتبه‌بندیِ عمومی نمی‌آید، امتیاز/ستاره/جایزه/سابقه‌ی یادگیری نمی‌گیرد،
 * و در گزارش‌های بعدی نادیده گرفته می‌شود. فقط معلم دلیلش را می‌بیند.
 *
 * نوع‌ها: exam (آزمونِ کلاسی و آزمونِ هوشمند) | game (بازی‌ها، بازیِ کلاسی و مسابقه‌ی زنده).
 * همه‌چیز پیش از اجرای migration هم بی‌خطا کار می‌کند (فقط اثری ندارد).
 */
class ShadowService
{
    private static array $cols = [];

    private static ?bool $marks = null;

    /** ستونِ shadow روی این جدول ساخته شده است؟ */
    public static function ready(string $table): bool
    {
        return self::$cols[$table] ??= Schema::hasTable($table) && Schema::hasColumn($table, 'shadow');
    }

    public static function marksReady(): bool
    {
        return self::$marks ??= Schema::hasTable('shadow_marks');
    }

    /** برای آزمون‌ها. */
    public static function forget(): void
    {
        self::$cols = [];
        self::$marks = null;
    }

    /** علامتِ زمان‌دارِ روشن برای این دانش‌آموز در فعالیت‌های این معلم. */
    public static function marked(?int $studentId, ?int $teacherId, string $kind): bool
    {
        if (! $studentId || ! $teacherId || ! self::marksReady()) {
            return false;
        }

        return ShadowMark::active()->where('student_id', $studentId)->where('teacher_id', $teacherId)
            ->whereIn('kinds', ['all', $kind === 'exam' ? 'exams' : 'games'])->exists();
    }

    /** اگر علامتِ زمان‌دار هست، روی این تلاش/بازیکنِ تازه shadow بگذار. */
    public static function stamp(Model $row, ?int $teacherId, string $kind): void
    {
        $table = $row->getTable();
        if (! self::ready($table) || $row->getAttribute('shadow')) {
            return;
        }
        if (self::marked((int) $row->getAttribute('student_id'), $teacherId, $kind)) {
            $row->forceFill(['shadow' => true])->save();
        }
    }

    /** این ردیف «سایه» است؟ */
    public static function is(?Model $row): bool
    {
        return $row !== null && self::ready($row->getTable()) && (bool) $row->getAttribute('shadow');
    }

    /**
     * باطل‌کردنِ تلاشِ آزمونی که تصحیح و امتیازش داده شده: سایه می‌شود و امتیاز، جایزه،
     * یادآوری‌های جبرانی و امتیازِ مأموریتی که با همین آزمون گرفته شده پاک می‌شود. هر چه پاک شود برای
     * «برگرداندن» کنارِ خودِ تلاش نگه داشته می‌شود.
     *
     * @return int  امتیازِ پس‌گرفته‌شده
     */
    public static function voidExam(SmartExamAttempt $a): int
    {
        return self::void($a, 'exam');
    }

    /** باطل‌کردنِ تلاشِ بازیِ «دنیای بازی»: سایه + پس‌گرفتنِ امتیاز و یادآوری‌ها. */
    public static function voidGame(EduGameAttempt $a): int
    {
        return self::void($a, 'game');
    }

    private static function void(Model $a, string $kind): int
    {
        if (! self::ready($a->getTable())) {
            return 0;
        }

        return (int) GamificationService::oneAtATime((int) $a->student_id, function () use ($a, $kind) {
            $a->refresh();
            if ($a->shadow) {
                return 0;
            }
            $undo = ['xp_ledger' => self::rows(DB::table('xp_ledger')->where('source_type', $kind === 'exam' ? SmartExamReward::class : EduGameAttempt::class)->where('source_id', $a->id))];
            if ($kind === 'exam') {
                $undo['smart_exam_rewards'] = self::rows(DB::table('smart_exam_rewards')->where('attempt_id', $a->id));
            }
            if (RemediationService::ready()) {
                $undo['remediations'] = self::rows(DB::table('remediations')->where('source', $kind)->where('source_id', $a->id));
                $undo['xp_ledger'] = array_merge($undo['xp_ledger'], self::rows(DB::table('xp_ledger')->where('source_type', \App\Models\Remediation::class)
                    ->whereIn('source_id', array_column($undo['remediations'], 'id'))));
            }
            [$done, $xp] = self::missionsOf($a, $kind);
            $undo['mission_completions'] = $done;
            $undo['xp_ledger'] = array_merge($undo['xp_ledger'], $xp);

            DB::table('xp_ledger')->whereIn('id', array_column($undo['xp_ledger'], 'id'))->delete();
            // خودِ مأموریت برای بچه «انجام‌شده» می‌ماند، ولی بی‌امتیاز و بیرون از آمار
            DB::table('mission_completions')->whereIn('id', array_column($done, 'id'))->update(['score' => 0, 'total' => 0, 'xp_awarded' => 0]);
            if ($kind === 'exam') {
                SmartExamReward::where('attempt_id', $a->id)->delete();
                $a->forceFill(['rewarded' => false]);
            }
            RemediationService::forgetSources($kind, [$a->id]);
            $a->forceFill(['shadow' => true] + (self::undoReady($a->getTable()) ? ['shadow_undo' => json_encode($undo, JSON_UNESCAPED_UNICODE)] : []))->save();
            MasteryService::forgetMany([(int) $a->student_id]);

            return array_sum(array_column($undo['xp_ledger'], 'amount'));
        });
    }

    /**
     * «↩️ برگردان»: نتیجه دوباره ثبت می‌شود. هر چه با باطل‌کردن پاک شده بود برمی‌گردد؛
     * اگر از اول ثبت نشده بود، امتیازِ همان نتیجه همین حالا داده می‌شود.
     *
     * @return int  امتیازِ برگشته
     */
    public static function restore(SmartExamAttempt|EduGameAttempt $a): int
    {
        if (! self::ready($a->getTable())) {
            return 0;
        }

        return (int) GamificationService::oneAtATime((int) $a->student_id, function () use ($a) {
            $a->refresh();
            if (! $a->shadow) {
                return 0;
            }
            $undo = json_decode((string) $a->getAttribute('shadow_undo'), true) ?: [];
            $a->forceFill(['shadow' => false] + (self::undoReady($a->getTable()) ? ['shadow_undo' => null] : []))->save();
            MasteryService::forgetMany([(int) $a->student_id]);

            $student = $a->student;
            if ($a instanceof SmartExamAttempt) {
                if (! in_array($a->status, SmartExamAttempt::DONE, true) || ! $student) {
                    return 0;
                }
                $other = SmartExamReward::whereIn('attempt_id', SmartExamAttempt::where('smart_exam_id', $a->smart_exam_id)
                    ->where('student_id', $a->student_id)->pluck('id'))->exists();
                if ($other) {
                    return 0;   // در این فاصله با تلاشِ دیگری امتیازِ همین آزمون را گرفته
                }
                if (! $undo) {
                    return app(SmartExamGrader::class)->reward($a->exam()->withoutGlobalScopes()->first(), $a, $student);
                }
                self::putBack($undo);
                $a->forceFill(['rewarded' => ! empty($undo['smart_exam_rewards'])])->save();
            } elseif (! $undo) {
                $game = $a->game()->withoutGlobalScopes()->first();

                return $a->status === 'completed' && $a->score > 0 && $student && $game
                    ? (int) app(GamificationService::class)->awardRule('edu_game', $student, (int) $a->score, '🎮 بازی — ' . $game->title, $game->teacher, EduGameAttempt::class, $a->id)?->amount
                    : 0;
            } else {
                self::putBack($undo);
            }

            return (int) array_sum(array_column($undo['xp_ledger'] ?? [], 'amount'));
        });
    }

    /** مأموریت‌هایی که همان روز فقط با همین تلاش جایزه گرفته‌اند: [ردیف‌های انجام، ردیف‌های امتیاز]. */
    private static function missionsOf(Model $a, string $kind): array
    {
        $day = ($kind === 'exam' ? $a->finished_at : $a->completed_at)?->toDateString();
        $item = ($kind === 'exam' ? $a->exam() : $a->game())->withoutGlobalScopes()->first();
        if (! $day || ! $item || ! \App\Support\DbSchema::hasTable('mission_completions')) {
            return [[], []];
        }
        // کارِ واقعیِ دیگری همان روز همین مأموریت را پر می‌کند؟
        $same = fn ($q, string $table, string $col, string $at, $rid) => self::scope($q, $table)->where('student_id', $a->student_id)
            ->where($table . '.id', '!=', $a->id)->whereDate($at, $day)->when($rid, fn ($w) => $w->where($col, $rid));
        $done = []; $xp = [];
        $missions = DB::table('mission_completions')->join('missions', 'missions.id', '=', 'mission_completions.mission_id')
            ->where('mission_completions.student_id', $a->student_id)->whereDate('mission_completions.play_date', $day)
            ->where('missions.type', $kind)->where('missions.teacher_id', $item->teacher_id)
            ->where(fn ($q) => $q->whereNull('missions.resource_id')->orWhere('missions.resource_id', $item->id))
            ->get(['missions.id', 'missions.resource_id', 'mission_completions.id as cid']);
        foreach ($missions as $m) {
            $other = $kind === 'exam'
                ? $same(SmartExamAttempt::whereIn('status', SmartExamAttempt::DONE)->whereHas('exam', fn ($q) => $q->withoutGlobalScopes()->where('teacher_id', $item->teacher_id)), 'smart_exam_attempts', 'smart_exam_id', 'finished_at', $m->resource_id)
                : $same(EduGameAttempt::where('status', 'completed')->whereHas('game', fn ($q) => $q->withoutGlobalScopes()->where('teacher_id', $item->teacher_id)), 'edu_game_attempts', 'edu_game_id', 'completed_at', $m->resource_id);
            if ($other->exists()) {
                continue;
            }
            $done = array_merge($done, self::rows(DB::table('mission_completions')->where('id', $m->cid)));
            $xp = array_merge($xp, self::rows(DB::table('xp_ledger')->where('source_type', \App\Models\Mission::class)->where('source_id', $m->id)
                ->where('student_id', $a->student_id)->whereDate('created_at', $day)));
        }

        return [$done, $xp];
    }

    private static function rows($query): array
    {
        return $query->get()->map(fn ($r) => (array) $r)->all();
    }

    /** ردیف‌های پاک‌شده با همان تاریخ و شناسه برمی‌گردند (ردیفِ مأموریت فقط مقدارش). */
    private static function putBack(array $undo): void
    {
        foreach ($undo['mission_completions'] ?? [] as $r) {
            DB::table('mission_completions')->where('id', $r['id'])->update(\Illuminate\Support\Arr::only($r, ['score', 'total', 'xp_awarded']));
        }
        foreach (['remediations', 'smart_exam_rewards', 'xp_ledger'] as $table) {
            foreach ($undo[$table] ?? [] as $r) {
                DB::table($table)->insertOrIgnore($r);
            }
        }
    }

    public static function undoReady(string $table): bool
    {
        return self::$cols[$table . ':undo'] ??= Schema::hasTable($table) && Schema::hasColumn($table, 'shadow_undo');
    }

    /** فقط ردیف‌های ثبت‌شدنی (برای خواننده‌های گزارش). */
    public static function scope($query, string $table, string $col = 'shadow')
    {
        return self::ready($table) ? $query->where($table . '.' . $col, false) : $query;
    }
}
