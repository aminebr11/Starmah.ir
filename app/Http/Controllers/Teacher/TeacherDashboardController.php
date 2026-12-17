<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Models\Assignment;
use App\Models\Classroom;
use App\Models\DisciplineRecord;
use App\Support\Jalali;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TeacherDashboardController extends Controller
{
    public function index(Request $request): Response
    {
        $teacher = $request->user();
        app(\App\Services\BirthdayService::class)->runForSchool($teacher->school_id);
        // گزارشِ هفتگیِ والدین سرِ موعد (بعد از پاسخ، حداکثر هر ۳۰ دقیقه یک بار برای هر مدرسه)
        \Illuminate\Support\defer(fn () => rescue(fn () => app(\App\Services\WeeklyReportService::class)->runDue($teacher->school_id), null, false));

        $classrooms = Classroom::withCount('students')
            ->where('teacher_id', $teacher->id)
            ->get()
            ->map(fn ($c) => [
                'id' => $c->id, 'name' => $c->name, 'grade' => $c->grade,
                'join_code' => $c->join_code, 'students' => $c->students_count,
            ]);

        // اعلان‌های دیده‌نشده‌ی فیدِ یکپارچه (اطلاعیه، پیام، پاسخِ والدین، کاربرگ، …).
        // هر چه «مطالعه شد» یا حذف شود، از پیشخوان هم می‌رود.
        $unread = collect(\App\Support\Notifications::unread($teacher, 30));
        $dayAgo = now()->subDay();
        $isFresh = fn ($n) => isset($n['at']) && $n['at'] >= $dayAgo->timestamp;
        // آلارم: دیده‌نشده‌های ۲۴ ساعتِ اخیر؛ پنل: بقیه‌ی دیده‌نشده‌ها
        $alarms = $unread->filter($isFresh)->take(10)->values();
        $announcements = $unread->reject($isFresh)->take(5)->values();

        // تولدهای امروز که هنوز تبریک نگرفته‌اند — کارتِ بالای پیشخوان
        try {
            $birthdaysToday = collect(app(\App\Services\BirthdayService::class)->forTeacher($teacher))
                ->where('offset', 0)->where('sent', false)->values();
        } catch (\Throwable $e) {
            $birthdaysToday = collect();
        }

        return Inertia::render('Teacher/Dashboard', [
            'birthdaysToday' => $birthdaysToday,
            // 🛡️ ناظر: چند کلاس که مدیر به او سپرده (کارتِ میان‌بر به «نظارتِ کلاس‌ها»)
            'supervises' => count(\App\Support\ClassSupervision::classroomIds($teacher)),
            'classrooms' => $classrooms,
            'announcements' => $announcements,
            'alarms' => $alarms,
            'totals' => [
                'classrooms'  => $classrooms->count(),
                'students'    => $classrooms->sum('students'),
                'assignments' => Assignment::where('teacher_id', $teacher->id)->count(),
                'stars'       => DisciplineRecord::where('recorded_by', $teacher->id)->where('type', 'star')->count(),
            ],
        ]);
    }

    /** «دیدم» روی آلارمِ پیشخوان = «مطالعه شد» در همه‌جا (زنگوله، اعلان‌ها، پیشخوان). */
    public function dismissAlarm(Request $request): \Illuminate\Http\RedirectResponse
    {
        $key = (string) $request->validate(['id' => ['required', 'string', 'max:60']])['id'];
        \App\Support\Notifications::markRead($request->user(), $key);

        return back(303);
    }

    /** دفتر نمره: دانش‌آموزان × میانگین تسلط/امتیاز. */
    public function gradebook(Request $request): Response
    {
        $teacher = $request->user();
        $classroom = Classroom::where('teacher_id', $teacher->id)->first();

        $rows = [];
        if ($classroom) {
            $students = $classroom->students()->withXp()->get();
            $mastery = app(\App\Services\MasteryService::class)->forStudents($students->pluck('id')->all());
            // ستاره‌های همه با یک کوئری (نه یکی برای هر دانش‌آموز)
            $stars = DisciplineRecord::whereIn('student_id', $students->pluck('id'))->where('type', 'star')
                ->groupBy('student_id')->selectRaw('student_id, SUM(points) as s')->pluck('s', 'student_id');
            $rows = $students->map(fn ($s) => [
                'id' => $s->id, 'name' => $s->name,
                'xp' => $s->totalXp(),
                'mastery' => $mastery[$s->id]['overall'] ?? null,
                'stars' => (int) ($stars[$s->id] ?? 0),
            ])->sortByDesc('xp')->values();
        }

        return Inertia::render('Teacher/Gradebook', [
            'classroom' => $classroom?->only('name'),
            'rows' => $rows,
        ]);
    }

    /** انضباط: لیست رکوردها + دانش‌آموزان برای ثبت سریع. */
    public function discipline(Request $request): Response
    {
        $teacher = $request->user();
        $classroom = Classroom::where('teacher_id', $teacher->id)->first();

        $students = $classroom ? $classroom->students()->get(['users.id', 'name'])
            ->map(fn ($s) => ['id' => $s->id, 'name' => $s->name]) : collect();

        $records = DisciplineRecord::where('recorded_by', $teacher->id)
            ->with('student:id,name')->latest()->limit(40)->get()
            ->map(fn ($r) => [
                'student' => $r->student?->name, 'type' => $r->type,
                'points' => $r->points, 'note' => $r->note,
                'date' => Jalali::format($r->created_at),
            ]);

        return Inertia::render('Teacher/Discipline', [
            'students' => $students->values(),
            'records'  => $records,
        ]);
    }

    /** گزارش کلی کلاس (تحلیل عملکرد). */
    public function reports(Request $request, \App\Services\AnalyticsService $analytics, \App\Services\CrossSubjectService $cross): Response
    {
        $teacher = $request->user();
        $classroom = Classroom::where('teacher_id', $teacher->id)->first();

        // تحلیلِ درس‌به‌درسِ همه‌ی کلاس‌های این معلم
        $studentIds = \App\Models\User::whereHas('classrooms', fn ($q) => $q->where('teacher_id', $teacher->id))
            ->pluck('id')->unique();

        $classIds = $classroom ? $classroom->students()->pluck('users.id') : collect();

        return Inertia::render('Teacher/Reports', [
            'classroom' => $classroom?->only('name'),
            'report'    => $classroom ? $analytics->classroomReport($classroom) : null,
            'crossSubject' => $cross->forStudents($studentIds),
            'studentCount' => $studentIds->count(),
            'trend'   => $classIds->isNotEmpty() ? $analytics->dailyXpSeries($classIds, 28) : [],
            // روندِ هفتگیِ امتیاز و رتبه برای نمودارِ گزارشِ معلم (یک دانش‌آموزِ انتخابی)
            'studentTrend' => ($sid = (int) $request->query('student'))
                && $studentIds->contains($sid)
                ? app(\App\Services\PointsAnalytics::class)->studentTrend(\App\Models\User::find($sid))
                : null,
            'trendStudent' => isset($sid) && $studentIds->contains($sid) ? \App\Models\User::find($sid)?->name : null,
            'heatmap' => $classIds->isNotEmpty() ? $analytics->activityHeatmap($classIds, 6) : null,
            // نقشه‌ی تسلطِ کلاس (دانش‌آموز × مبحث) و «چه کسی امروز کمک لازم دارد»
            'masteryGrid' => fn () => $classroom
                ? \App\Support\MasteryGrid::build($classroom->students()->orderBy('users.name')->get(['users.id', 'users.name']))
                : null,
        ]);
    }

    public function show(Request $request, Classroom $classroom): Response
    {
        abort_unless($classroom->teacher_id === $request->user()->id, 403);

        $list = $classroom->students()->with('theme:id,name,emoji')->withXp()->get();
        $masteryMap = app(\App\Services\MasteryService::class)->forStudents($list->pluck('id')->all());
        // «👻 ثبت نشود»ِ روشنِ همین معلم (فقط روی صفحه‌ی معلم)
        $marks = \App\Services\ShadowService::marksReady()
            ? \App\Models\ShadowMark::active()->where('teacher_id', $request->user()->id)->whereIn('student_id', $list->pluck('id'))->get()->keyBy('student_id')
            : collect();
        $students = $list->map(fn ($s) => \App\Support\StudentRecordData::row($s) + [
            'shadow' => ($m = $marks->get($s->id)) ? ['id' => $m->id, 'kinds' => $m->kinds,
                'until' => $m->until ? \App\Support\Jalali::format($m->until) : null] : null,
            'id'   => $s->id,
            'name' => $s->name,
            'phone' => $s->phone,
            'national_id' => $s->national_id,
            'avatar' => $s->avatar_url,
            'theme_id' => $s->theme_id,
            'team' => $s->theme ? "{$s->theme->emoji} {$s->theme->name}" : null,
            'team_name'  => $s->theme?->name,
            'team_emoji' => $s->theme?->emoji,
            'xp'   => $s->totalXp(),
            'avg'  => $masteryMap[$s->id]['overall'] ?? null,
            'mastery_level' => $masteryMap[$s->id]['level']['label'] ?? null,
        ])->sortByDesc('xp')->values();

        $themes = \App\Models\Theme::where('is_active', true)->where('key', '!=', 'brand')
            ->orderBy('sort')->get(['id', 'name', 'emoji'])
            ->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'emoji' => $t->emoji]);

        return Inertia::render('Teacher/Classroom', [
            'classroom' => [
                'id' => $classroom->id, 'name' => $classroom->name,
                'grade' => $classroom->grade, 'join_code' => $classroom->join_code,
                // ظرفیتِ باقی‌مانده، تا معلم پیش از پر کردنِ فرم بداند جا هست یا نه
                'capacity' => $classroom->school?->maxStudentsPerClass(),
                'expired'  => (bool) $classroom->school?->isExpired(),
            ],
            'students'  => $students,
            'themes'    => $themes,
            'grades'    => \App\Http\Controllers\Teacher\StudentController::grades($request->user()),
            'shadowReady' => \App\Services\ShadowService::marksReady(),
        ]);
    }

    /** تغییر تیم/گروهِ یک دانش‌آموزِ کلاس خودم (فقط معلم؛ دانش‌آموز نمی‌تواند). */
    public function setTeam(Request $request, \App\Models\User $user): \Illuminate\Http\RedirectResponse
    {
        $teacher = $request->user();
        $inMyClass = Classroom::where('teacher_id', $teacher->id)
            ->whereHas('students', fn ($q) => $q->where('users.id', $user->id))->exists();
        abort_unless($inMyClass, 403);

        $data = $request->validate(['theme_id' => ['required', 'exists:themes,id']]);
        $theme = \App\Models\Theme::where('is_active', true)->findOrFail($data['theme_id']);
        $user->update(['theme_id' => $theme->id]);

        \App\Models\AuditLog::record($teacher, 'تغییر تیم دانش‌آموز', "تیمِ «{$user->name}» به «{$theme->emoji} {$theme->name}» تغییر کرد");

        return back()->with('flash', "تیمِ «{$user->name}» به «{$theme->name}» تغییر کرد ✅");
    }

    /** میان‌بر: کلاسِ خودِ معلم (برای منوی «دانش‌آموزان من»). */
    public function myClass(Request $request): Response
    {
        $classroom = Classroom::where('teacher_id', $request->user()->id)->first();
        if (! $classroom) {
            return Inertia::render('Teacher/Classroom', ['classroom' => null, 'students' => []]);
        }
        return $this->show($request, $classroom);
    }
}
