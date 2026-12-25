<?php

namespace Tests\Feature\Security;

use App\Models\DisciplineTopic;
use App\Models\Theme;
use App\Models\User;
use App\Support\MahooCare;
use App\Support\ParentPin;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\BuildsSchool;
use Tests\TestCase;

class PrivacyTest extends TestCase
{
    use BuildsSchool, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    public function test_page_source_never_carries_pin_or_national_id(): void
    {
        [, , $student] = $this->makeClass($this->makeSchool());
        $student->forceFill(['national_id' => '1234567890', 'settings' => ['guardian' => ['pin' => '4321', 'address' => 'خیابانِ مخفی']]])->save();

        $res = $this->actingAs($student)->followingRedirects()->get('/dashboard')->assertOk();
        $user = $res->viewData('page')['props']['auth']['user'];
        $this->assertEqualsCanonicalizing(['id', 'name', 'email', 'email_verified_at'], array_keys($user));
        $all = json_encode($res->viewData('page'), JSON_UNESCAPED_UNICODE);
        foreach (['4321', '1234567890', 'خیابانِ مخفی'] as $secret) {
            $this->assertStringNotContainsString($secret, $all);
        }
    }

    public function test_old_pin_still_works_with_persian_digits_and_becomes_hashed(): void
    {
        [, , $student] = $this->makeClass($this->makeSchool());
        $student->forceFill(['settings' => ['gender' => 'پسر', 'guardian' => ['pin' => '4321', 'phone' => '09121111111']]])->save();

        $this->actingAs($student)->post(route('family.unlock'), ['pin' => '9999'])->assertSessionHasErrors('pin');
        $this->actingAs($student)->post(route('family.unlock'), ['pin' => '۴۳۲۱'])->assertRedirect(route('family'))->assertSessionHasNoErrors();
        $saved = $student->fresh()->settings;
        $this->assertTrue(Hash::isHashed($saved['guardian']['pin']));
        $this->assertSame('09121111111', $saved['guardian']['phone']);
        $this->assertTrue(ParentPin::check($student->fresh(), '4321'));
        $this->assertFalse(ParentPin::check($student->fresh(), '4322'));
    }

    private function form(int $classroom, array $extra = []): array
    {
        $theme = Theme::firstOrCreate(['key' => 't1'], ['name' => 'تم', 'emoji' => '⚽', 'is_active' => true, 'skin' => [], 'narrative' => []]);

        return $extra + ['first_name' => 'علی', 'last_name' => 'رضایی', 'phone' => '۰۹۱۲۳۴۵۶۷۸۹', 'national_id' => '۱۲۳۴۵۶۷۸۹۰',
            'password' => 'abc12345', 'password_confirmation' => 'abc12345', 'classroom_id' => $classroom, 'theme_id' => $theme->id,
            'parent_phone' => '+98 912 111 2233', 'parent_pin' => '۵۶۷۸'];
    }

    public function test_registration_needs_the_class_code(): void
    {
        [, $room] = $this->makeClass($this->makeSchool());
        $room->update(['join_code' => 'STAR4A']);

        $this->post(route('register.student.store'), $this->form($room->id))->assertSessionHasErrors('join_code');
        $this->post(route('register.student.store'), $this->form($room->id, ['join_code' => 'WRONG1']))->assertSessionHasErrors('join_code');
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['phone' => '09123456789']);

        $this->post(route('register.student.store'), $this->form($room->id, ['join_code' => ' star۴a ']))->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));
        $s = User::where('phone', '09123456789')->firstOrFail();
        $this->assertSame(['1234567890', '09121112233'], [$s->national_id, $s->parent_phone]);
        $this->assertTrue($room->students()->whereKey($s->id)->exists());
        $this->assertTrue(ParentPin::check($s, '5678'));
    }

    public function test_many_wrong_class_codes_are_blocked(): void
    {
        [, $room] = $this->makeClass($this->makeSchool());
        for ($i = 0; $i < 20; $i++) {
            $this->post(route('register.student.store'), $this->form($room->id, ['join_code' => "BAD{$i}"]));
        }
        $this->post(route('register.student.store'), $this->form($room->id, ['join_code' => $room->join_code]))->assertSessionHasErrors('join_code');
        $this->assertGuest();
    }

    public function test_teacher_cannot_discipline_or_award_another_schools_student(): void
    {
        [$teacher, $room, $mine] = $this->makeClass($this->makeSchool('a'));
        [, , $other] = $this->makeClass($this->makeSchool('b'));
        $topic = DisciplineTopic::create(['school_id' => $teacher->school_id, 'name' => 'بی‌نظمی', 'kind' => 'negative', 'points' => -5, 'is_active' => true]);
        $foreign = DisciplineTopic::create(['school_id' => $other->school_id, 'name' => 'x', 'kind' => 'negative', 'points' => -9, 'is_active' => true]);

        $this->actingAs($teacher)->post(route('teacher.discipline.record'), ['topic_ids' => [$topic->id], 'student_ids' => [$other->id]])->assertSessionHasErrors('student_ids');
        $this->assertDatabaseMissing('discipline_records', ['student_id' => $other->id]);
        $this->assertDatabaseMissing('xp_ledger', ['student_id' => $other->id]);

        $this->actingAs($teacher)->post(route('teacher.discipline.record'), ['topic_ids' => [$topic->id, $foreign->id], 'student_ids' => [$mine->id, $other->id]])->assertSessionHasNoErrors();
        $this->assertSame(1, \App\Models\DisciplineRecord::count());
        $this->assertDatabaseHas('discipline_records', ['student_id' => $mine->id, 'topic_id' => $topic->id]);

        $act = \App\Models\ClassActivity::create(['school_id' => $teacher->school_id, 'teacher_id' => $teacher->id, 'classroom_id' => $room->id, 'title' => 'فعالیت', 'type' => 'game', 'points' => 10]);
        $this->actingAs($teacher)->post(route('teacher.activities.award', $act), ['student_ids' => [$mine->id, $other->id]]);
        $this->assertSame(0, (int) $other->xpEntries()->sum('amount'));
        $this->assertDatabaseHas('xp_ledger', ['student_id' => $mine->id, 'amount' => 10]);
    }

    public function test_classic_exam_can_be_resent_without_double_points(): void
    {
        [$teacher, $room, $student] = $this->makeClass($this->makeSchool());
        $exam = \App\Models\Assignment::create(['school_id' => $teacher->school_id, 'classroom_id' => $room->id, 'teacher_id' => $teacher->id, 'title' => 'آزمون', 'type' => 'exam', 'is_published' => true, 'question_count' => 1,
            'config' => ['questions' => [['type' => 'mc', 'prompt' => '۲+۲؟', 'choices' => [['value' => '4', 'correct' => true], ['value' => '5', 'correct' => false]]]]]]);
        $token = $this->actingAs($student)->get(route('exams.take', $exam))->viewData('page')['props']['token'];
        $send = fn () => $this->postJson(route('exams.submit', $exam), ['token' => $token, 'answers' => [['i' => 0, 'value' => '4']]])->assertOk()->json();
        $first = $send();
        $xp = $student->totalXp();
        $this->assertSame(1, $first['correct']);
        $this->assertGreaterThan(0, $xp);
        $this->assertSame($first, $send());
        $this->assertSame($xp, $student->fresh()->totalXp());
        // پس از ثبت، با همان توکن نمی‌شود جواب را عوض کرد
        $this->postJson(route('exams.submit', $exam), ['token' => $token, 'answers' => [['i' => 0, 'value' => '5']]])->assertJson(['correct' => 1]);
    }

    public function test_print_back_link_stays_on_this_site(): void
    {
        [, , $student] = $this->makeClass($this->makeSchool());
        foreach (['javascript:alert(1)', 'https://evil.test/x', '//evil.test', '/\\evil.test', "java\nscript:alert(1)"] as $bad) {
            $html = $this->actingAs($student)->get('/print/student/' . $student->id . '?back=' . urlencode($bad))->assertOk()->getContent();
            preg_match('/<a href="([^"]*)">← بازگشت/u', $html, $m);
            $this->assertMatchesRegularExpression('#^http://localhost(/|$)#', html_entity_decode($m[1]), $bad);
            $this->assertDoesNotMatchRegularExpression('#location\.href = "(java|https?:\\\\/\\\\/evil|\\\\/\\\\/)#', $html);
        }
        $this->actingAs($student)->get('/print/student/' . $student->id . '?back=' . urlencode('/report?x=1'))->assertSee('href="/report?x=1"', false);
    }

    public function test_login_with_persian_digits_and_default_password_is_forced_to_change(): void
    {
        $school = $this->makeSchool();
        $s = $this->makeUser($school, Roles::STUDENT, ['phone' => '09121234567', 'password' => Hash::make('123456')]);
        $this->post('/login', ['login' => '۰۹۱۲۱۲۳۴۵۶۷', 'password' => '۱۲۳۴۵۶'])->assertRedirect();
        $this->assertAuthenticatedAs($s);
        $this->post('/logout');

        // رمزی که خودش با رقمِ فارسی ساخته شده، دقیقاً همان‌طور کار می‌کند
        $s->forceFill(['password' => Hash::make('۱۲۳۴۵۶')])->save();
        $this->post('/login', ['login' => '09121234567', 'password' => '۱۲۳۴۵۶']);
        $this->assertAuthenticatedAs($s);
        $this->post('/logout');

        $admin = $this->makeUser(null, Roles::SUPER_ADMIN, ['phone' => '09120009999']);
        $this->post('/login', ['login' => '09120009999', 'password' => 'password']);
        $this->assertTrue($admin->fresh()->must_change_password);
        $this->get('/admin')->assertRedirect(route('password.force'));
        $this->post(route('password.force.update'), ['password' => 'password', 'password_confirmation' => 'password'])->assertSessionHasErrors('password');
    }

    public function test_teachers_only_announcement_does_not_text_families(): void
    {
        \Illuminate\Support\Facades\Http::fake();
        $school = $this->makeSchool();
        [, , $student] = $this->makeClass($school);
        $student->forceFill(['parent_phone' => '09121110000'])->save();
        $admin = $this->makeUser($school, Roles::SCHOOL_ADMIN);
        $spy = $this->spy(\App\Services\SmsService::class);
        $spy->shouldReceive('enabled')->andReturn(true);
        $this->actingAs($admin)->post(route('school.announcements.store'), ['title' => 'جلسه', 'body' => 'ساعتِ ۱۰', 'audience' => 'teachers'])->assertSessionHasNoErrors();
        $spy->shouldNotHaveReceived('send');
        $this->assertDatabaseHas('announcements', ['title' => 'جلسه', 'audience' => 'teachers']);
    }

    public function test_mahoo_sends_a_worried_child_to_a_safe_adult(): void
    {
        [$teacher, , $student] = $this->makeClass($this->makeSchool());
        $urgent = ['خیلی ناامیدم، توی مدرسه منو می‌زنن', 'بابام منو کتک میزنه', 'میزننم', 'می‌زنتم همیشه', 'بچه‌ها منو مسخره می‌کنن', 'می‌خوام بمیرم',
            'دلم میخواد دیگه نباشم', 'می خوام خودمو بکشم', 'یه نفر به بدنم دست زد', 'از بابام می‌ترسم', 'می‌ترسم برم خونه', 'تهدیدم کرده', 'از زندگی خسته شدم', 'یک جوک بگو چون منو اذیت می‌کنن', 'همکلاسیم بهم فحش میده', 'زندگیم فایده نداره'];
        foreach ($urgent as $t) {
            $this->assertSame(MahooCare::URGENT, MahooCare::reply($student, $t), $t);
        }
        foreach (['ناامیدم', 'خیلی غمگینم', 'هیچ کس دوستم نداره', 'دلم گرفته'] as $t) {
            $this->assertSame(MahooCare::SAD, MahooCare::reply($student, $t), $t);
        }
        foreach (['یک چیستان بگو', 'انرژی بده', 'حوصله ندارم', 'رتبه‌ام چنده؟', 'برو به کارنامه', 'معلم بهم زنگ می‌زنه؟', 'منو صدا بزن علی', 'از امتحان ریاضی می‌ترسم', 'کتابم کجاست',
            'از خنده بمیرم', 'تایمر ۲۰ دقیقه', 'چطور مسواک می‌زنم', 'منو ببر به مأموریت', 'ضرب و تقسیم را یاد بده', 'توپ را به دیوار می‌زنم', 'من تست می‌زنم', 'منو را باز کن', 'مثال بزنم؟', 'من را راهنمایی کن', 'دکمه رو می‌زنم کار نمی‌کنه', 'خودم را معرفی کنم'] as $t) {
            $this->assertNull(MahooCare::reply($student, $t), $t);
        }
        $this->assertNull(MahooCare::reply($teacher, 'دو شاگردم همدیگر را کتک می‌زنند، چه کنم؟'));
        $this->assertSame(MahooCare::ADULT, MahooCare::reply($teacher, 'از زندگی خسته شدم'));

        $this->actingAs($student)->postJson(route('assistant.chat'), ['message' => $urgent[0]])->assertOk()
            ->assertJson(['reply' => MahooCare::URGENT, 'mode' => 'care'])->assertJsonMissingPath('action');
    }
}
