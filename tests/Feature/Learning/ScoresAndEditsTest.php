<?php

namespace Tests\Feature\Learning;

use App\Models\EduGame;
use App\Models\Grade;
use App\Models\GradeColumn;
use App\Models\Mission;
use App\Models\MissionCompletion;
use App\Models\Setting;
use App\Models\SmartExam;
use App\Models\SmartExamAttempt;
use App\Models\SmartExamQuestion;
use App\Models\XpEntry;
use App\Services\ShadowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSchool;
use Tests\TestCase;

/** نسخه‌ی ۱۲۶: سقفِ نمره، تاریخِ امتیاز، ویرایشِ آزمونِ جواب‌دار، بازیِ جبرانی و برگرداندنِ باطل‌شده. */
class ScoresAndEditsTest extends TestCase
{
    use BuildsSchool, RefreshDatabase;

    private $teacher;
    private $room;
    private $student;
    private $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Setting::put('smart_lab_enabled', true);
        Setting::put('smart_scope', 'all');
        Setting::put('smart_analysis_enabled', true);
        [$this->teacher, $this->room, $this->student] = $this->makeClass($this->makeSchool());
        $this->other = $this->addStudent($this->teacher->school, $this->room);
    }

    private function xp($user): int
    {
        return (int) XpEntry::where('student_id', $user->id)->sum('amount');
    }

    private function exam(array $rules = []): SmartExam
    {
        $e = SmartExam::create(['school_id' => $this->teacher->school_id, 'teacher_id' => $this->teacher->id, 'title' => 'آزمون', 'subject' => 'ریاضی',
            'grade' => 'چهارم', 'kind' => 'practice', 'status' => 'published', 'rules' => $rules + ['duration' => 20, 'attempts' => 1]]);
        foreach ([0, 1] as $k) {
            SmartExamQuestion::create(['smart_exam_id' => $e->id, 'type' => 'mc', 'prompt' => "سؤال {$k}", 'points' => 1, 'sort' => $k, 'difficulty' => 'medium',
                'choices' => [['value' => "الف{$k}", 'correct' => true], ['value' => "ب{$k}", 'correct' => false]]]);
        }

        return $e;
    }

    private function take(SmartExam $e, $user, array $values): SmartExamAttempt
    {
        $p = $this->actingAs($user)->get(route('student.smart.take', $e))->assertOk()->viewData('page')['props'];
        $this->post(route('student.smart.submit', $e), ['token' => $p['token'], 'answers' => collect($values)->map(fn ($v, $i) => ['i' => $i, 'value' => $v])->values()->all()])->assertRedirect();

        return SmartExamAttempt::where('smart_exam_id', $e->id)->where('student_id', $user->id)->latest('id')->first();
    }

    private function form(SmartExam $e): array
    {
        $x = $this->actingAs($this->teacher)->get(route('teacher.smart.edit', $e))->assertOk()->viewData('page')['props']['editing'];

        return json_decode(json_encode($x), true);
    }

    public function test_a_grade_cannot_be_above_the_maximum_and_fixing_an_old_one_keeps_its_date(): void
    {
        $post = ['title' => 'املا', 'score_type' => 'numeric', 'max' => 20, 'grades' => [['student_id' => $this->student->id, 'score' => 170]]];
        $this->actingAs($this->teacher)->post(route('teacher.gradebook.activities'), $post)->assertSessionHasErrors('grades');
        $this->assertSame(0, GradeColumn::count());

        $post['grades'][0]['score'] = 17;
        $this->post(route('teacher.gradebook.activities'), $post)->assertSessionHasNoErrors();
        $col = GradeColumn::sole();
        $this->assertSame(17, $this->xp($this->student));
        $first = XpEntry::where('source_type', Grade::class)->sole();

        $this->travel(20)->days();
        $this->post(route('teacher.gradebook.grades', $col), ['grades' => [['student_id' => $this->student->id, 'score' => 25]]])->assertSessionHasErrors('grades');
        $this->post(route('teacher.gradebook.grades', $col), ['grades' => [['student_id' => $this->student->id, 'score' => 19]]])->assertSessionHasNoErrors();
        $now = XpEntry::where('source_type', Grade::class)->sole();
        $this->assertSame([19, $first->id, $first->created_at->toDateTimeString()], [(int) $now->amount, $now->id, $now->created_at->toDateTimeString()]);
    }

    public function test_editing_an_answered_exam_keeps_papers_and_regrades_with_the_fixed_key(): void
    {
        $e = $this->exam();
        $a = $this->take($e, $this->student, ['ب0', 'الف1']);
        $b = $this->take($e, $this->other, ['الف0', 'الف1']);
        $this->assertSame([1, 2], [(int) $a->score, (int) $b->score]);
        $this->assertSame([50, 100], [$this->xp($this->student), $this->xp($this->other)]);

        // کم‌کردنِ سؤال یا جابه‌جایی: نه
        $f = $this->form($e);
        $this->assertSame(2, $f['answered']);
        $this->put(route('teacher.smart.update', $e), ['questions' => [$f['questions'][0]]] + $f)->assertSessionHasErrors('questions');
        $this->put(route('teacher.smart.update', $e), ['questions' => array_reverse($f['questions'])] + $f)->assertSessionHasErrors('questions');
        $this->assertSame(2, $e->questions()->count());

        // کلیدِ سؤالِ اول اشتباه بود و غلطِ املاییِ گزینه‌ی دوم اصلاح شد
        $ids = $e->questions()->pluck('id')->all();
        $f['questions'][0]['choices'] = [['value' => 'الف0', 'correct' => false], ['value' => 'بـ۰', 'correct' => true]];
        $this->put(route('teacher.smart.update', $e), $f)->assertSessionHasNoErrors();
        $this->assertSame($ids, $e->questions()->pluck('id')->all());
        $this->assertSame([2, 1], [(int) $a->fresh()->score, (int) $b->fresh()->score]);
        // از کسی امتیاز کم نمی‌شود
        $this->assertSame([100, 100], [$this->xp($this->student), $this->xp($this->other)]);
    }

    public function test_questions_cannot_change_while_someone_is_answering(): void
    {
        $e = $this->exam();
        $this->actingAs($this->student)->get(route('student.smart.take', $e))->assertOk();
        $f = $this->form($e);
        $this->put(route('teacher.smart.update', $e), ['title' => 'نامِ تازه'] + $f)->assertSessionHasNoErrors();
        $f['questions'][0]['prompt'] = 'متنِ دیگر';
        $this->put(route('teacher.smart.update', $e), $f)->assertSessionHasErrors('questions');
    }

    public function test_correct_answers_are_hidden_until_the_last_chance_is_used(): void
    {
        $e = $this->exam(['attempts' => 2]);
        $a = $this->take($e, $this->student, ['ب0', 'الف1']);
        $p = $this->get(route('student.smart.result', [$e, $a]))->viewData('page')['props'];
        $this->assertFalse($p['showAnswers']);
        $this->assertArrayNotHasKey('review', $p['analysis']);
        $b = $this->take($e, $this->student, ['الف0', 'الف1']);
        $p = $this->get(route('student.smart.result', [$e, $b]))->viewData('page')['props'];
        $this->assertTrue($p['showAnswers']);
        $this->assertNotEmpty($p['analysis']['review']);
    }

    public function test_remedial_game_goes_only_to_those_who_missed_the_questions(): void
    {
        Setting::put('smart_games_enabled', true);
        $e = $this->exam();
        $e->targets()->create(['classroom_id' => $this->room->id]);
        $this->take($e, $this->student, ['ب0', 'الف1']);
        $this->take($e, $this->other, ['الف0', 'الف1']);
        $this->actingAs($this->teacher)->post(route('teacher.smart.buildgame', $e))->assertRedirect();
        $g = EduGame::withoutGlobalScopes()->sole();
        $this->assertSame([$this->student->id], $g->targets()->pluck('student_id')->map(fn ($v) => (int) $v)->all());
        $this->assertSame(['سؤال 0'], $g->questions()->pluck('prompt')->all());
    }

    public function test_voided_exam_takes_back_mission_points_and_can_be_restored(): void
    {
        $e = $this->exam();
        $m = Mission::create(['school_id' => $this->teacher->school_id, 'teacher_id' => $this->teacher->id, 'classroom_id' => $this->room->id,
            'title' => 'آزمون بده', 'type' => 'exam', 'resource_id' => $e->id, 'xp_reward' => 30, 'is_active' => true, 'repeat_mode' => 'daily']);
        $a = $this->take($e, $this->student, ['الف0', 'ب1']);
        $this->post(route('missions.claim', $m))->assertRedirect();
        $this->post(route('missions.claim', $m))->assertRedirect();
        $this->assertSame(80, $this->xp($this->student));
        $when = XpEntry::where('source_type', \App\Models\SmartExamReward::class)->sole()->created_at->toDateTimeString();
        $rem = \App\Models\Remediation::count();
        $this->assertGreaterThan(0, $rem);

        $this->travel(2)->days();
        $this->actingAs($this->teacher)->post(route('teacher.shadow.exam', $a))->assertRedirect();
        $this->assertSame([0, 0, 0], [$this->xp($this->student), \App\Models\Remediation::count(), (int) MissionCompletion::sole()->total]);
        $this->actingAs($this->student)->post(route('teacher.shadow.exam.restore', $a))->assertForbidden();
        $this->actingAs($this->teacher)->post(route('teacher.shadow.exam.restore', $a))->assertRedirect();
        $this->post(route('teacher.shadow.exam.restore', $a))->assertRedirect();   // دو بار زدن
        $this->assertSame([80, $rem, 1], [$this->xp($this->student), \App\Models\Remediation::count(), (int) MissionCompletion::sole()->total]);
        $this->assertFalse(ShadowService::is($a->fresh()));
        $this->assertSame($when, XpEntry::where('source_type', \App\Models\SmartExamReward::class)->sole()->created_at->toDateTimeString());
    }

    public function test_an_attempt_that_was_never_counted_earns_no_mission_points_until_it_is_restored(): void
    {
        \App\Models\ShadowMark::create(['teacher_id' => $this->teacher->id, 'student_id' => $this->student->id, 'kinds' => 'all']);
        $e = $this->exam();
        $m = Mission::create(['school_id' => $this->teacher->school_id, 'teacher_id' => $this->teacher->id, 'classroom_id' => $this->room->id,
            'title' => 'آزمون بده', 'type' => 'exam', 'resource_id' => $e->id, 'xp_reward' => 30, 'is_active' => true, 'repeat_mode' => 'daily']);
        $a = $this->take($e, $this->student, ['الف0', 'الف1']);
        $this->post(route('missions.claim', $m))->assertRedirect();
        $this->assertStringContainsString('آفرین', session('flash'));
        $this->assertSame(0, $this->xp($this->student));
        $this->actingAs($this->teacher)->post(route('teacher.shadow.exam.restore', $a))->assertRedirect();
        $this->assertSame(100, $this->xp($this->student));
    }
}
