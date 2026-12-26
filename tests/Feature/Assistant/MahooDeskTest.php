<?php

namespace Tests\Feature\Assistant;

use App\Models\AttendanceRecord;
use App\Models\Mission;
use App\Models\ParentNote;
use App\Models\Setting;
use App\Models\XpEntry;
use App\Support\MahooGuide;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\BuildsSchool;
use Tests\TestCase;

/** ماهو برای هر نقش: جوابِ واقعی از داده، کار با تأیید، تمرینِ بی‌نمره و هوش مصنوعیِ ابزاردار. */
class MahooDeskTest extends TestCase
{
    use BuildsSchool, RefreshDatabase;

    private $school;
    private $teacher;
    private $classroom;
    private $sara;
    private $ali;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(now()->next('Monday')->setTime(10, 0));
        $this->seedRoles();
        $this->school = $this->makeSchool();
        [$this->teacher, $this->classroom, $this->sara] = $this->makeClass($this->school);
        $this->ali = $this->addStudent($this->school, $this->classroom);
        $this->sara->update(['name' => 'سارا محمدی']);
        $this->ali->update(['name' => 'علی کریمی']);
    }

    private function ask($user, string $msg, array $extra = []): array
    {
        return $this->actingAs($user)->postJson(route('assistant.chat'), ['message' => $msg] + $extra)->assertOk()->json();
    }

    private function ok($user, array $r): array
    {
        return $this->actingAs($user)->postJson(route('assistant.act'), ['token' => $r['action']['token']])->assertOk()->assertJsonPath('ok', true)->json();
    }

    public function test_teacher_records_and_asks_attendance_in_one_sentence(): void
    {
        $r = $this->ask($this->teacher, 'امروز علی غایب است');
        $this->assertSame('attendance', $r['action']['kind']);
        $this->assertStringContainsString('علی کریمی', implode(' ', $r['action']['lines']));
        $this->assertSame(0, AttendanceRecord::withoutGlobalScopes()->count());

        $this->ok($this->teacher, $r);
        $this->assertSame('absent', AttendanceRecord::withoutGlobalScopes()->where('student_id', $this->ali->id)->value('status'));
        $this->assertSame('present', AttendanceRecord::withoutGlobalScopes()->where('student_id', $this->sara->id)->value('status'));

        $r = $this->ask($this->teacher, 'کی غایب بود؟');
        $this->assertSame('data', $r['mode']);
        $this->assertStringContainsString('علی کریمی', $r['reply']);
        $this->assertArrayNotHasKey('action', $r);

        // مدیر همان را کلاس به کلاس می‌بیند
        $admin = $this->makeUser($this->school, Roles::SCHOOL_ADMIN);
        $this->assertStringContainsString('علی کریمی', $this->ask($admin, 'غایب‌های امروز کی هستند؟')['reply']);
    }

    public function test_attendance_asks_which_class_and_never_reaches_other_classes(): void
    {
        [$other, , $x] = $this->makeClass($this->school);
        $x->update(['name' => 'نیما احدی']);
        $r = $this->ask($this->teacher, 'امروز نیما غایب است');
        $this->assertArrayNotHasKey('action', $r);
        $this->assertStringContainsString('پیدا نکردم', $r['reply']);

        $second = \App\Models\Classroom::create(['school_id' => $this->school->id, 'name' => 'کلاسِ دوم', 'teacher_id' => $this->teacher->id, 'grade' => 'چهارم', 'join_code' => 'ZZ1234']);
        $second->students()->attach([$this->sara->id, $this->ali->id]);
        $r = $this->ask($this->teacher, 'امروز سارا غایب است');
        $this->assertCount(2, $r['next']);
        $r = $this->ask($this->teacher, collect($r['next'])->firstWhere('t', '🏫 کلاسِ دوم')['q']);
        $this->ok($this->teacher, $r);
        $this->assertSame($second->id, (int) AttendanceRecord::withoutGlobalScopes()->where('status', 'absent')->value('classroom_id'));
    }

    public function test_teacher_builds_a_draft_mission_from_own_bank(): void
    {
        $this->makeQuestions($this->teacher, 'کسر', 6);
        $r = $this->ask($this->teacher, 'از کسرها یک مأموریت بساز');
        $this->assertSame('mission', $r['action']['kind']);
        $this->ok($this->teacher, $r);
        $m = Mission::withoutGlobalScopes()->firstOrFail();
        $this->assertFalse((bool) $m->is_active);
        $this->assertCount(5, $m->question_ids);

        $r = $this->ask($this->teacher, 'از فتوسنتز یک مأموریت بساز');
        $this->assertArrayNotHasKey('action', $r);
        $this->assertSame('/teacher/starter', $r['next'][0]['href']);
    }

    public function test_family_note_and_message_to_teacher_need_confirm(): void
    {
        $r = $this->ask($this->teacher, 'به خانواده‌ی سارا بگو: امروز خیلی خوب کتاب خواند');
        $this->assertSame('parent_note', $r['action']['kind']);
        $this->assertSame(0, ParentNote::count());
        $this->ok($this->teacher, $r);
        $n = ParentNote::firstOrFail();
        $this->assertSame([$this->sara->id, false, 'امروز خیلی خوب کتاب خواند'], [$n->student_id, $n->from_parent, $n->body]);

        $mom = $this->makeUser($this->school, Roles::PARENT);
        $mom->children()->attach($this->sara->id);
        $r = $this->ask($mom, 'به معلم بگو: سارا فردا کمی دیر می‌رسد (ساعتِ ۸)');
        $this->assertSame('message_teacher', $r['action']['kind']);
        $this->assertContains('متن: سارا فردا کمی دیر می‌رسد (ساعتِ ۸)', $r['action']['lines']);   // عینِ نوشته‌ی خودش
        $this->ok($mom, $r);
        // پیامِ والد در گفت‌وگوی خانواده‌ی همان فرزند با همان معلم می‌نشیند (Inbox)
        $msg = ParentNote::latest('id')->first();
        $this->assertSame([$mom->id, $this->teacher->id, $this->sara->id, true], [$msg->sender_id, $msg->staff_id, $msg->student_id, $msg->from_parent]);

        // پیامِ نخوانده در کارهای روی میزِ معلم می‌آید
        $todo = collect($this->actingAs($this->teacher)->getJson(route('assistant.hello'))->assertOk()->json('todo'));
        $this->assertTrue($todo->contains('href', '/messages'));
        $this->assertStringContainsString('سارا فردا', $this->ask($this->teacher, 'پیام‌های جدید')['reply']);
    }

    public function test_student_practises_with_two_chances_and_no_points(): void
    {
        $this->makeQuestions($this->teacher, 'کسر', 1);
        $r = $this->ask($this->sara, 'یک سؤال از من بپرس');
        $this->assertSame('quiz', $r['action']['type']);
        $this->assertStringNotContainsString('توضیحِ', json_encode($r, JSON_UNESCAPED_UNICODE));
        $wrong = collect($r['action']['choices'])->search(fn ($c) => str_starts_with($c, 'غلط'));
        $right = collect($r['action']['choices'])->search('درست0');

        $a = $this->postJson(route('assistant.answer'), ['token' => $r['action']['token'], 'choice' => $wrong])->assertOk()->json();
        $this->assertFalse($a['done']);
        $this->assertStringContainsString('راهنمای کسر', $a['reply']);
        $this->assertStringNotContainsString('درست0', $a['reply']);
        $this->assertArrayNotHasKey('right', $a);

        $b = $this->postJson(route('assistant.answer'), ['token' => $a['token'], 'choice' => $right])->assertOk()->json();
        $this->assertTrue($b['ok']);
        $this->assertStringContainsString('توضیحِ کسر', $b['reply']);
        $this->assertSame(0, XpEntry::count());
        // توکنِ کسِ دیگر کار نمی‌کند
        $this->actingAs($this->ali)->postJson(route('assistant.answer'), ['token' => $a['token'], 'choice' => $right])->assertJsonPath('ok', false);
    }

    public function test_energy_question_is_science_not_a_pep_talk(): void
    {
        $this->assertStringNotContainsString('action', $this->ask($this->sara, 'انرژی جنبشی چیست؟')['mode']);
        $this->assertSame('action', $this->ask($this->sara, 'خسته‌ام، انرژی بده')['mode']);
    }

    public function test_navigation_and_guide_know_the_real_menu(): void
    {
        $r = $this->ask($this->teacher, 'برو به دفتر نمره');
        $this->assertSame('/teacher/gradebook', $r['action']['href']);
        $r = $this->ask($this->teacher, 'برو به فروشگاه');
        $this->assertArrayNotHasKey('action', $r);
        $this->assertNotEmpty($r['next']);
        $this->assertStringContainsString('(/teacher/missions)', $this->ask($this->teacher, 'از کجا مأموریت درست می‌شود؟')['reply']);
        $this->assertStringContainsString('حضور و غیاب', $this->ask($this->teacher, 'این صفحه چیست؟', ['page' => '/teacher/attendance'])['reply']);

        // همه‌ی نشانی‌های راهنما واقعاً وجود دارند
        foreach ([$this->teacher, $this->sara, $this->makeUser($this->school, Roles::SCHOOL_ADMIN), $this->makeUser(null, Roles::SUPER_ADMIN)] as $u) {
            foreach (MahooGuide::pages($u) as $p) {
                $this->assertNotNull(rescue(fn () => app('router')->getRoutes()->match(\Illuminate\Http\Request::create($p['href'])), null, false), $p['href']);
            }
        }
    }

    public function test_every_role_gets_a_real_answer_without_ai(): void
    {
        $admin = $this->makeUser($this->school, Roles::SCHOOL_ADMIN);
        $mom = $this->makeUser($this->school, Roles::PARENT);
        $mom->children()->attach($this->sara->id);
        $root = $this->makeUser(null, Roles::SUPER_ADMIN);
        $root->update(['password' => bcrypt('Another-pass-9')]);

        foreach ([[$this->teacher, 'خلاصه‌ی امروز', 'حضور و غیابِ امروز ثبت نشده'], [$this->teacher, 'وضعیت سارا', 'سارا محمدی'], [$this->teacher, 'سارا', 'سارا محمدی'],
            [$admin, 'سلام', 'هنوز حضور و غیابِ امروز'], [$admin, 'فعالیت معلم‌ها چطور بوده؟', $this->teacher->name], [$admin, 'مقایسه‌ی کلاس‌ها', $this->classroom->name],
            [$mom, 'امروز چه خبر؟', 'سارا محمدی'], [$mom, 'در خانه چه کمکی کنم؟', 'ده دقیقه‌ی امشب'], [$root, 'وضعیت سامانه', 'نبضِ سامانه'], [$this->sara, 'امروز چه کار کنم؟', 'امروز']] as [$u, $q, $want]) {
            $r = $this->ask($u, $q);
            $this->assertSame('data', $r['mode'], $q);
            $this->assertStringContainsString($want, $r['reply'], $q);
        }
        // دانش‌آموزِ کلاسِ دیگر برای این معلم ناشناس است
        $x = $this->makeClass($this->school)[2];
        $x->update(['name' => 'نیما احدی']);
        $this->assertStringNotContainsString('نیما احدی', $this->ask($this->teacher, 'وضعیت نیما احدی')['reply']);
    }

    public function test_ai_uses_tools_with_masked_names_and_only_proposes(): void
    {
        Setting::put('ai_provider', 'anthropic');
        Setting::put('anthropic_key', 'k');
        $sent = [];
        Http::fake(function ($r) use (&$sent) {
            $sent[] = json_encode($r->data(), JSON_UNESCAPED_UNICODE);

            return count($sent) === 1
                ? Http::response(['content' => [['type' => 'tool_use', 'id' => 't1', 'name' => 'list_students', 'input' => (object) []]]])
                : Http::response(['content' => [['type' => 'tool_use', 'id' => 't2', 'name' => 'do_award', 'input' => ['student' => "[شاگرد{$this->sara->id}]", 'amount' => 3, 'reason' => 'کمک به دوستش']]]]);
        });
        $r = $this->ask($this->teacher, 'از بچه‌ها آن که اسمش اولِ الفبا نیست و به دوستش کمک کرد را سه‌تایی تشویق کن');
        $this->assertCount(2, $sent);
        $this->assertStringNotContainsString('سارا محمدی', implode($sent));
        $this->assertStringContainsString("[شاگرد{$this->sara->id}]", $sent[1]);
        $this->assertSame('award', $r['action']['kind']);
        $this->assertStringContainsString('سارا محمدی', implode(' ', $r['action']['lines']));
        $this->assertSame(0, XpEntry::count());
    }

    public function test_ai_service_without_tools_falls_back_to_plain_chat(): void
    {
        Setting::put('ai_provider', 'anthropic');
        Setting::put('anthropic_key', 'k');
        $n = 0;
        Http::fake(function ($r) use (&$n) {
            $n++;

            return isset($r->data()['tools']) ? Http::response(['error' => ['message' => 'tools not supported']], 400) : Http::response(['content' => [['type' => 'text', 'text' => 'یک ایده‌ی خوب']]]);
        });
        $this->assertStringContainsString('یک ایده‌ی خوب', $this->ask($this->teacher, 'یک ایده برای تدریسِ شعر بده')['reply']);
        $this->assertSame(2, $n);
        $this->ask($this->teacher, 'یک ایده‌ی دیگر برای تدریسِ شعر بده');
        $this->assertSame(3, $n);   // بارِ دوم مستقیم
    }
}
