<?php

namespace Tests\Feature\Learning;

use App\Models\Setting;
use App\Models\SmartExam;
use App\Models\SmartExamAnswer;
use App\Models\SmartExamAttempt;
use App\Models\SmartExamQuestion;
use App\Models\XpEntry;
use App\Services\MasteryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSchool;
use Tests\TestCase;

/** نمره‌ی آزمونِ هوشمند: ترتیبِ تصادفی/تطبیقی، پایانِ وقت، جای خالیِ فارسی، تصحیحِ تشریحی. */
class SmartExamCorrectnessTest extends TestCase
{
    use BuildsSchool, RefreshDatabase;

    private $teacher;
    private $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        Setting::put('smart_lab_enabled', true);
        Setting::put('smart_scope', 'all');
        [$this->teacher, , $this->student] = $this->makeClass($this->makeSchool());
    }

    private function exam(array $rules = [], array $extra = [], array $types = ['mc', 'mc', 'mc', 'mc', 'mc', 'mc']): SmartExam
    {
        $e = SmartExam::create($extra + ['school_id' => $this->teacher->school_id, 'teacher_id' => $this->teacher->id, 'title' => 'آزمون', 'subject' => 'ریاضی',
            'grade' => 'چهارم', 'topic' => 'جمع', 'kind' => 'practice', 'status' => 'published', 'rules' => $rules + ['duration' => 20, 'attempts' => 2]]);
        foreach ($types as $k => $t) {
            SmartExamQuestion::create(['smart_exam_id' => $e->id, 'type' => $t, 'prompt' => "سؤال {$k}", 'points' => 2, 'sort' => $k,
                'difficulty' => ['hard', 'easy', 'medium'][$k % 3],
                'choices' => $t === 'mc' ? [['value' => "درست{$k}", 'correct' => true], ['value' => "غلط{$k}"]] : [],
                'answer' => $t === 'blank' ? ['۱' . strtr((string) $k, ['0' => '۰', '1' => '۱', '2' => '۲'])] : null]);
        }

        return $e;
    }

    /** مثلِ مرورگر: صفحه را باز می‌کند و هر سؤال را با شماره‌ی خودش جواب می‌دهد. */
    private function open(SmartExam $e): array
    {
        return $this->actingAs($this->student)->get(route('student.smart.take', $e))->assertOk()->viewData('page')['props'];
    }

    private function rightAnswers(array $props): array
    {
        return collect($props['questions'])->map(fn ($q) => ['i' => $q['i'], 'value' => 'درست' . filter_var($q['prompt'], FILTER_SANITIZE_NUMBER_INT)])->all();
    }

    public function test_shuffled_and_adaptive_exams_grade_each_answer_against_its_own_question(): void
    {
        foreach ([[['shuffle' => true, 'shuffle_choices' => true], []], [[], ['adaptive' => true]]] as [$rules, $extra]) {
            $e = $this->exam($rules, $extra);
            $p = $this->open($e);
            $order = array_column($p['questions'], 'i');
            $this->assertNotSame(range(0, 5), $order);
            // تازه‌کردنِ صفحه ترتیب را عوض نمی‌کند
            $this->assertSame($p['questions'], $this->open($e)['questions']);
            $this->post(route('student.smart.submit', $e), ['token' => $p['token'], 'answers' => $this->rightAnswers($p)])->assertRedirect();
            $a = SmartExamAttempt::where('smart_exam_id', $e->id)->sole();
            $this->assertSame([12, 12, 'completed'], [(int) $a->score, (int) $a->max_score, $a->status]);
        }
    }

    public function test_time_belongs_to_the_server_and_nothing_is_lost_when_it_runs_out(): void
    {
        $e = $this->exam();
        $p = $this->open($e);
        $this->assertSame(1200, $p['leftSec']);
        $ans = $this->rightAnswers($p);
        $this->postJson(route('student.smart.save', $e), ['token' => $p['token'], 'progress' => ['answers' => [$ans[0]['i'] => $ans[0], $ans[1]['i'] => $ans[1]]]])->assertOk();

        // تازه‌کردنِ صفحه زمان را برنمی‌گرداند
        $this->travel(5)->minutes();
        $p2 = $this->open($e);
        $this->assertEqualsWithDelta(900, $p2['leftSec'], 2);
        $this->assertCount(2, (array) $p2['saved']['answers']);

        // وقت تمام شده ولی هنوز در مهلتِ اینترنت: صفحه با زمانِ صفر باز می‌شود تا خودش بفرستد
        $this->travel(20)->minutes();
        $this->assertSame(0, $this->open($e)['leftSec']);

        // خیلی دیر: جواب‌های ذخیره‌شده خودکار ثبت می‌شود
        $this->travel(40)->minutes();
        $a = SmartExamAttempt::sole();
        $this->get(route('student.smart.take', $e))->assertRedirect(route('student.smart.result', [$e, $a]));
        $this->assertSame([4, 'completed'], [(int) $a->fresh()->score, $a->fresh()->status]);

        // ارسالِ دوباره خطا نمی‌دهد و نمره را عوض نمی‌کند
        $xp = (int) XpEntry::where('student_id', $this->student->id)->sum('amount');
        $this->postJson(route('student.smart.submit', $e), ['token' => $p['token'], 'answers' => []])->assertOk()->assertJsonStructure(['url']);
        $this->assertSame(4, (int) $a->fresh()->score);
        $this->assertSame($xp, (int) XpEntry::where('student_id', $this->student->id)->sum('amount'));
    }

    public function test_an_empty_timed_out_exam_is_accepted_and_blank_answers_ignore_keyboard_differences(): void
    {
        $e = $this->exam([], [], ['blank', 'blank', 'blank']);
        $p = $this->open($e);
        $this->postJson(route('student.smart.submit', $e), ['token' => $p['token'], 'answers' => []])->assertOk();
        $this->assertSame([0, 'completed'], [(int) SmartExamAttempt::sole()->score, SmartExamAttempt::sole()->status]);

        $p = $this->open($e);
        $this->postJson(route('student.smart.submit', $e), ['token' => $p['token'], 'answers' => [['i' => 0, 'value' => '10'], ['i' => 1, 'value' => ' ۱۱ '], ['i' => 2, 'value' => '١٢']]])->assertOk();
        $this->assertSame(6, (int) SmartExamAttempt::latest('id')->first()->score);
    }

    public function test_descriptive_exam_waits_then_teacher_marks_it_and_xp_is_paid_once(): void
    {
        $e = $this->exam(['attempts' => 1], [], ['mc', 'desc', 'desc']);
        $p = $this->open($e);
        $this->post(route('student.smart.submit', $e), ['token' => $p['token'], 'answers' => [['i' => 0, 'value' => 'درست0'], ['i' => 1, 'value' => 'چون…'], ['i' => 2, 'value' => 'نمی‌دانم']]])->assertRedirect();
        $a = SmartExamAttempt::sole();
        $this->assertSame('needs_review', $a->status);
        $this->assertSame(0, (int) XpEntry::where('student_id', $this->student->id)->sum('amount'));
        // تلاشِ بی‌پایان بسته شد؛ تشریحیِ تصحیح‌نشده صفر حساب نمی‌شود
        $this->get(route('student.smart.take', $e))->assertRedirect(route('student.smart.index'));
        $perf = app(\App\Http\Controllers\Student\SmartExamController::class)->performanceData($this->student, false);
        $this->assertSame([1, 100], [$perf['totalAnswered'], $perf['overallPct']]);

        $ids = SmartExamAnswer::where('attempt_id', $a->id)->orderBy('q_index')->pluck('id');
        $marks = ['marks' => [$ids[1] => 2, $ids[2] => 1]];
        $other = $this->makeClass($this->makeSchool('other'))[0];
        $this->actingAs($other)->post(route('teacher.smart.grade', $a), $marks)->assertForbidden();
        $this->actingAs($this->student)->post(route('teacher.smart.grade', $a), $marks)->assertForbidden();

        $this->actingAs($this->teacher)->get(route('teacher.smart.report', $e))->assertInertia(fn ($x) => $x->where('grading.0.pending', true)->count('grading.0.items', 2)->where('summary.pending', 1)->where('perQuestion.1.pct', null)->count('hard', 0));
        $this->post(route('teacher.smart.grade', $a), $marks)->assertRedirect();
        $a->refresh();
        $this->assertSame([5, 3, 'completed'], [(int) $a->score, (int) $a->desc_score, $a->status]);
        $this->assertSame(83, (int) XpEntry::where('student_id', $this->student->id)->sum('amount'));
        $this->assertDatabaseHas('announcement_recipients', ['user_id' => $this->student->id]);

        $this->get(route('teacher.smart.report', $e))->assertInertia(fn ($x) => $x->where('perQuestion.1.pct', 100)->where('perQuestion.2.pct', 50));

        // اصلاحِ نمره: امتیاز دوباره پرداخت نمی‌شود، نمره از سقف بالا نمی‌رود
        $this->post(route('teacher.smart.grade', $a), ['marks' => [$ids[1] => 50, $ids[2] => 2]])->assertRedirect();
        $this->assertSame(6, (int) $a->fresh()->score);
        $this->assertSame(83, (int) XpEntry::where('student_id', $this->student->id)->sum('amount'));
        $this->actingAs($this->student)->get(route('student.smart.result', [$e, $a]))->assertOk();
    }

    public function test_regrade_command_previews_then_fixes_old_adaptive_attempts(): void
    {
        $e = $this->exam([], ['adaptive' => true]);
        $shuffled = $this->exam(['shuffle' => true]);
        $order = \App\Services\SmartExamGrader::easyFirst($e);
        // تلاشِ نسخه‌ی قبل: جواب‌ها با جای سؤال روی صفحه ذخیره شده بودند
        $a = SmartExamAttempt::create(['smart_exam_id' => $e->id, 'student_id' => $this->student->id, 'attempt_no' => 1, 'status' => 'completed', 'max_score' => 12, 'finished_at' => now()]);
        foreach ($e->questions()->get()->values() as $i => $q) {
            SmartExamAnswer::create(['attempt_id' => $a->id, 'question_id' => $q->id, 'q_index' => $i, 'value' => ['value' => 'درست' . $order[$i]], 'correct' => $order[$i] === $i, 'awarded' => 0]);
        }
        SmartExamAttempt::create(['smart_exam_id' => $shuffled->id, 'student_id' => $this->student->id, 'attempt_no' => 1, 'status' => 'completed', 'max_score' => 12]);

        $this->artisan('smart:regrade')->expectsOutputToContain('پیش‌نمایش')->assertSuccessful();
        $this->assertSame(0, (int) $a->fresh()->score);
        $this->artisan('smart:regrade --apply')->assertSuccessful();
        $this->assertSame(12, (int) $a->fresh()->score);
        $this->assertSame(100, (int) XpEntry::where('student_id', $this->student->id)->sum('amount'));
        $this->artisan('smart:regrade --apply')->assertSuccessful();
        $this->assertSame([12, 100], [(int) $a->fresh()->score, (int) XpEntry::where('student_id', $this->student->id)->sum('amount')]);
    }
}
