<?php

namespace App\Services;

use App\Models\ShadowMark;
use Illuminate\Database\Eloquent\Model;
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
     * باطل‌کردنِ تلاشِ آزمونی که تصحیح و امتیازش داده شده: سایه می‌شود و امتیاز، جایزه و
     * یادآوری‌های جبرانی‌اش پاک می‌شود (همان الگوی «راه‌اندازیِ دوباره»، ولی تلاش می‌ماند).
     *
     * @return int  امتیازِ پس‌گرفته‌شده
     */
    public static function voidExam(\App\Models\SmartExamAttempt $a): int
    {
        if (! self::ready('smart_exam_attempts')) {
            return 0;
        }

        return (int) \Illuminate\Support\Facades\DB::transaction(function () use ($a) {
            $xp = \App\Models\XpEntry::where('source_type', \App\Models\SmartExamReward::class)->where('source_id', $a->id);
            $removed = (int) (clone $xp)->sum('amount');
            $xp->delete();
            \App\Models\SmartExamReward::where('attempt_id', $a->id)->delete();
            RemediationService::forgetSources('exam', [$a->id]);
            $a->forceFill(['shadow' => true, 'rewarded' => false])->save();
            MasteryService::forgetMany([(int) $a->student_id]);

            return $removed;
        });
    }

    /** باطل‌کردنِ تلاشِ بازیِ «دنیای بازی»: سایه + پس‌گرفتنِ امتیاز و یادآوری‌ها. */
    public static function voidGame(\App\Models\EduGameAttempt $a): int
    {
        if (! self::ready('edu_game_attempts')) {
            return 0;
        }

        return (int) \Illuminate\Support\Facades\DB::transaction(function () use ($a) {
            $xp = \App\Models\XpEntry::where('source_type', \App\Models\EduGameAttempt::class)->where('source_id', $a->id);
            $removed = (int) (clone $xp)->sum('amount');
            $xp->delete();
            RemediationService::forgetSources('game', [$a->id]);
            $a->forceFill(['shadow' => true])->save();
            MasteryService::forgetMany([(int) $a->student_id]);

            return $removed;
        });
    }

    /** فقط ردیف‌های ثبت‌شدنی (برای خواننده‌های گزارش). */
    public static function scope($query, string $table, string $col = 'shadow')
    {
        return self::ready($table) ? $query->where($table . '.' . $col, false) : $query;
    }
}
