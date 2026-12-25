<?php

namespace Tests\Feature\Shadow;

use App\Models\ClassActivity;
use App\Models\EduGame;
use App\Models\EduGameAttempt;
use App\Models\EduGameQuestion;
use App\Models\LiveContest;
use App\Models\LiveContestPlayer;
use App\Models\OnlineRoom;
use App\Models\Remediation;
use App\Models\Setting;
use App\Models\ShadowMark;
use App\Models\SmartExam;
use App\Models\SmartExamAttempt;
use App\Models\SmartExamQuestion;
use App\Models\XpEntry;
use App\Services\ShadowService;
use App\Services\WeeklyReportService;
use App\Support\OnlineAccess;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsSchool;
use Tests\TestCase;

/** «👻 ثبت نشود»: شرکتِ والد به‌جای دانش‌آموز — ادامه می‌دهد ولی رتبه/امتیاز/سابقه ثبت نمی‌شود. */
class ShadowTest extends TestCase
{
    use BuildsSchool, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        OnlineAccess::forget();
        ShadowService::forget();
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function travelMs(int $ms): void
    {
        Carbon::setTestNow(Carbon::now()->addMilliseconds($ms));
    }

    private function liveRoom(): array
    {
        $this->seedRoles();
        $school = $this->makeSchool();
        [$teacher, $classroom, $student] = $this->makeClass($school);
        $other = $this->makeUser($school, Roles::STUDENT);
        DB::table('classroom_student')->insert(['classroom_id' => $classroom->id, 'student_id' => $other->id]);
        $admin = $this->makeUser($school, Roles::SCHOOL_ADMIN);
        $super = $this->makeUser(null, Roles::SUPER_ADMIN);
        $this->actingAs($super)->put(route('admin.online.school', $school), ['enabled' => true, 'max' => 40])->assertRedirect();
        OnlineAccess::forget();
        $this->actingAs($admin)->post(route('school.online.grant'), ['user' => $teacher->id, 'field' => 'can_host', 'value' => true])->assertRedirect();
        $this->actingAs($teacher)->post(route('teacher.online.store'), ['title' => 'ریاضی', 'classroom_id' => $classroom->id, 'duration_min' => 45])->assertRedirect();
        $room = OnlineRoom::firstOrFail();
        foreach ([$teacher, $student, $other] as $u) {
            $this->actingAs($u)->postJson(route('online.join', $room))->assertOk();
        }

        return [$teacher, $classroom, $student, $other, $room->fresh()];
    }

    private function sync($room, $user): array
    {
        return $this->actingAs($user)->postJson(route('online.sync', $room), ['v' => 0])->assertOk()->json();
    }

    private function answerAll($room, $user, bool $right): void
    {
        for ($i = 0; $i < 3; $i++) {
            $e = $this->sync($room, $user)['exam'];
            if ($e['phase'] !== 'question') {
                return;
            }
            $q = $e['q'];
            $value = $q['type'] === 'blank' ? ($right ? 'تهران' : 'شیراز') : ($right ? ($q['type'] === 'mc' ? '۵' : 'درست') : ($q['type'] === 'mc' ? '۴' : 'نادرست'));
            $this->actingAs($user)->postJson(route('online.exam.answer', $room), ['k' => $e['k'], 'value' => $value])->assertOk();
        }
    }

    private function questions(): array
    {
        return [
            ['type' => 'mc', 'prompt' => '۲+۳ چند می‌شود؟', 'choices' => [['value' => '۴'], ['value' => '۵', 'correct' => true], ['value' => '۶']]],
            ['type' => 'tf', 'prompt' => 'خورشید یک ستاره است.', 'choices' => [['value' => 'درست', 'correct' => true], ['value' => 'نادرست']]],
            ['type' => 'blank', 'prompt' => 'پایتخت ایران …… است.', 'answer' => 'تهران'],
        ];
    }

    /** آزمونِ کلاسی: معلم وسطِ آزمون 👻 می‌زند؛ دانش‌آموز عادی ادامه می‌دهد ولی در رتبه‌ی بقیه و امتیاز نیست. */
    public function test_online_exam_shadow_student_continues_but_is_not_ranked_or_rewarded(): void
    {
        [$teacher, , $student, $other, $room] = $this->liveRoom();
        $this->actingAs($teacher)->postJson(route('online.exam.start', $room), ['mode' => 'free', 'questions' => $this->questions(), 'seconds' => 20, 'total_min' => 1])->assertOk();
        $this->travelMs(3100);

        // فقط معلم؛ دانش‌آموز نمی‌تواند
        $this->actingAs($student)->postJson(route('online.exam.control', $room), ['action' => 'shadow', 'user_id' => $student->id, 'on' => true])->assertForbidden();
        $this->actingAs($teacher)->postJson(route('online.exam.control', $room), ['action' => 'shadow', 'user_id' => $student->id, 'on' => true])->assertOk()->assertJsonPath('on', true);

        // سایه همه را درست می‌زند، دیگری همه را غلط — ولی اولِ جدول دیگری است
        $this->answerAll($room, $student, true);
        $this->answerAll($room, $other, false);
        $mine = $this->sync($room, $student);
        $this->assertStringNotContainsString('shadow', json_encode($mine['exam']));
        $rows = $this->sync($room, $teacher)['exam']['rows'];
        $this->assertTrue(collect($rows)->firstWhere('id', $student->id)['shadow']);
        $this->assertFalse(collect($rows)->firstWhere('id', $other->id)['shadow']);

        $this->travelMs(70000);
        $this->sync($room, $teacher);
        $theirs = $this->sync($room, $other)['exam'];
        $this->assertSame('end', $theirs['phase']);
        $this->assertNotContains($student->name, array_column($theirs['result']['top'], 'name'));
        $this->assertStringNotContainsString($student->name, json_encode($theirs['result'], JSON_UNESCAPED_UNICODE));
        $this->assertSame(1, $theirs['result']['place'] ?? null);

        // خودش جایگاهِ «انگار شمرده شده» را می‌بیند
        $own = $this->sync($room, $student)['exam']['result'];
        $this->assertSame(1, $own['place'] ?? null);
        $this->assertStringNotContainsString('shadow', json_encode($own));

        $a = SmartExamAttempt::where('student_id', $student->id)->firstOrFail();
        $this->assertTrue((bool) $a->shadow);
        $this->assertSame('completed', $a->status);
        $this->assertSame(0, (int) XpEntry::where('student_id', $student->id)->sum('amount'));
        $this->assertSame(0, Remediation::where('student_id', $student->id)->count());
        $this->assertSame(0, DB::table('practice_answers')->where('student_id', $student->id)->count());
    }

    /** باطل‌کردن بعد از پایان: امتیازِ داده‌شده پس گرفته می‌شود و دوباره روشن نمی‌شود. */
    public function test_online_exam_void_after_end_removes_xp(): void
    {
        [$teacher, , $student, $other, $room] = $this->liveRoom();
        $this->actingAs($teacher)->postJson(route('online.exam.start', $room), ['mode' => 'free', 'questions' => $this->questions(), 'seconds' => 20, 'total_min' => 1])->assertOk();
        $this->travelMs(3100);
        $this->answerAll($room, $student, true);
        $this->answerAll($room, $other, true);
        $this->travelMs(70000);
        $this->sync($room, $teacher);
        $this->assertGreaterThan(0, (int) XpEntry::where('student_id', $student->id)->sum('amount'));

        $this->actingAs($teacher)->postJson(route('online.exam.control', $room), ['action' => 'shadow', 'user_id' => $student->id, 'on' => true])->assertOk();
        $this->assertSame(0, (int) XpEntry::where('student_id', $student->id)->sum('amount'));
        $this->assertGreaterThan(0, (int) XpEntry::where('student_id', $other->id)->sum('amount'));
        $this->actingAs($teacher)->postJson(route('online.exam.control', $room), ['action' => 'shadow', 'user_id' => $other->id, 'on' => false])->assertOk();   // باطل نبود: بی‌اثر
        $top = $this->sync($room, $other)['exam']['result']['top'] ?? [];
        $this->assertNotContains($student->name, array_column($top, 'name'));

        // ↩️ برگردان: همان امتیاز و جا در رتبه‌بندی
        $xp = (int) XpEntry::where('student_id', $other->id)->sum('amount');
        $this->actingAs($teacher)->postJson(route('online.exam.control', $room), ['action' => 'shadow', 'user_id' => $student->id, 'on' => false])->assertOk();
        $this->assertSame($xp, (int) XpEntry::where('student_id', $student->id)->sum('amount'));
        $this->assertContains($student->name, array_column($this->sync($room, $other)['exam']['result']['top'] ?? [], 'name'));
    }

    private function contest(): array
    {
        $this->seedRoles();
        [$teacher, $classroom, $student] = $this->makeClass($this->makeSchool());
        $b = $this->addStudent($teacher->school, $classroom);
        $c = $this->addStudent($teacher->school, $classroom);
        $this->actingAs($teacher)->post(route('teacher.live.store'), [
            'title' => 'مسابقه', 'classroom_id' => $classroom->id, 'mode' => 'manual', 'seconds' => 20,
            'questions' => [['prompt' => '۲ + ۳ = ?', 'choices' => ['۴', '۵', '۶'], 'answer' => 1]],
        ])->assertSessionHasNoErrors()->assertRedirect();
        $contest = LiveContest::firstOrFail();
        foreach ([$student, $b, $c] as $u) {
            $this->actingAs($u)->get(route('live.play', $contest))->assertOk();
        }
        $this->actingAs($teacher)->postJson(route('teacher.live.go', $contest), ['action' => 'start']);
        $this->travel(4)->seconds();
        // سرعت = رتبه: student اول، b دوم، c سوم
        foreach ([$student, $b, $c] as $u) {
            $this->actingAs($u)->postJson(route('live.answer', $contest), ['q' => 0, 'choice' => 1])->assertOk();
            $this->travel(2)->seconds();
        }

        return [$teacher, $student, $b, $c, $contest];
    }

    /** مسابقه‌ی زنده: بازیکنِ سایه از جدول بیرون است و سکوی اول به نفرِ بعدی می‌رسد. */
    public function test_live_contest_shadow_player_is_hidden_and_podium_moves_up(): void
    {
        [$teacher, $student, $b, $c, $contest] = $this->contest();
        $this->actingAs($student)->postJson(route('teacher.live.shadow', $contest), ['student_id' => $student->id, 'on' => true])->assertForbidden();
        $this->actingAs($teacher)->postJson(route('teacher.live.shadow', $contest), ['student_id' => $student->id, 'on' => true])->assertOk();
        $roster = $this->actingAs($teacher)->getJson(route('teacher.live.state', $contest))->json('roster');
        $this->assertTrue(collect($roster)->firstWhere('id', $student->id)['shadow']);

        $this->actingAs($teacher)->postJson(route('teacher.live.go', $contest), ['action' => 'reveal']);
        $poll = $this->actingAs($b)->getJson(route('live.poll', $contest))->json();
        $this->assertSame(1, $poll['me']['rank']);
        $this->assertStringNotContainsString($student->name, json_encode($poll, JSON_UNESCAPED_UNICODE));
        // خودش جای خودش را می‌بیند
        $this->assertSame(1, $this->actingAs($student)->getJson(route('live.poll', $contest))->json('me.rank'));

        $this->actingAs($teacher)->postJson(route('teacher.live.go', $contest), ['action' => 'next'])->assertJsonPath('phase', 'end');
        $this->assertSame(0, (int) XpEntry::where('student_id', $student->id)->sum('amount'));
        // اول: ۲ + ۳ + ۱۵
        $this->assertSame(20, (int) XpEntry::where('student_id', $b->id)->where('source_type', 'live_contest')->sum('amount'));
        $this->assertSame(15, (int) XpEntry::where('student_id', $c->id)->where('source_type', 'live_contest')->sum('amount'));
        $this->assertTrue((bool) LiveContestPlayer::where('student_id', $student->id)->value('shadow'));
    }

    /** باطل‌کردنِ بازیکن بعد از پایانِ مسابقه: امتیازش برمی‌گردد و جدولِ نتیجه‌ها دوباره رتبه می‌خورد. */
    public function test_live_contest_void_after_end_fixes_results(): void
    {
        [$teacher, $student, $b, , $contest] = $this->contest();
        $this->actingAs($teacher)->postJson(route('teacher.live.go', $contest), ['action' => 'reveal']);
        $this->actingAs($teacher)->postJson(route('teacher.live.go', $contest), ['action' => 'next'])->assertJsonPath('phase', 'end');
        $this->assertSame(20, (int) XpEntry::where('student_id', $student->id)->sum('amount'));

        $this->actingAs($teacher)->postJson(route('teacher.live.shadow', $contest), ['student_id' => $student->id, 'on' => true])->assertOk();
        $this->assertSame(0, (int) XpEntry::where('student_id', $student->id)->sum('amount'));
        $this->assertNull(\App\Models\LiveContestResult::where('student_id', $student->id)->first());
        $this->assertSame(1, (int) \App\Models\LiveContestResult::where('student_id', $b->id)->value('rank'));

        // ↩️ برگردان
        $this->actingAs($teacher)->postJson(route('teacher.live.shadow', $contest), ['student_id' => $student->id, 'on' => false])->assertOk()->assertJson(['restored' => 20]);
        $this->postJson(route('teacher.live.shadow', $contest), ['student_id' => $student->id, 'on' => false])->assertOk();
        $this->assertSame(20, (int) XpEntry::where('student_id', $student->id)->sum('amount'));
        $this->assertSame([1, 2], [(int) \App\Models\LiveContestResult::where('student_id', $student->id)->value('rank'), (int) \App\Models\LiveContestResult::where('student_id', $b->id)->value('rank')]);
    }

    /** علامتِ زمان‌دار: آزمونِ هوشمند، بازی و بازیِ کلاسی ثبت نمی‌شوند؛ پیامِ دانش‌آموز عادی است؛ والد «جبرانی» می‌بیند. */
    public function test_time_mark_covers_smart_exam_games_and_weekly_report(): void
    {
        $this->seedRoles();
        Setting::put('smart_lab_enabled', true);
        Setting::put('smart_scope', 'all');
        [$teacher, $classroom, $student] = $this->makeClass($this->makeSchool());
        $stranger = $this->makeClass($this->makeSchool('other'))[2];
        $otherTeacher = $this->makeUser($teacher->school, Roles::TEACHER);

        // معلمِ دیگر یا دانش‌آموزِ کلاسِ دیگر: نه
        $this->actingAs($teacher)->post(route('teacher.shadow.store'), ['student_id' => $stranger->id, 'kinds' => 'all', 'days' => 7])->assertForbidden();
        $this->actingAs($teacher)->post(route('teacher.shadow.store'), ['student_id' => $student->id, 'kinds' => 'all', 'days' => 7])->assertRedirect();
        $mark = ShadowMark::firstOrFail();
        $this->actingAs($otherTeacher)->delete(route('teacher.shadow.end', $mark))->assertForbidden();

        // صفحه‌ی کلاس نشانش می‌دهد
        $this->actingAs($teacher)->get(route('teacher.classroom', $classroom))->assertInertia(fn ($p) => $p
            ->where('shadowReady', true)->where('students.0.shadow.kinds', 'all'));

        // آزمونِ هوشمند
        $bank = $this->makeQuestions($teacher, 'کسر', 2);
        $exam = SmartExam::create(['school_id' => $teacher->school_id, 'teacher_id' => $teacher->id, 'title' => 'آزمونِ کسر', 'grade' => 'چهارم', 'subject' => 'ریاضی', 'kind' => 'practice', 'status' => 'published', 'rules' => []]);
        foreach ($bank as $k => $b) {
            SmartExamQuestion::create(['smart_exam_id' => $exam->id, 'bank_id' => $b->id, 'type' => 'mc', 'prompt' => $b->prompt, 'choices' => $b->choices, 'points' => 1, 'sort' => $k]);
        }
        $attempt = SmartExamAttempt::create(['smart_exam_id' => $exam->id, 'student_id' => $student->id, 'attempt_no' => 1, 'token' => 'tok-1', 'token_expires_at' => now()->addHour(), 'started_at' => now(), 'status' => 'in_progress']);
        $this->assertTrue((bool) $attempt->fresh()->shadow);
        $this->actingAs($student)->post(route('student.smart.submit', $exam), [
            'token' => 'tok-1', 'duration_sec' => 60,
            'answers' => [['i' => 0, 'value' => $bank[0]->choices[0]['value']], ['i' => 1, 'value' => $bank[1]->choices[0]['value']]],
        ])->assertRedirect();
        $this->assertSame('completed', $attempt->fresh()->status);
        $this->assertSame(0, (int) XpEntry::where('student_id', $student->id)->sum('amount'));
        $this->assertSame(0, \App\Models\ObjectiveReview::withoutGlobalScopes()->where('student_id', $student->id)->count());

        // بازیِ دنیای بازی
        $game = EduGame::create(['school_id' => $teacher->school_id, 'teacher_id' => $teacher->id, 'template_key' => 'snakes', 'title' => 'شهرکِ اعداد', 'subject' => 'ریاضی', 'grade' => 'چهارم', 'status' => 'published']);
        foreach ($bank as $k => $b) {
            EduGameQuestion::create(['edu_game_id' => $game->id, 'type' => 'mc', 'prompt' => $b->prompt, 'choices' => $b->choices, 'points' => 10, 'sort' => $k, 'bank_id' => $b->id]);
        }
        $this->actingAs($student)->post(route('gameworld.finish', $game), ['answers' => [0 => 0, 1 => 1], 'hints_used' => 0, 'duration_sec' => 40])->assertRedirect();
        $this->assertStringContainsString('۱ از ۲', session('flash'));
        $this->assertStringNotContainsString('امتیاز', session('flash'));
        $this->assertTrue((bool) EduGameAttempt::firstOrFail()->shadow);
        $this->assertSame(0, (int) XpEntry::where('student_id', $student->id)->sum('amount'));
        $this->assertSame(0, Remediation::where('student_id', $student->id)->count());

        // بازیِ کلاسی
        $act = ClassActivity::create(['school_id' => $teacher->school_id, 'classroom_id' => $classroom->id, 'teacher_id' => $teacher->id,
            'type' => 'game', 'title' => 'بازی', 'points' => 10, 'status' => 'active',
            'meta' => ['questions' => [['prompt' => '۱+۱', 'choices' => [['text' => '۲', 'correct' => true], ['text' => '۳']]]]]]);
        $this->actingAs($student)->post(route('games.submit', $act), ['answers' => [0]])->assertRedirect();
        $this->assertStringContainsString('آفرین', session('flash'));
        $this->assertSame(0, DB::table('activity_awards')->count());
        $this->assertSame(0, (int) XpEntry::where('student_id', $student->id)->sum('amount'));

        // گزارشِ هفتگیِ والد: فقط «در انتظارِ آزمونِ جبرانی»، بدونِ دلیل
        $svc = app(WeeklyReportService::class);
        $stats = $svc->stats($student, now()->subDays(6)->startOfDay(), now()->endOfDay());
        $this->assertSame(2, $stats['makeup']);
        $this->assertSame(0, $stats['exams'] ?? 0);

        // خاموش‌کردن → دوباره عادی ثبت می‌شود
        $this->actingAs($teacher)->delete(route('teacher.shadow.end', $mark))->assertRedirect();
        $this->assertFalse(ShadowService::marked($student->id, $teacher->id, 'game'));
        $this->actingAs($student)->post(route('games.submit', $act), ['answers' => [0]])->assertRedirect();
        $this->assertSame(10, (int) XpEntry::where('student_id', $student->id)->sum('amount'));
    }

    /** علامتِ تاریخ‌گذشته یا مالِ معلمِ دیگر اثری ندارد. */
    public function test_expired_or_other_teachers_mark_records_normally(): void
    {
        $this->seedRoles();
        [$teacher, $classroom, $student] = $this->makeClass($this->makeSchool());
        $otherTeacher = $this->makeUser($teacher->school, Roles::TEACHER);
        ShadowMark::create(['teacher_id' => $teacher->id, 'student_id' => $student->id, 'kinds' => 'all', 'until' => now()->subDay()]);
        ShadowMark::create(['teacher_id' => $otherTeacher->id, 'student_id' => $student->id, 'kinds' => 'all']);
        ShadowMark::create(['teacher_id' => $teacher->id, 'student_id' => $student->id, 'kinds' => 'exams']);   // فقط آزمون‌ها

        $act = ClassActivity::create(['school_id' => $teacher->school_id, 'classroom_id' => $classroom->id, 'teacher_id' => $teacher->id,
            'type' => 'game', 'title' => 'بازی', 'points' => 10, 'status' => 'active',
            'meta' => ['questions' => [['prompt' => '۱+۱', 'choices' => [['text' => '۲', 'correct' => true], ['text' => '۳']]]]]]);
        $this->actingAs($student)->post(route('games.submit', $act), ['answers' => [0]])->assertRedirect();
        $this->assertSame(10, (int) XpEntry::where('student_id', $student->id)->sum('amount'));
        $this->assertTrue(ShadowService::marked($student->id, $teacher->id, 'exam'));
    }

    /** «🚫 باطل» از گزارشِ بازی و آزمونِ هوشمند: امتیاز پس گرفته می‌شود و گزارش «👻 ثبت نشد» نشان می‌دهد. */
    /** دو تلاش: باطل‌کردنِ یکی نباید راهِ برگرداندنش را ببندد. */
    public function test_a_voided_attempt_stays_restorable_when_another_attempt_is_shown(): void
    {
        $this->seedRoles();
        [$teacher, , $student] = $this->makeClass($this->makeSchool());
        $exam = \App\Models\SmartExam::create(['school_id' => $teacher->school_id, 'teacher_id' => $teacher->id, 'title' => 'آ', 'subject' => 'ریاضی', 'grade' => 'چهارم', 'kind' => 'practice', 'status' => 'published', 'rules' => ['attempts' => 3]]);
        $mk = fn (int $no, int $score, bool $shadow) => tap(new \App\Models\SmartExamAttempt)->forceFill(['smart_exam_id' => $exam->id, 'student_id' => $student->id, 'attempt_no' => $no, 'token' => "t{$no}",
            'status' => 'completed', 'score' => $score, 'max_score' => 5, 'shadow' => $shadow, 'started_at' => now(), 'finished_at' => now()])->save();
        $mk(1, 5, true);
        $mk(2, 3, false);
        $row = app(\App\Services\SmartExamAnalyticsService::class)->examReport($exam)['rows'][0];
        $this->assertFalse($row['shadow']);
        $this->assertSame(3, (int) $row['score']);
        $this->assertSame([1], collect($row['voided'])->pluck('no')->all());
    }

    public function test_void_from_game_and_smart_exam_reports(): void
    {
        $this->seedRoles();
        Setting::put('smart_lab_enabled', true);
        Setting::put('smart_scope', 'all');
        [$teacher, , $student] = $this->makeClass($this->makeSchool());
        $otherTeacher = $this->makeUser($teacher->school, Roles::TEACHER);
        $bank = $this->makeQuestions($teacher, 'اعداد', 2);

        $game = EduGame::create(['school_id' => $teacher->school_id, 'teacher_id' => $teacher->id, 'template_key' => 'snakes', 'title' => 'شهرکِ اعداد', 'subject' => 'ریاضی', 'grade' => 'چهارم', 'status' => 'published']);
        foreach ($bank as $k => $b) {
            EduGameQuestion::create(['edu_game_id' => $game->id, 'type' => 'mc', 'prompt' => $b->prompt, 'choices' => $b->choices, 'points' => 10, 'sort' => $k, 'bank_id' => $b->id]);
        }
        $this->actingAs($student)->post(route('gameworld.finish', $game), ['answers' => [0 => 0, 1 => 0], 'hints_used' => 0, 'duration_sec' => 40])->assertRedirect();
        $this->assertGreaterThan(0, (int) XpEntry::where('student_id', $student->id)->sum('amount'));
        $att = EduGameAttempt::firstOrFail();
        $this->actingAs($otherTeacher)->post(route('teacher.shadow.game', $att))->assertForbidden();
        $this->actingAs($teacher)->post(route('teacher.shadow.game', $att))->assertRedirect();
        $this->assertSame(0, (int) XpEntry::where('student_id', $student->id)->sum('amount'));
        $this->actingAs($teacher)->get(route('teacher.studio.report', $game))->assertInertia(fn ($p) => $p->where('rows.0.shadow', true));

        $exam = SmartExam::create(['school_id' => $teacher->school_id, 'teacher_id' => $teacher->id, 'title' => 'آزمون', 'grade' => 'چهارم', 'subject' => 'ریاضی', 'kind' => 'practice', 'status' => 'published', 'rules' => []]);
        foreach ($bank as $k => $b) {
            SmartExamQuestion::create(['smart_exam_id' => $exam->id, 'bank_id' => $b->id, 'type' => 'mc', 'prompt' => $b->prompt, 'choices' => $b->choices, 'points' => 1, 'sort' => $k]);
        }
        $a = SmartExamAttempt::create(['smart_exam_id' => $exam->id, 'student_id' => $student->id, 'attempt_no' => 1, 'token' => 'tok-1', 'token_expires_at' => now()->addHour(), 'started_at' => now(), 'status' => 'in_progress']);
        $this->actingAs($student)->post(route('student.smart.submit', $exam), [
            'token' => 'tok-1', 'duration_sec' => 60,
            'answers' => [['i' => 0, 'value' => $bank[0]->choices[0]['value']], ['i' => 1, 'value' => $bank[1]->choices[0]['value']]],
        ])->assertRedirect();
        $this->assertGreaterThan(0, (int) XpEntry::where('student_id', $student->id)->sum('amount'));
        $this->actingAs($otherTeacher)->post(route('teacher.shadow.exam', $a))->assertForbidden();
        $this->actingAs($teacher)->post(route('teacher.shadow.exam', $a))->assertRedirect();
        $this->assertSame(0, (int) XpEntry::where('student_id', $student->id)->sum('amount'));
        $this->assertTrue((bool) $a->fresh()->shadow);
        $this->actingAs($teacher)->get(route('teacher.smart.report', $exam))->assertOk()
            ->assertInertia(fn ($p) => $p->where('summary.shadow', 1));
    }
}
