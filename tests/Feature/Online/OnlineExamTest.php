<?php

namespace Tests\Feature\Online;

use App\Models\EduGame;
use App\Models\EduGameQuestion;
use App\Models\LiveContest;
use App\Models\LiveContestAnswer;
use App\Models\OnlineExam;
use App\Models\OnlineRoom;
use App\Models\SmartExam;
use App\Models\SmartExamAttempt;
use App\Models\XpEntry;
use App\Services\OnlineExamService;
use App\Support\OnlineAccess;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsSchool;
use Tests\TestCase;

/** «📝 آزمونِ کلاسی» در کلاسِ آنلاین: هم‌گام و آزاد، زمانِ هر سؤال، نظارت، پایان و منبع‌های سؤال. */
class OnlineExamTest extends TestCase
{
    use BuildsSchool, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        OnlineAccess::forget();
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function live(): array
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
        $this->actingAs($teacher)->postJson(route('online.join', $room))->assertOk();
        $this->actingAs($student)->postJson(route('online.join', $room))->assertOk();
        $this->actingAs($other)->postJson(route('online.join', $room))->assertOk();

        return [$teacher, $classroom, $student, $other, $room->fresh()];
    }

    private function questions(): array
    {
        return [
            ['type' => 'mc', 'prompt' => '۲+۳ چند می‌شود؟', 'choices' => [['value' => '۴'], ['value' => '۵', 'correct' => true], ['value' => '۶']]],
            ['type' => 'tf', 'prompt' => 'خورشید یک ستاره است.', 'choices' => [['value' => 'درست', 'correct' => true], ['value' => 'نادرست']]],
            ['type' => 'blank', 'prompt' => 'پایتخت ایران …… است.', 'answer' => 'تهران'],
        ];
    }

    private function exam($room, $user): ?array
    {
        return $this->actingAs($user)->postJson(route('online.sync', $room), ['v' => 0])->assertOk()->json('exam');
    }

    private function travelMs(int $ms): void
    {
        Carbon::setTestNow(Carbon::now()->addMilliseconds($ms));
    }

    public function test_sync_mode_runs_question_by_question_and_grades_once(): void
    {
        [$teacher, , $student, $other, $room] = $this->live();
        $this->actingAs($student)->postJson(route('online.exam.start', $room), ['mode' => 'sync', 'questions' => $this->questions()])->assertForbidden();
        $this->actingAs($teacher)->postJson(route('online.exam.start', $room), ['mode' => 'sync', 'questions' => $this->questions(),
            'seconds' => 10, 'title' => 'آزمونِ سریع', 'chat_off' => true])->assertOk();
        $exam = SmartExam::firstOrFail();
        $this->assertSame('class', $exam->kind);
        $this->assertSame(3, $exam->questions()->count());
        $this->assertFalse((bool) $room->fresh()->opt('chat'));

        // «آماده باش» → جواب پذیرفته نمی‌شود
        $e = $this->exam($room, $student);
        $this->assertSame('ready', $e['phase']);
        $this->actingAs($student)->postJson(route('online.exam.answer', $room), ['k' => 0, 'value' => '۵'])->assertStatus(423);

        // سؤالِ اول: بدونِ جوابِ درست
        $this->travelMs(3500);
        $e = $this->exam($room, $student);
        $this->assertSame('question', $e['phase']);
        $this->assertSame(0, $e['k']);
        $this->assertSame('۲+۳ چند می‌شود؟', $e['q']['prompt']);
        $this->assertArrayNotHasKey('reveal', $e);
        $this->assertStringNotContainsString('correct', json_encode($e['q']));
        $this->actingAs($student)->postJson(route('online.exam.answer', $room), ['k' => 0, 'value' => '۵'])->assertOk();
        $this->actingAs($student)->postJson(route('online.exam.answer', $room), ['k' => 0, 'value' => '۴'])->assertOk()->assertJsonPath('mine', '۵');
        $this->actingAs($other)->postJson(route('online.exam.answer', $room), ['k' => 0, 'value' => '۶'])->assertOk();
        // پاسخ به سؤالِ بعدی پیش از وقتش
        $this->actingAs($student)->postJson(route('online.exam.answer', $room), ['k' => 1, 'value' => 'درست'])->assertStatus(423);

        // نظارتِ معلم
        $m = $this->exam($room, $teacher);
        $this->assertSame('۵', $m['q']['correct']);
        $this->assertSame(2, $m['q']['answered']);
        $this->assertCount(2, $m['rows']);
        $this->assertSame(1, collect($m['rows'])->firstWhere('id', $student->id)['correct']);

        // نمایشِ جواب
        $this->travelMs(10000);
        $e = $this->exam($room, $other);
        $this->assertSame('reveal', $e['phase']);
        $this->assertSame('۵', $e['reveal']['correct']);
        $this->assertFalse($e['reveal']['ok']);
        $this->assertSame(['۵' => 1, '۶' => 1], $e['reveal']['counts']);
        // جوابِ دیر (بعد از مهلت) رد می‌شود
        $this->travelMs(2000);
        $this->actingAs($other)->postJson(route('online.exam.answer', $room), ['k' => 0, 'value' => '۵'])->assertStatus(423);

        // سؤالِ دوم؛ معلم مکث و ادامه می‌دهد، «+۳۰ ثانیه» و «بعدی»
        $this->travelMs(2500);
        $this->assertSame(1, $this->exam($room, $student)['k']);
        $this->actingAs($teacher)->postJson(route('online.exam.control', $room), ['action' => 'pause'])->assertOk();
        $this->actingAs($student)->postJson(route('online.exam.answer', $room), ['k' => 1, 'value' => 'درست'])->assertStatus(423);
        $this->travelMs(60000);
        $this->actingAs($teacher)->postJson(route('online.exam.control', $room), ['action' => 'resume'])->assertOk();
        $e = $this->exam($room, $student);
        $this->assertSame('question', $e['phase']);
        $this->assertSame(1, $e['k']);
        $this->actingAs($student)->postJson(route('online.exam.answer', $room), ['k' => 1, 'value' => 'درست'])->assertOk();
        $before = $e['ends'];
        $this->actingAs($teacher)->postJson(route('online.exam.control', $room), ['action' => 'extend'])->assertOk();
        $after = $this->exam($room, $student);
        $this->assertSame($before + 30000, $after["ends"]);
        $this->actingAs($teacher)->postJson(route('online.exam.control', $room), ['action' => 'next'])->assertOk();
        $this->assertSame('reveal', $this->exam($room, $student)['phase']);
        $this->actingAs($teacher)->postJson(route('online.exam.control', $room), ['action' => 'next'])->assertOk();

        // سؤالِ سوم (جای خالی)
        $e = $this->exam($room, $student);
        $this->assertSame(2, $e['k']);
        $this->assertSame('blank', $e['q']['type']);
        $this->actingAs($student)->postJson(route('online.exam.answer', $room), ['k' => 2, 'value' => ' تهران '])->assertOk();

        // پایانِ زمان → تصحیح؛ دو پایانِ هم‌زمان امتیاز را دو بار نمی‌دهد
        $this->travelMs(20000);
        $oe = OnlineExam::firstOrFail();
        $svc = app(OnlineExamService::class);
        $svc->finish(OnlineExam::find($oe->id));
        $svc->finish(OnlineExam::find($oe->id));
        $e = $this->exam($room, $student);
        $this->assertSame('end', $e['phase']);
        $this->assertSame(3, $e['result']['score']);
        $this->assertSame(1, $e['result']['place']);
        $this->assertSame(2, $e['result']['of']);
        $this->assertSame(0, $this->exam($room, $other)['result']['score']);
        $a = SmartExamAttempt::where('student_id', $student->id)->firstOrFail();
        $this->assertSame('completed', $a->status);
        $this->assertSame($oe->id, (int) $a->online_exam_id);
        $this->assertSame(3, $a->answers()->where('correct', true)->count());
        $this->assertSame(100, (int) XpEntry::where('student_id', $student->id)->sum('amount'));
        $this->assertTrue((bool) $room->fresh()->opt('chat'));   // گفت‌وگو دوباره باز

        // خلاصه برای معلم و گزارشِ کلاس
        $m = $this->exam($room, $teacher);
        $this->assertSame(2, $m['summary']['count']);
        $this->assertSame(50, $m['summary']['avg']);
        $rep = $this->actingAs($teacher)->getJson(route('online.report', $room))->assertOk()->json('exams');
        $this->assertCount(1, $rep);
        $this->assertSame(3, $rep[0]['rows'][0]['score']);
        $this->actingAs($teacher)->getJson(route('online.exam.bank', $room))->assertOk()->assertJsonStructure(['questions', 'tree', 'facets']);
        $this->actingAs($student)->getJson(route('online.exam.bank', $room))->assertForbidden();

        // بستنِ کارتِ نتیجه
        $this->actingAs($teacher)->postJson(route('online.exam.control', $room), ['action' => 'close'])->assertOk();
        $this->assertNull($this->exam($room, $student));
    }

    public function test_free_mode_per_question_timer_and_overall_deadline(): void
    {
        [$teacher, , $student, $other, $room] = $this->live();
        $this->actingAs($teacher)->postJson(route('online.exam.start', $room), ['mode' => 'free', 'questions' => $this->questions(),
            'seconds' => 20, 'total_min' => 1])->assertOk();
        $this->travelMs(3100);
        $e = $this->exam($room, $student);
        $this->assertSame('question', $e['phase']);
        $this->assertSame(0, $e['pos']);
        $k = $e['k'];
        $this->actingAs($student)->postJson(route('online.exam.answer', $room), ['k' => $k, 'value' => $e['q']['type'] === 'blank' ? 'تهران' : $e['q']['choices'][0]])->assertOk();
        $e = $this->exam($room, $student);
        $this->assertSame(1, $e['pos']);
        // جوابِ سؤالی که رد شده دیگر پذیرفته نمی‌شود
        $this->actingAs($student)->postJson(route('online.exam.answer', $room), ['k' => $k, 'value' => 'x'])->assertStatus(409);
        $this->actingAs($student)->postJson(route('online.exam.answer', $room), ['k' => $e['k'], 'skip' => true])->assertOk();
        // سؤالِ سوم: وقتش (۲۰ ثانیه) تمام می‌شود → خودکار «تمام کرد»
        $this->travelMs(23000);
        $this->assertSame('done', $this->exam($room, $student)['phase']);
        // دیگری هنوز یک کلمه هم ننوشته؛ نظارت: آرمین تمام کرده
        $m = $this->exam($room, $teacher);
        $this->assertTrue(collect($m['rows'])->firstWhere('id', $student->id)['done']);
        // «بیرون رفتن از صفحه» شمرده می‌شود
        $this->actingAs($other)->postJson(route('online.exam.answer', $room), ['away' => true])->assertOk();
        $this->assertSame(1, collect($this->exam($room, $teacher)['rows'])->firstWhere('id', $other->id)['away']);
        // پایانِ کل
        $this->travelMs(40000);
        $this->actingAs($other)->postJson(route('online.exam.answer', $room), ['k' => 0, 'value' => '۵'])->assertStatus(423);
        $e = $this->exam($room, $other);
        $this->assertSame('end', $e['phase']);
        $this->assertNotNull($e['result']);
        // تصحیح پخش شده است: هر کس مالِ خودش؛ باقی‌مانده با همگام‌سازیِ معلم
        $this->assertSame(1, SmartExamAttempt::where('status', 'in_progress')->count());
        $this->exam($room, $teacher);
        $this->assertSame(0, SmartExamAttempt::where('status', 'in_progress')->count());
    }

    /** چند آزمونِ پشتِ سرِ هم: پایان → بستن → آزمونِ تازه، و آزمونِ تازه بدونِ بستنِ قبلی. */
    public function test_exams_run_back_to_back(): void
    {
        [$teacher, , $student, $other, $room] = $this->live();
        $start = fn (array $extra = []) => $this->actingAs($teacher)->postJson(route('online.exam.start', $room),
            ['mode' => 'sync', 'questions' => $this->questions(), 'seconds' => 5, 'chat_off' => true] + $extra)->assertOk()->json('id');

        // ── آزمونِ ۱: پایانِ دستی فوری است؛ هر کس نتیجه‌ی خودش را می‌گیرد
        $one = $start(['title' => 'یک']);
        $this->travelMs(3500);
        $this->actingAs($student)->postJson(route('online.exam.answer', $room), ['k' => 0, 'value' => '۵'])->assertOk();
        $this->actingAs($teacher)->postJson(route('online.exam.control', $room), ['action' => 'end'])->assertOk();
        $this->assertTrue((bool) $room->fresh()->opt('chat'));   // گفت‌وگو همان لحظه باز
        $r = $this->exam($room, $student)['result'];
        $this->assertSame(1, $r['score']);
        $m = $this->exam($room, $teacher);    // معلم باقی‌مانده را تصحیح می‌کند
        $this->assertSame('end', $m['phase']);
        $this->assertSame(2, $m['summary']['count']);
        $this->assertSame(0, $m['summary']['wait']);
        $this->assertSame(1, $this->exam($room, $other)['result']['of'] - 1);

        // بستن (دو بار زدن هم خطا نیست)
        $this->actingAs($teacher)->postJson(route('online.exam.control', $room), ['action' => 'close'])->assertOk();
        $this->actingAs($teacher)->postJson(route('online.exam.control', $room), ['action' => 'close'])->assertOk();
        $this->assertNull($this->exam($room, $student));
        $this->assertNull($this->exam($room, $teacher));

        // ── آزمونِ ۲ وسطِ کار، و «آزمونِ تازه» (۳) بدونِ بستن
        $two = $start(['title' => 'دو']);
        $this->travelMs(3500);
        $this->actingAs($other)->postJson(route('online.exam.answer', $room), ['k' => 0, 'value' => '۵'])->assertOk();
        $this->assertFalse((bool) $room->fresh()->opt('chat'));
        $three = $start(['title' => 'سه']);
        $this->assertNotSame($two, $three);
        $this->assertSame('ended', OnlineExam::find($two)->status);
        $this->assertSame(0, SmartExamAttempt::where('online_exam_id', $two)->whereIn('status', ['in_progress', 'grading'])->count());
        $this->assertSame('سه', $this->exam($room, $student)['title']);
        // «پیش از آزمون» گفت‌وگو باز بود — نه حالتِ بسته‌ی وسطِ آزمونِ ۲
        $this->assertTrue((bool) OnlineExam::find($three)->opt('chat_before'));
        $this->travelMs(60000);
        $this->assertSame('end', $this->exam($room, $student)['phase']);
        $this->assertTrue((bool) $room->fresh()->opt('chat'));
        $this->actingAs($teacher)->postJson(route('online.exam.control', $room), ['action' => 'close'])->assertOk();
        $this->assertNull($this->exam($room, $other));
        $this->assertSame(3, OnlineExam::where('status', 'ended')->count());
        $this->assertNotSame($one, $three);
    }

    /** آزمونِ هم‌گام با ۵۰ دانش‌آموز و کش‌های روشن: نتیجه‌ها درست و بارِ سرور محدود. */
    public function test_fifty_students_sync_exam_with_caches(): void
    {
        [$teacher, $classroom, $student, $other, $room] = $this->live();
        DB::table('online_schools')->update(['max_participants' => 80]);
        OnlineAccess::forget();
        $kids = collect([$student, $other]);
        for ($i = 2; $i < 50; $i++) {
            $u = $this->makeUser($teacher->school, Roles::STUDENT);
            DB::table('classroom_student')->insert(['classroom_id' => $classroom->id, 'student_id' => $u->id]);
            $this->actingAs($u)->postJson(route('online.join', $room))->assertOk();
            $kids->push($u);
        }
        config(['cache.online_reuse' => 0.8, 'cache.stores.array.serialize' => true]);
        \Illuminate\Support\Facades\Cache::forgetDriver('array');

        $this->actingAs($teacher)->postJson(route('online.exam.start', $room), ['mode' => 'sync', 'questions' => $this->questions(), 'seconds' => 10])->assertOk();
        $this->travelMs(3500);
        foreach ($kids as $i => $k) {
            $e = $this->exam($room, $k);
            $this->assertSame('question', $e['phase']);
            $this->assertSame('۲+۳ چند می‌شود؟', $e['q']['prompt']);      // سؤال از کش (داده‌ی ساده) درست ساخته شده
            $this->actingAs($k)->postJson(route('online.exam.answer', $room), ['k' => 0, 'value' => $i % 2 ? '۴' : '۵'])->assertOk();
        }
        // نمایشِ جواب: شمارش برای همه یک بار حساب می‌شود
        $this->travelMs(10000);
        $reads = 0;
        DB::listen(function ($q) use (&$reads) {
            if (preg_match('/select "progress" from "smart_exam_attempts" where "online_exam_id" = \?$/', $q->sql)) {
                $reads++;
            }
        });
        foreach ($kids as $k) {
            $this->assertSame(['۵' => 25, '۴' => 25], $this->exam($room, $k)['reveal']['counts']);
        }
        $this->assertLessThanOrEqual(1, $reads);
        $this->assertSame(50, $this->exam($room, $teacher)['q']['answered']);

        // پایان: هر نفر نتیجه‌ی خودش، معلم خلاصه‌ی ۵۰ نفر
        $this->actingAs($teacher)->postJson(route('online.exam.control', $room), ['action' => 'end'])->assertOk();
        // اولین همگام‌سازی‌ها: نمره‌ی خودشان، بی‌رتبه‌ی ناقص (تصحیح پخش شده)
        $first = $this->exam($room, $kids[0])['result'];
        $this->assertSame(1, $first['score']);
        $this->assertSame('pending', $first['ranking']);
        $this->assertArrayNotHasKey('place', $first);
        foreach ($kids as $k) {
            $this->exam($room, $k);
        }
        foreach ($kids as $i => $k) {
            $r = $this->exam($room, $k)['result'];
            $this->assertSame($i % 2 ? 0 : 1, $r['score']);
            $this->assertSame(50, $r['of']);
        }
        $m = $this->exam($room, $teacher);
        $this->assertSame(50, $m['summary']['count']);
        $this->assertSame(0, $m['summary']['wait']);
        $this->actingAs($teacher)->postJson(route('online.exam.control', $room), ['action' => 'close'])->assertOk();
        $this->assertNull($this->exam($room, $student));
    }

    /** تصحیحِ نیمه‌کاره یا خراب کلاس را قفل نمی‌کند. */
    public function test_broken_or_interrupted_grading_never_locks_the_class(): void
    {
        [$teacher, , $student, $other, $room] = $this->live();
        $start = fn () => $this->actingAs($teacher)->postJson(route('online.exam.start', $room),
            ['mode' => 'sync', 'questions' => $this->questions(), 'seconds' => 5])->assertOk()->json('id');

        // درخواستی که وسطِ تصحیح قطع شده: «grading» مانده
        $a = $start();
        $this->travelMs(3500);
        $this->actingAs($student)->postJson(route('online.exam.answer', $room), ['k' => 0, 'value' => '۵'])->assertOk();
        $this->actingAs($teacher)->postJson(route('online.exam.control', $room), ['action' => 'end'])->assertOk();
        SmartExamAttempt::where('online_exam_id', $a)->where('student_id', $student->id)->update(['status' => 'grading', 'updated_at' => now()]);
        $this->assertSame(['grading' => true], $this->exam($room, $student)['result']);
        $this->travelMs(150000);   // بعد از ۲ دقیقه دوباره برداشته می‌شود
        $this->assertSame(1, $this->exam($room, $student)['result']['score']);

        // تصحیح‌کننده‌ی خراب: «بستن» و «آزمونِ بعدی» باز هم کار می‌کنند
        $this->actingAs($teacher)->postJson(route('online.exam.control', $room), ['action' => 'close'])->assertOk();
        $b = $start();
        $this->travelMs(3500);
        $this->actingAs($other)->postJson(route('online.exam.answer', $room), ['k' => 0, 'value' => '۵'])->assertOk();
        $this->partialMock(\App\Services\SmartExamGrader::class, fn ($m) => $m->shouldReceive('finalize')->andThrow(new \RuntimeException('boom')));
        $this->actingAs($teacher)->postJson(route('online.exam.control', $room), ['action' => 'close'])->assertOk();
        $this->assertNull($this->exam($room, $teacher));
        $this->assertSame('needs_review', SmartExamAttempt::where('online_exam_id', $b)->where('student_id', $other->id)->value('status'));
        $c = $start();
        $this->assertSame($c, $this->exam($room, $student)['id']);

        // آزمونی که پاک شده کلاس را گیر نمی‌اندازد
        OnlineExam::whereKey($c)->delete();
        $this->assertNull($this->exam($room, $teacher));
        $this->assertNull($room->fresh()->opt('exam'));
    }

    /** «به‌هم‌ریخته»: در آزاد هر نفر ترتیبِ جدا (پایدار)، گزینه‌ها برای هر نفر جدا، حتی وقتی از قالبِ ذخیره‌شده اجرا شود. */
    public function test_shuffle_gives_each_student_their_own_order(): void
    {
        [$teacher, $classroom, $student, $other, $room] = $this->live();
        $kids = collect([$student, $other]);
        for ($i = 2; $i < 10; $i++) {
            $u = $this->makeUser($teacher->school, Roles::STUDENT);
            DB::table('classroom_student')->insert(['classroom_id' => $classroom->id, 'student_id' => $u->id]);
            $this->actingAs($u)->postJson(route('online.join', $room))->assertOk();
            $kids->push($u);
        }
        $qs = [];
        for ($n = 1; $n <= 6; $n++) {
            $qs[] = ['type' => 'mc', 'prompt' => "سؤالِ {$n}", 'choices' => [['value' => "الف{$n}", 'correct' => true], ['value' => "ب{$n}"], ['value' => "پ{$n}"], ['value' => "ت{$n}"]]];
        }
        // قالبی که بدونِ «به‌هم‌ریخته» ذخیره شده؛ اجرا با تیکِ به‌هم‌ریخته
        $id = $this->actingAs($teacher)->postJson(route('online.exam.save', $room), ['title' => 'ترتیب', 'questions' => $qs,
            'settings' => ['mode' => 'free', 'shuffle' => false]])->assertOk()->json('id');
        $this->actingAs($teacher)->postJson(route('online.exam.start', $room), ['exam_id' => $id, 'mode' => 'free', 'shuffle' => true, 'seconds' => 20])->assertOk();
        $oe = OnlineExam::firstOrFail();
        $this->travelMs(3100);

        $orders = $firstChoices = [];
        foreach ($kids as $k) {
            $order = SmartExamAttempt::where('online_exam_id', $oe->id)->where('student_id', $k->id)->firstOrFail()->progress['order'];
            $this->assertEqualsCanonicalizing(array_keys($oe->plan), $order);        // هر سؤال دقیقاً یک بار
            $e = $this->exam($room, $k);
            $this->assertSame($order[0], $e['k']);
            $this->assertSame($e['q']['choices'], $this->exam($room, $k)['q']['choices']);   // پایدار در درخواست‌های پشتِ سرِ هم
            $orders[] = implode(',', $order);
            $firstChoices[] = implode(',', $e['q']['choices']);
        }
        $this->assertGreaterThanOrEqual(6, count(array_unique($orders)), 'ترتیبِ سؤال‌ها برای بچه‌ها تقریباً یکی است');
        $this->assertGreaterThanOrEqual(2, count(array_unique($firstChoices)));

        // نمره با ترتیبِ به‌هم‌ریخته درست است: همه‌ی سؤال‌ها را درست جواب بده
        foreach ($oe->plan as $_) {
            $e = $this->exam($room, $student);
            $right = collect($e['q']['choices'])->first(fn ($c) => str_starts_with($c, 'الف'));
            $this->actingAs($student)->postJson(route('online.exam.answer', $room), ['k' => $e['k'], 'value' => $right])->assertOk();
        }
        $this->assertSame('done', $this->exam($room, $student)['phase']);
        $ans = SmartExamAttempt::where('online_exam_id', $oe->id)->where('student_id', $student->id)->first()->progress['ans'];
        $this->assertCount(6, array_filter($ans, fn ($a) => $a['ok'] === true));

        // بدونِ به‌هم‌ریخته: ترتیبِ اصلی، گزینه‌ها دست نخورده
        $this->actingAs($teacher)->postJson(route('online.exam.control', $room), ['action' => 'close'])->assertOk();
        $this->actingAs($teacher)->postJson(route('online.exam.start', $room), ['exam_id' => $id, 'mode' => 'free', 'shuffle' => false, 'seconds' => 20])->assertOk();
        $this->travelMs(3100);
        $e = $this->exam($room, $other);
        $this->assertSame([0, 'سؤالِ 1', ['الف1', 'ب1', 'پ1', 'ت1']], [$e['k'], $e['q']['prompt'], $e['q']['choices']]);
    }

    /** زمانِ جدا برای هر سؤال (۸ سؤال) و زمانِ دستیِ یکسان برای همه. */
    public function test_per_question_and_manual_seconds(): void
    {
        [$teacher, , $student, , $room] = $this->live();
        $secs = [10, 15, 25, 7, 40, 33, 12, 90];
        $qs = [];
        foreach ($secs as $n => $sec) {
            $qs[] = ['type' => 'tf', 'prompt' => "جمله‌ی {$n}", 'choices' => [['value' => 'درست', 'correct' => true], ['value' => 'نادرست']], 'time_limit' => $sec];
        }
        $this->actingAs($teacher)->postJson(route('online.exam.start', $room), ['mode' => 'sync', 'questions' => $qs, 'seconds' => 0])->assertOk();
        $this->assertSame($secs, array_column(OnlineExam::latest('id')->first()->plan, 'sec'));

        $this->actingAs($teacher)->postJson(route('online.exam.start', $room), ['mode' => 'free', 'questions' => $qs, 'seconds' => 25])->assertOk();
        $this->assertSame(array_fill(0, 8, 25), array_column(OnlineExam::latest('id')->first()->plan, 'sec'));
    }

    public function test_saved_class_exam_templates(): void
    {
        [$teacher, $classroom, $student, $other, $room] = $this->live();
        $otherTeacher = $this->makeUser($teacher->school, Roles::TEACHER);
        $settings = ['mode' => 'free', 'seconds' => 25, 'total_min' => 7, 'reveal' => false, 'chat_off' => true, 'shuffle' => false];

        // ذخیره بدونِ شروع: پیش‌نویسِ «کلاسی»، برای بچه‌ها دیده نمی‌شود
        $id = $this->actingAs($teacher)->postJson(route('online.exam.save', $room), ['title' => 'مرورِ جمع', 'questions' => $this->questions(),
            'settings' => $settings])->assertOk()->json('id');
        $tpl = SmartExam::findOrFail($id);
        $this->assertSame(['class', 'draft'], [$tpl->kind, $tpl->status]);
        $this->assertTrue($tpl->rules['saved']);
        $this->assertSame('free', $tpl->rules['class']['mode']);
        $this->assertNull(OnlineExam::first());
        $this->actingAs($student)->postJson(route('online.exam.save', $room), ['questions' => $this->questions()])->assertForbidden();

        // در «ساخته‌های من»: بخشِ «آزمون‌های کلاسی» (و نه در آزمون‌های هوشمند)
        $lists = $this->actingAs($teacher)->getJson(route('online.exam.sources', [$room, 'kind' => 'lists']))->assertOk()->json();
        $this->assertSame([$id], array_column($lists['class'], 'id'));
        $this->assertTrue($lists['class'][0]['saved']);
        $this->assertSame(25, $lists['class'][0]['settings']['seconds']);
        $this->assertNotContains($id, array_column($lists['exams'], 'id'));
        $this->assertSame($classroom->id, $lists['ctx']['classroom_id']);

        // ویرایش: همان قالب به‌روز می‌شود (آزمونِ تکراری ساخته نمی‌شود)
        $q2 = $this->questions();
        $q2[0]['prompt'] = '۲+۴ چند می‌شود؟';
        $this->assertSame($id, $this->actingAs($teacher)->postJson(route('online.exam.save', $room), ['exam_id' => $id, 'title' => 'مرورِ جمع ۲',
            'questions' => $q2, 'settings' => $settings])->assertOk()->json('id'));
        $this->assertSame('۲+۴ چند می‌شود؟', $tpl->fresh()->questions()->orderBy('sort')->first()->prompt);
        $this->assertSame(1, SmartExam::where('kind', 'class')->count());

        // آزمونِ غیرکلاسی یا آزمونِ معلمِ دیگر دست نمی‌خورد → نسخه‌ی کلاسیِ تازه
        $practice = SmartExam::create(['school_id' => $teacher->school_id, 'teacher_id' => $teacher->id, 'title' => 'تمرینی', 'kind' => 'practice', 'status' => 'published']);
        $copy = $this->actingAs($teacher)->postJson(route('online.exam.save', $room), ['exam_id' => $practice->id, 'questions' => $q2])->assertOk()->json('id');
        $this->assertNotSame($practice->id, $copy);
        $this->assertSame('practice', $practice->fresh()->kind);
        $this->actingAs($otherTeacher)->postJson(route('online.exam.archive', $room), ['exam_id' => $id])->assertForbidden();

        // شروعِ سریع از قالب با تنظیماتِ خودش
        $this->actingAs($teacher)->postJson(route('online.exam.start', $room), $settings + ['exam_id' => $id])->assertOk();
        $oe = OnlineExam::firstOrFail();
        $this->assertSame([$id, 'free'], [$oe->smart_exam_id, $oe->mode]);
        $this->assertSame([25], array_values(array_unique(array_column($oe->plan, 'sec'))));
        $this->assertFalse($room->fresh()->opt('chat', true));
        $this->assertSame(1, collect($this->actingAs($teacher)->getJson(route('online.exam.sources', [$room, 'kind' => 'lists']))->json('class'))->firstWhere('id', $id)['runs']);

        // قالبِ اجراشده ویرایش شود → نسخه‌ی تازه (نتیجه‌های قبلی دست نمی‌خورند)
        $this->exam($room, $student);
        $this->assertNotSame($id, $this->actingAs($teacher)->postJson(route('online.exam.save', $room), ['exam_id' => $id, 'questions' => $q2])->json('id'));

        // بایگانی
        $this->actingAs($teacher)->postJson(route('online.exam.archive', $room), ['exam_id' => $id])->assertOk();
        $this->assertNotContains($id, array_column($this->actingAs($teacher)->getJson(route('online.exam.sources', [$room, 'kind' => 'lists']))->json('class'), 'id'));
        $this->actingAs($teacher)->postJson(route('online.exam.archive', $room), ['exam_id' => $practice->id])->assertNotFound();
    }

    public function test_question_sources_and_class_mistakes(): void
    {
        [$teacher, $classroom, $student, $other, $room] = $this->live();
        $stranger = $this->makeUser($teacher->school, Roles::STUDENT);   // در این کلاس نیست
        $otherTeacher = $this->makeUser($teacher->school, Roles::TEACHER);

        // بازی: «کوتاه‌پاسخ» → «جای خالی»
        $game = EduGame::create(['school_id' => $teacher->school_id, 'teacher_id' => $teacher->id, 'template_key' => 'snakes', 'title' => 'بازیِ اعداد', 'status' => 'published']);
        EduGameQuestion::create(['edu_game_id' => $game->id, 'type' => 'mc', 'prompt' => '۳×۳ ؟', 'choices' => [['value' => '۶'], ['value' => '۹', 'correct' => true]], 'points' => 10, 'sort' => 0]);
        EduGameQuestion::create(['edu_game_id' => $game->id, 'type' => 'short', 'prompt' => 'نصفِ ۱۰ ؟', 'answer' => ['۵'], 'points' => 10, 'sort' => 1]);
        // مسابقه‌ی زنده
        $contest = LiveContest::create(['school_id' => $teacher->school_id, 'teacher_id' => $teacher->id, 'title' => 'مسابقه‌ی جمعه', 'code' => '123456',
            'questions' => [['prompt' => 'رنگِ آسمان؟', 'choices' => ['آبی', 'قرمز'], 'answer' => 0]]]);
        $foreign = LiveContest::create(['school_id' => $teacher->school_id, 'teacher_id' => $otherTeacher->id, 'title' => 'مالِ دیگری', 'code' => '654321',
            'questions' => [['prompt' => 'سؤالِ دیگری', 'choices' => ['الف', 'ب'], 'answer' => 0]]]);

        $lists = $this->actingAs($teacher)->getJson(route('online.exam.sources', [$room, 'kind' => 'lists']))->assertOk()->json();
        $this->assertSame('بازیِ اعداد', $lists['games'][0]['title']);
        $this->assertCount(1, $lists['contests']);
        $g = $this->actingAs($teacher)->getJson(route('online.exam.sources', [$room, 'kind' => 'game', 'id' => $game->id]))->assertOk()->json('questions');
        $this->assertSame('blank', $g[1]['type']);
        $this->assertSame('۵', $g[1]['answer']);
        $c = $this->actingAs($teacher)->getJson(route('online.exam.sources', [$room, 'kind' => 'contest', 'id' => $contest->id]))->assertOk()->json('questions');
        $this->assertSame([['value' => 'آبی', 'correct' => true], ['value' => 'قرمز', 'correct' => false]], $c[0]['choices']);
        $this->actingAs($teacher)->getJson(route('online.exam.sources', [$room, 'kind' => 'contest', 'id' => $foreign->id]))->assertNotFound();
        $this->actingAs($student)->getJson(route('online.exam.sources', [$room, 'kind' => 'lists']))->assertForbidden();

        // اشتباه‌ها: مسابقه (دو نفر)، بازی (یک نفر)، کسی که در کلاس نیست شمرده نمی‌شود
        foreach ([$student, $other, $stranger] as $u) {
            LiveContestAnswer::create(['live_contest_id' => $contest->id, 'student_id' => $u->id, 'q_index' => 0, 'choice' => 1, 'correct' => false, 'points' => 0, 'ms' => 900, 'created_at' => now()]);
        }
        LiveContestAnswer::create(['live_contest_id' => $foreign->id, 'student_id' => $student->id, 'q_index' => 0, 'choice' => 1, 'correct' => false, 'points' => 0, 'ms' => 900, 'created_at' => now()]);
        \App\Models\EduGameAttempt::create(['edu_game_id' => $game->id, 'student_id' => $student->id, 'score' => 10, 'max_score' => 20, 'status' => 'completed',
            'progress' => ['answers' => [['picked' => 1, 'correct' => true], ['picked' => '۴', 'correct' => false]]]]);

        $m = $this->actingAs($teacher)->getJson(route('online.exam.sources', [$room, 'kind' => 'mistakes', 'days' => 30]))->assertOk()->json('questions');
        $this->assertCount(2, $m);
        $this->assertSame('رنگِ آسمان؟', $m[0]['prompt']);
        $this->assertSame(2, $m[0]['wrong']);
        $this->assertSame('contest', $m[0]['from'][0]['kind']);
        $this->assertSame('نصفِ ۱۰ ؟', $m[1]['prompt']);
        $this->assertSame(1, $m[1]['wrong']);
        $this->assertNotContains('سؤالِ دیگری', array_column($m, 'prompt'));

        // «آزمونِ مرورِ اشتباه‌ها» با همین سؤال‌ها
        $this->actingAs($teacher)->postJson(route('online.exam.start', $room), ['mode' => 'sync', 'questions' => $m, 'title' => 'مرورِ اشتباه‌ها'])->assertOk();
        $exam = SmartExam::where('title', 'مرورِ اشتباه‌ها')->firstOrFail();
        $this->assertSame(['mc', 'blank'], $exam->questions->pluck('type')->all());
        // یک آزمونِ آماده‌ی معلم هم مستقیم اجرا می‌شود (آزمونِ معلمِ دیگر نه)
        $foreignExam = SmartExam::create(['school_id' => $teacher->school_id, 'teacher_id' => $otherTeacher->id, 'title' => 'x', 'kind' => 'practice', 'status' => 'draft']);
        $this->actingAs($teacher)->postJson(route('online.exam.start', $room), ['mode' => 'sync', 'exam_id' => $foreignExam->id])->assertNotFound();
        $this->actingAs($teacher)->postJson(route('online.exam.start', $room), ['mode' => 'free', 'exam_id' => $exam->id])->assertOk();
        // آزمونِ قبلی خودکار تمام شد
        $this->assertSame(1, OnlineExam::where('status', 'ended')->count());

        // اشتباهِ آزمون: فقط جوابِ غلط شمرده می‌شود؛ بی‌جواب (وقت تمام شد) اشتباه نیست
        $att = SmartExamAttempt::create(['smart_exam_id' => $exam->id, 'student_id' => $other->id, 'status' => 'graded', 'started_at' => now(), 'finished_at' => now()]);
        $qs = $exam->questions->values();
        \App\Models\SmartExamAnswer::create(['attempt_id' => $att->id, 'question_id' => $qs[0]->id, 'q_index' => 0, 'value' => ['value' => 'قرمز'], 'correct' => false, 'awarded' => 0]);
        \App\Models\SmartExamAnswer::create(['attempt_id' => $att->id, 'question_id' => $qs[1]->id, 'q_index' => 1, 'value' => ['value' => null], 'correct' => false, 'awarded' => 0]);
        $m2 = collect($this->actingAs($teacher)->getJson(route('online.exam.sources', [$room, 'kind' => 'mistakes', 'kinds' => ['exam']]))->assertOk()->json('questions'));
        $this->assertSame(['رنگِ آسمان؟'], $m2->pluck('prompt')->all());
    }

    /** کلاسِ ۳۰ نفره: «بستن» فوراً کلاس را آزاد می‌کند و تصحیحِ همه پس از پاسخ کامل می‌شود؛ آزمونِ تازه بلافاصله شروع می‌شود. */
    public function test_close_in_big_class_frees_room_and_grades_everyone(): void
    {
        [$teacher, $classroom, $student, $other, $room] = $this->live();
        $kids = collect([$student, $other]);
        for ($i = 0; $i < 28; $i++) {
            $u = $this->makeUser($teacher->school, Roles::STUDENT);
            DB::table('classroom_student')->insert(['classroom_id' => $classroom->id, 'student_id' => $u->id]);
            $this->actingAs($u)->postJson(route('online.join', $room))->assertOk();
            $kids->push($u);
        }
        $this->actingAs($teacher)->postJson(route('online.exam.start', $room), ['mode' => 'free', 'questions' => $this->questions(), 'seconds' => 20])->assertOk();
        $oe = OnlineExam::firstOrFail();
        $this->assertSame(30, SmartExamAttempt::where('online_exam_id', $oe->id)->count());
        $this->travelMs(3100);
        foreach ($kids->take(10) as $kid) {
            $e = $this->exam($room, $kid);
            $this->actingAs($kid)->postJson(route('online.exam.answer', $room), ['k' => $e['k'], 'value' => $e['q']['type'] === 'blank' ? 'تهران' : $e['q']['choices'][0]])->assertOk();
        }

        $this->actingAs($teacher)->postJson(route('online.exam.control', $room), ['action' => 'end'])->assertOk();
        $m = $this->exam($room, $teacher);
        $this->assertSame('end', $m['phase']);
        $this->assertCount(30, $m['rows']);

        // بستن: کلاس آزاد و (پس از پاسخ) هیچ تلاشی تصحیح‌نشده نمی‌ماند
        $this->actingAs($teacher)->postJson(route('online.exam.control', $room), ['action' => 'close'])->assertOk();
        $this->assertNull($room->fresh()->opt('exam'));
        $this->assertNull($this->exam($room, $teacher));
        $this->assertSame(0, SmartExamAttempt::where('online_exam_id', $oe->id)->whereIn('status', ['in_progress', 'grading'])->count());

        // آزمونِ تازه بی‌درنگ
        $this->actingAs($teacher)->postJson(route('online.exam.start', $room), ['mode' => 'sync', 'questions' => $this->questions()])->assertOk();
        $this->assertSame('ready', $this->exam($room, $student)['phase']);
    }
}
