<?php

namespace Tests\Feature\Learning;

use App\Models\AttendanceRecord;
use App\Models\Badge;
use App\Models\Grade;
use App\Models\GradeColumn;
use App\Models\MissionCompletion;
use App\Models\Theme;
use App\Models\XpEntry;
use App\Services\GamificationService;
use App\Services\PointsAnalytics;
use App\Support\Islands;
use App\Support\Roles;
use App\Support\Streak;
use App\Support\XpRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsSchool;
use Tests\TestCase;

/** سه نفرِ اول + پیشرفتِ خود، زنجیره‌ی مهربان، و خاموش‌بودنِ امتیازِ منفیِ غیبت. */
class KindRankingTest extends TestCase
{
    use BuildsSchool, RefreshDatabase;

    /** ۶ بچه با امتیازِ ۶۰۰ تا ۱۰۰؛ نفرِ پنجم خودِ ماست. */
    private function sixKids(): array
    {
        $this->seedRoles();
        $school = $this->makeSchool();
        [$teacher, $classroom, $first] = $this->makeClass($school);
        $theme = Theme::firstOrCreate(['key' => 'stars'], ['name' => 'ستاره‌ها', 'emoji' => '⭐', 'is_active' => true, 'skin' => [], 'narrative' => []]);
        $kids = [$first];
        for ($i = 0; $i < 5; $i++) {
            $kids[] = $this->addStudent($school, $classroom);
        }
        foreach ($kids as $i => $k) {
            $k->forceFill(['theme_id' => $theme->id, 'name' => 'بچه‌ی شماره ' . $i])->save();
            XpEntry::create(['student_id' => $k->id, 'amount' => 600 - $i * 100, 'reason' => 'x', 'source_type' => 'test', 'source_id' => $i + 1]);
        }

        return [$school, $teacher, $classroom, $kids];
    }

    private function props($res): array
    {
        return $res->assertOk()->viewData('page')['props'];
    }

    public function test_student_sees_only_top_three_and_own_progress(): void
    {
        [, , , $kids] = $this->sixKids();
        $me = $kids[4];

        $p = $this->props($this->actingAs($me)->get(route('leaderboard')));
        $this->assertCount(3, $p['leaderboard']);
        $this->assertSame([1, 2, 3], array_column($p['leaderboard'], 'rank'));
        $this->assertFalse($p['me']['in_top']);
        $this->assertSame(200, $p['me']['xp']);
        $this->assertSame(200, end($p['me']['weeks']));
        $this->assertArrayNotHasKey('rank', $p['me']);

        $t = $this->props($this->actingAs($me)->get(route('my.team')));
        $this->assertCount(4, $t['mine']['members']);      // سه نفرِ اول + خودش
        $this->assertNull(collect($t['mine']['members'])->firstWhere('me', true)['rank']);
        $this->assertArrayNotHasKey('members', $t['teams'][0]);

        $d = $this->props($this->actingAs($me)->get('/dashboard'));
        $this->assertArrayNotHasKey('rank_class', $d['me']);
        $this->assertCount(3, $d['groups'][0]['top']);

        // نامِ نفرهای پایینِ جدول در هیچ‌کدام از این صفحه‌ها نیست
        foreach (['leaderboard', 'my.team', 'dashboard', 'gameworld', 'report'] as $r) {
            $this->assertStringNotContainsString($kids[5]->name, json_encode($this->props($this->actingAs($me)->get(route($r))), JSON_UNESCAPED_UNICODE), $r);
        }
    }

    public function test_trend_hides_rank_from_family_but_not_from_staff(): void
    {
        [, $teacher, , $kids] = $this->sixKids();
        $svc = app(PointsAnalytics::class);
        $this->assertStringNotContainsString('rank', json_encode($svc->studentTrend($kids[4], ranks: false)));
        $this->assertSame(5, $svc->studentTrend($kids[4])['summary']['class_rank'] ?? 5);

        $url = '/print/student/' . $kids[4]->id;
        $this->actingAs($teacher)->get($url)->assertOk()->assertSee('رتبه در کلاس');
        $this->actingAs($kids[4])->get($url)->assertOk()->assertDontSee('رتبه');
    }

    public function test_friday_and_one_rest_day_keep_the_streak(): void
    {
        $wed = Carbon::parse('2026-12-23');           // چهارشنبه
        $d = fn (int ...$ago) => array_map(fn ($n) => $wed->copy()->subDays($n)->toDateString(), $ago);

        $this->assertSame(0, Streak::count([], $wed));
        $this->assertSame(3, Streak::count($d(0, 1, 2), $wed));
        $this->assertSame(2, Streak::count($d(1, 2), $wed), 'امروز هنوز تمام نشده');
        // جمعه (۵ روز پیش) آزاد است و یک روزِ استراحت هم داریم (۲ روز پیش)
        $this->assertSame(6, Streak::count($d(0, 1, 3, 4, 6, 7), $wed));
        // دو روزِ استراحت در یک هفته زنجیره را تمام می‌کند
        $this->assertSame(2, Streak::count($d(0, 1, 4, 6, 7), $wed));
        // هفته‌ای یک روزِ ثابت استراحت: هیچ‌وقت نمی‌شکند
        $this->assertSame(17, Streak::count($d(...array_values(array_filter(range(0, 20), fn ($n) => $n % 7 !== 2 && $n !== 5))), $wed));
    }

    public function test_best_streak_is_remembered(): void
    {
        $this->seedRoles();
        [$teacher, $classroom, $student] = $this->makeClass($this->makeSchool());
        $m = \App\Models\Mission::forceCreate(['teacher_id' => $teacher->id, 'classroom_id' => $classroom->id, 'title' => 'x', 'type' => 'quiz']);
        foreach ([30, 31, 32, 33, 0] as $ago) {
            MissionCompletion::forceCreate(['mission_id' => $m->id, 'student_id' => $student->id, 'play_date' => now()->subDays($ago)->toDateString()]);
        }
        $this->assertSame(1, Streak::days($student));
        $this->assertGreaterThanOrEqual(4, Streak::best($student));
    }

    public function test_absence_costs_nothing_unless_the_school_turned_it_on(): void
    {
        $this->seedRoles();
        $school = $this->makeSchool();
        [$teacher, $classroom, $student] = $this->makeClass($school);
        $game = app(GamificationService::class);
        $rec = AttendanceRecord::forceCreate(['school_id' => $classroom->school_id, 'classroom_id' => $classroom->id, 'student_id' => $student->id, 'date' => now()->toDateString(), 'status' => 'absent']);
        $col = GradeColumn::forceCreate(['classroom_id' => $classroom->id, 'title' => 'انشا', 'type' => 'descriptive', 'max' => 20, 'school_id' => $classroom->school_id, 'teacher_id' => $teacher->id]);
        $grade = Grade::forceCreate(['grade_column_id' => $col->id, 'student_id' => $student->id, 'text' => 'غایب']);
        $absent = function () use ($rec, $grade, $col, $student, $teacher, $game) {
            $game->awardForAttendance($rec, $teacher);
            $game->awardForGrade($grade, $col, $teacher);

            return (int) XpEntry::where('student_id', $student->id)->sum('amount');
        };
        $this->assertSame(0, $absent());

        // مدرسه‌ای که قبلاً خودش مقدار گذاشته بود (بدونِ کلیدِ on) مثلِ قبل می‌ماند
        DB::table('schools')->where('id', $school->id)->update(['xp_rules' => json_encode(['attendance_absent' => ['amount' => 5]])]);
        XpRules::forget();
        $this->assertSame(-10, $absent());
    }

    public function test_absence_setting_round_trip(): void
    {
        foreach ([['on' => true, 'amount' => 3], ['on' => true, 'amount' => 6], ['on' => false, 'amount' => 6], ['on' => false, 'amount' => 3]] as $v) {
            $this->assertSame($v, XpRules::resolve(XpRules::diff(['attendance_absent' => $v]))['attendance_absent']);
        }
        $this->assertSame([], XpRules::diff(['attendance_absent' => ['on' => false, 'amount' => 3]]));
    }

    public function test_islands_grow_and_never_show_numbers(): void
    {
        $this->assertSame([0, 1, 1, 2, 3, 4], [Islands::stage(null, 0), Islands::stage(null, 1), Islands::stage(20, 5), Islands::stage(60, 5), Islands::stage(80, 5), Islands::stage(95, 9)]);
        $this->seedRoles();
        [, , $student] = $this->makeClass($this->makeSchool());
        $list = Islands::for($student);
        $this->assertSame(['ریاضی', 'فارسی', 'علوم'], array_column($list, 'name'));
        $this->assertArrayNotHasKey('mastery', $list[0]);
    }
}
