<?php

namespace App\Services;

use App\Models\ActivityResult;
use App\Models\ActivityAward;
use App\Models\Announcement;
use App\Models\AttendanceRecord;
use App\Models\Badge;
use App\Models\ClassActivity;
use App\Models\Season;
use App\Models\SkillMastery;
use App\Models\User;
use App\Models\XpEntry;
use App\Support\XpRules;
use Illuminate\Support\Facades\DB;

/**
 * منطق گیمیفیکیشن: ثبت نتیجه‌ی فعالیت، اعطای XP در دفترکل،
 * به‌روزرسانی تسلط بر مهارت، و اعطای نشان.
 *
 * موتور واحد XP: همه‌ی بخش‌ها (حضور و غیاب، آزمون، بازی، انضباط، تکلیف)
 * از این سرویس برای ثبت امتیاز استفاده می‌کنند تا منبع امتیاز یکسان باشد.
 */
class GamificationService
{
    /** جدول امتیاز پایه‌ی موتور واحد (قابل تنظیم). */
    public const XP = [
        'attendance_present' => 2,
        'attendance_late'    => -1,
        'attendance_absent'  => -3,
        'attendance_excused' => 0,
    ];
    /**
     * کارِ امتیازیِ یک دانش‌آموز، نوبتی: درخواستِ دوم (دو بار زدنِ سریع یا ارسالِ دوباره‌ی اینترنتِ ضعیف)
     * صبر می‌کند تا اولی ثبت شود؛ پس بررسیِ «قبلاً گرفته؟» باید داخلِ همین تابع باشد.
     */
    public static function oneAtATime(int $studentId, \Closure $fn): mixed
    {
        return DB::transaction(function () use ($studentId, $fn) {
            User::withoutGlobalScopes()->whereKey($studentId)->lockForUpdate()->value('id');

            return $fn();
        });
    }

    /**
     * امتیازِ گره‌خورده به یک منبع را «در همان‌جا» تازه می‌کند: تاریخ و فصلِ اصلی می‌ماند،
     * تا اصلاحِ یک نمره‌ی قدیمی امتیازِ این هفته را عوض نکند.
     */
    private function putForSource(User $student, int $amount, string $reason, ?User $by, string $type, int $id): void
    {
        $rows = XpEntry::where('source_type', $type)->where('source_id', $id)->orderBy('id')->get();
        $keep = $rows->shift();
        if ($rows->isNotEmpty()) {
            XpEntry::whereIn('id', $rows->pluck('id'))->delete();
        }
        if ($amount === 0) {
            $keep?->delete();
        } elseif ($keep) {
            $keep->fill(['student_id' => $student->id, 'amount' => $amount, 'reason' => $reason])->save();
        } else {
            $this->award($student, $amount, $reason, $by, $type, $id);
        }
    }

    /**
     * نتیجه‌ی یک جلسه‌ی تمرین را ثبت و پاداش می‌دهد.
     *
     * @param  array  $perSkill  [skill_id => ['correct'=>int,'total'=>int]]
     * @return array{xp:int, badges:array}
     */
    public function recordPractice(User $student, int $score, int $max, int $xp, ?int $skillId, array $perSkill = [], ?int $themeId = null): array
    {
        return DB::transaction(function () use ($student, $score, $max, $xp, $skillId, $perSkill, $themeId) {
            $accuracy = $max > 0 ? round($score / $max * 100, 2) : 0;

            $result = ActivityResult::create([
                'student_id'   => $student->id,
                'skill_id'     => $skillId,
                'classroom_id' => $student->classrooms()->value('classrooms.id'),
                'theme_id'     => $themeId ?? $student->theme_id,
                'score'        => $score,
                'max_score'    => $max,
                'accuracy'     => $accuracy,
            ]);

            if ($xp > 0) {
                XpEntry::create([
                    'student_id'  => $student->id,
                    'season_id'   => $this->activeSeasonId($student),
                    'amount'      => $xp,
                    'reason'      => 'تمرین',
                    'source_type' => ActivityResult::class,
                    'source_id'   => $result->id,
                ]);
            }

            foreach ($perSkill as $sid => $stat) {
                $this->updateMastery($student, (int) $sid, $stat['correct'] ?? 0, $stat['total'] ?? 0);
            }

            $badges = $this->checkBadges($student);

            return ['xp' => $xp, 'badges' => $badges];
        });
    }

    /**
     * اعطای امتیازِ یک فعالیت کلاسی به یک دانش‌آموز (یک‌بار).
     * هم در activity_awards ثبت می‌شود هم در دفترکل XP می‌نشیند.
     *
     * @return bool آیا امتیاز داده شد (false اگر قبلاً داده شده بود)
     */
    public function awardActivity(ClassActivity $activity, User $student, ?User $by = null): bool
    {
        // قاعده‌ی امتیازِ مدرسه (خاموش → هیچ امتیازی ثبت نمی‌شود)
        $points = XpRules::apply($student, 'class_activity', (int) $activity->points);
        if ($points === 0 && (int) $activity->points !== 0) {
            return false;
        }

        return self::oneAtATime($student->id, function () use ($activity, $student, $by, $points) {
            if (ActivityAward::where('class_activity_id', $activity->id)->where('student_id', $student->id)->exists()) {
                return false;
            }
            $award = ActivityAward::create([
                'class_activity_id' => $activity->id,
                'student_id'        => $student->id,
                'points'            => $points,
                'awarded_by'        => $by?->id,
            ]);

            XpEntry::create([
                'student_id'  => $student->id,
                'season_id'   => $this->activeSeasonId($student),
                'amount'      => $points,
                'reason'      => ClassActivity::typeLabel($activity->type) . ' — ' . $activity->title,
                'source_type' => ActivityAward::class,
                'source_id'   => $award->id,
                'awarded_by'  => $by?->id,
            ]);

            return true;
        });
    }

    /** اعطای XP دستی (توسط معلم/ادمین) */
    public function awardXp(User $student, int $amount, string $reason, ?User $by = null): XpEntry
    {
        return $this->award($student, $amount, $reason, $by);
    }

    /**
     * اعطای امتیاز با «قاعده‌ی امتیازِ مدرسه» (XpRules): مقدار طبقِ تنظیمِ مدیر تغییر می‌کند
     * و اگر منبع خاموش یا مقدار صفر شود، هیچ ردیفی ثبت نمی‌شود (null).
     */
    public function awardRule(string $rule, User $student, int $amount, string $reason, ?User $by = null, ?string $sourceType = null, ?int $sourceId = null, bool $notify = false): ?XpEntry
    {
        $original = $amount;
        $amount = XpRules::apply($student, $rule, $amount);
        if ($amount === 0 && $original !== 0) {
            return null;   // منبع خاموش است (رفتارِ قبلیِ ردیف‌های صفر دست نمی‌خورد)
        }

        return $this->award($student, $amount, $reason, $by, $sourceType, $sourceId, $notify);
    }

    /**
     * موتور واحد اعطای امتیاز — منبعِ یگانه‌ی همه‌ی XPهای سیستم.
     * با تعیین source، رکورد به منبعش گره می‌خورد و قابل جایگزینی (idempotent) است.
     */
    public function award(User $student, int $amount, string $reason, ?User $by = null, ?string $sourceType = null, ?int $sourceId = null, bool $notify = false): XpEntry
    {
        $entry = XpEntry::create([
            'student_id'  => $student->id,
            'season_id'   => $this->activeSeasonId($student),
            'amount'      => $amount,
            'reason'      => $reason,
            'awarded_by'  => $by?->id,
            'source_type' => $sourceType,
            'source_id'   => $sourceId,
        ]);

        if ($notify && $student->school_id) {
            $ann = Announcement::create([
                'school_id' => $student->school_id,
                'sender_id' => $by?->id,
                'title'     => ($amount >= 0 ? '➕ ' : '➖ ') . $reason,
                'audience'  => 'personal',
                'body'      => ($amount >= 0 ? "امتیاز جدید گرفتی: +{$amount}" : "امتیاز کم شد: {$amount}") . " ({$reason})",
            ]);
            $ann->recipients()->sync([$student->id]);
        }

        return $entry;
    }

    /** جدول امتیازِ دفتر کلاسی (توصیفی/تکلیف). */
    public const GRADE_XP = [
        'descriptive' => ['خیلی خوب' => 20, 'خوب' => 15, 'قابل قبول' => 10, 'نیاز به تلاش' => 5, 'غایب' => -5],
        'homework'    => ['کامل' => 15, 'ناقص' => 8, 'انجام نداده' => -5, 'غایب' => -5],
    ];

    /**
     * ثبت امتیازِ یک نمره‌ی دفتر کلاسی (idempotent بر اساس منبعِ Grade).
     */
    public function awardForGrade(\App\Models\Grade $grade, \App\Models\GradeColumn $col, ?User $by = null): void
    {
        $student = User::find($grade->student_id);
        if (! $student) {
            return;
        }
        $type = $col->score_type ?: $col->type;
        if ($type === 'numeric') {
            $max = (float) ($col->max ?: 20);
            // نمره‌ی بالاتر از بارم (اشتباهِ تایپی یا نمره‌ی تشویقی) بیشتر از ۲۰ امتیاز نمی‌دهد
            $amount = ($grade->score !== null && $max > 0) ? (int) round(max(0, min(1, $grade->score / $max)) * 20) : 0;
        } else {
            $amount = self::GRADE_XP[$type][$grade->text] ?? 0;
            // بچه‌ی غایب (شاید بیمار) فقط وقتی امتیاز از دست می‌دهد که مدرسه امتیازِ «غیبت» را روشن کرده باشد
            if ($grade->text === 'غایب' && ! XpRules::enabled($student->school_id, 'attendance_absent')) {
                $amount = 0;
            }
        }
        if ($amount !== 0) {
            $amount = XpRules::apply($student, match ($type) {
                'numeric'  => 'grade_numeric',
                'homework' => 'grade_homework',
                default    => 'grade_descriptive',
            }, $amount);
        }
        $label = trim(($col->lesson ? $col->lesson . ' — ' : '') . ($col->title ?: 'نمره‌ی کلاسی'));
        $this->putForSource($student, $amount, '📔 ' . $label, $by, \App\Models\Grade::class, $grade->id);
    }

    /**
     * ثبت امتیاز حضور و غیاب برای یک رکورد (idempotent: امتیاز قبلیِ همان رکورد جایگزین می‌شود).
     */
    public function awardForAttendance(AttendanceRecord $record, ?User $by = null): void
    {
        $student = $record->student ?? User::find($record->student_id);
        if (! $student) {
            return;
        }
        $amount = self::XP['attendance_' . $record->status] ?? 0;
        if ($amount !== 0) {
            $amount = XpRules::apply($student, 'attendance_' . $record->status, $amount);
        }
        $labels = ['present' => 'حضور', 'late' => 'تأخیر', 'absent' => 'غیبت', 'excused' => 'مرخصی'];
        $this->putForSource($student, $amount, '✅ ' . ($labels[$record->status] ?? 'حضور و غیاب'),
            $by, AttendanceRecord::class, $record->id);
    }

    /** میانگین متحرک ساده برای تسلط بر مهارت (۰..۱۰۰) */
    public function updateMastery(User $student, int $skillId, int $correct, int $total): void
    {
        if ($total <= 0) {
            return;
        }
        $sessionPct = (int) round($correct / $total * 100);

        $m = SkillMastery::firstOrNew([
            'student_id' => $student->id,
            'skill_id'   => $skillId,
        ]);

        // میانگین وزنی: ۷۰٪ تاریخچه + ۳۰٪ جلسه‌ی جدید
        $m->mastery = $m->exists ? (int) round($m->mastery * 0.7 + $sessionPct * 0.3) : $sessionPct;
        $m->attempts = ($m->attempts ?? 0) + 1;
        $m->last_practiced_at = now();
        $m->save();
    }

    /** اعطای نشان‌های ساده بر اساس آستانه‌ها (قابل توسعه) */
    public function checkBadges(User $student): array
    {
        $awarded = [];

        $rules = [
            // ۷ روزِ «پیاپی» تمرین (مأموریت یا مرور) — نه ۷ نتیجه در هر زمانی
            'streak-7' => fn () => \App\Support\Streak::days($student) >= 7,
            'king-mul' => fn () => SkillMastery::where('student_id', $student->id)->where('mastery', '>=', 90)->exists(),
        ];
        // نشانِ زنجیره در مدرسه‌هایی که داده‌ی نمونه ندارند هم باید وجود داشته باشد
        $defaults = ['streak-7' => ['name' => '۷ روز پیاپی', 'emoji' => '🔥', 'description' => 'هفت روزِ پشت‌سرِهم تمرین کردی']];

        foreach ($rules as $key => $passes) {
            $badge = isset($defaults[$key])
                ? Badge::firstOrCreate(['key' => $key], $defaults[$key])
                : Badge::where('key', $key)->first();
            if (! $badge) {
                continue;
            }
            $has = $student->badges()->where('badges.id', $badge->id)->exists();
            if (! $has && $passes()) {
                // دو درخواستِ هم‌زمان → فقط یکی نشان را می‌دهد (کلیدِ یکتا دارد)
                if (! $student->badges()->syncWithoutDetaching([$badge->id => ['awarded_at' => now()]])['attached']) {
                    continue;
                }
                $awarded[] = ['name' => $badge->name, 'emoji' => $badge->emoji];
            }
        }

        return $awarded;
    }

    public function activeSeasonId(User $student): ?int
    {
        if (! $student->school_id) {
            return null;
        }
        return Season::where('school_id', $student->school_id)
            ->where('is_active', true)
            ->orderByDesc('starts_at')
            ->value('id');
    }
}
