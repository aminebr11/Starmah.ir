<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Classroom;
use App\Models\EduGameAttempt;
use App\Models\ShadowMark;
use App\Models\SmartExamAttempt;
use App\Models\User;
use App\Services\ShadowService;
use App\Support\Jalali;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * «👻 ثبت نشود» — وقتی والد به‌جای دانش‌آموز جواب می‌دهد.
 * دانش‌آموز چیزی نمی‌فهمد؛ نمره، رتبه، امتیاز و سابقه‌ی یادگیری ثبت نمی‌شود و حقِ بقیه محفوظ می‌ماند.
 */
class ShadowController extends Controller
{
    private function myStudent(User $teacher, int $studentId): User
    {
        $ok = Classroom::where('teacher_id', $teacher->id)
            ->whereHas('students', fn ($q) => $q->where('users.id', $studentId))->exists();
        abort_unless($ok, 403);

        return User::findOrFail($studentId);
    }

    /** علامتِ زمان‌دار: همه‌ی آزمون‌ها/بازی‌ها/مسابقه‌های این معلم، از همین حالا. */
    public function store(Request $request): RedirectResponse
    {
        abort_unless(ShadowService::marksReady(), 422, 'اول به‌روزرسانیِ پایگاه‌داده (migrate) را اجرا کنید.');
        $teacher = $request->user();
        $d = $request->validate([
            'student_id' => ['required', 'integer'],
            'kinds' => ['required', 'in:' . implode(',', ShadowMark::KINDS)],
            'days' => ['nullable', 'integer', 'in:7,14,30'],
            'note' => ['nullable', 'string', 'max:200'],
        ]);
        $student = $this->myStudent($teacher, (int) $d['student_id']);
        ShadowMark::active()->where('teacher_id', $teacher->id)->where('student_id', $student->id)->update(['ended_at' => now()]);
        $mark = ShadowMark::create([
            'teacher_id' => $teacher->id, 'student_id' => $student->id, 'kinds' => $d['kinds'],
            'until' => ! empty($d['days']) ? now()->addDays((int) $d['days']) : null, 'note' => $d['note'] ?? null,
        ]);
        $what = ['all' => 'آزمون‌ها، بازی‌ها و مسابقه‌ها', 'exams' => 'آزمون‌ها', 'games' => 'بازی‌ها و مسابقه‌ها'][$d['kinds']];
        $until = $mark->until ? 'تا ' . Jalali::format($mark->until) : 'تا وقتی خاموشش کنید';
        AuditLog::record($teacher, '👻 ثبت نشود', "«{$student->name}»: {$what}، {$until}");

        return back()->with('flash', "👻 از همین حالا {$what}ِ «{$student->name}» ثبت نمی‌شود ({$until}). خودش چیزی نمی‌بیند.");
    }

    /** خاموش‌کردنِ علامتِ زمان‌دار (از این به بعد دوباره ثبت می‌شود). */
    public function end(Request $request, ShadowMark $mark): RedirectResponse
    {
        abort_unless((int) $mark->teacher_id === (int) $request->user()->id, 403);
        $mark->update(['ended_at' => now()]);
        $name = $mark->student?->name;
        AuditLog::record($request->user(), '👻 ثبت نشود', "«{$name}»: خاموش شد");

        return back()->with('flash', "✅ از این به بعد فعالیت‌های «{$name}» دوباره ثبت می‌شود.");
    }

    /** باطل‌کردنِ یک تلاشِ آزمونِ تمام‌شده (آزمونِ هوشمند یا آزمونِ کلاسی). */
    public function voidExam(Request $request, SmartExamAttempt $attempt): RedirectResponse
    {
        abort_unless(ShadowService::ready('smart_exam_attempts'), 422, 'اول به‌روزرسانیِ پایگاه‌داده (migrate) را اجرا کنید.');
        $exam = $attempt->exam()->withoutGlobalScopes()->first();
        abort_unless($exam && (int) $exam->teacher_id === (int) $request->user()->id, 403);
        if ($attempt->status === 'in_progress') {
            $attempt->forceFill(['shadow' => true])->save();
            $xp = 0;
        } else {
            $xp = $attempt->shadow ? 0 : ShadowService::voidExam($attempt);
        }
        // رتبه‌بندیِ ذخیره‌شده‌ی آزمونِ کلاسی هم تازه شود
        \App\Models\OnlineExam::forgetFinal($attempt->online_exam_id);
        $name = $attempt->student?->name;
        AuditLog::record($request->user(), '👻 ثبت نشود', "«{$name}» در آزمونِ «{$exam->title}»: باطل شد");

        return back()->with('flash', "👻 نمره‌ی «{$name}» در این آزمون باطل شد" . ($xp ? ' و ' . Jalali::fa((string) $xp) . ' امتیاز پس گرفته شد' : '') . '.');
    }

    /** باطل‌کردنِ یک تلاشِ بازیِ «دنیای بازی». */
    public function voidGame(Request $request, EduGameAttempt $attempt): RedirectResponse
    {
        abort_unless(ShadowService::ready('edu_game_attempts'), 422, 'اول به‌روزرسانیِ پایگاه‌داده (migrate) را اجرا کنید.');
        $game = $attempt->game()->withoutGlobalScopes()->first();
        abort_unless($game && (int) $game->teacher_id === (int) $request->user()->id, 403);
        $xp = $attempt->shadow ? 0 : ShadowService::voidGame($attempt);
        $name = $attempt->student?->name;
        AuditLog::record($request->user(), '👻 ثبت نشود', "«{$name}» در بازیِ «{$game->title}»: باطل شد");

        return back()->with('flash', "👻 نتیجه‌ی «{$name}» در این بازی باطل شد" . ($xp ? ' و ' . Jalali::fa((string) $xp) . ' امتیاز پس گرفته شد' : '') . '.');
    }

    /** «↩️ برگردان»: نتیجه‌ی باطل‌شده (یا ثبت‌نشده) دوباره حساب می‌شود، با امتیازش. */
    public function restoreExam(Request $request, SmartExamAttempt $attempt): RedirectResponse
    {
        $exam = $attempt->exam()->withoutGlobalScopes()->first();
        abort_unless($exam && (int) $exam->teacher_id === (int) $request->user()->id, 403);
        $xp = ShadowService::restore($attempt);
        \App\Models\OnlineExam::forgetFinal($attempt->online_exam_id);

        return $this->restored($request, $attempt->student?->name, "آزمونِ «{$exam->title}»", $xp);
    }

    public function restoreGame(Request $request, EduGameAttempt $attempt): RedirectResponse
    {
        $game = $attempt->game()->withoutGlobalScopes()->first();
        abort_unless($game && (int) $game->teacher_id === (int) $request->user()->id, 403);

        return $this->restored($request, $attempt->student?->name, "بازیِ «{$game->title}»", ShadowService::restore($attempt));
    }

    private function restored(Request $request, ?string $name, string $where, int $xp): RedirectResponse
    {
        AuditLog::record($request->user(), '👻 ثبت نشود', "«{$name}» در {$where}: برگردانده شد");

        return back()->with('flash', "↩️ نتیجه‌ی «{$name}» دوباره ثبت شد" . ($xp ? ' و ' . Jalali::fa((string) $xp) . ' امتیازش برگشت' : '') . '.');
    }
}
