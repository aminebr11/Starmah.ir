<?php

namespace Tests\Feature\Family;

use App\Models\Assignment;
use App\Models\ClassContent;
use App\Models\Classroom;
use App\Models\ContentView;
use App\Models\Mission;
use App\Models\Theme;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Concerns\BuildsSchool;
use Tests\TestCase;

/** نسخه‌ی ۱۲۶: شماره‌ی مشترکِ خواهر و برادر، «انجام دادمِ» تکلیف و پیشخوان. */
class SharedPhoneTest extends TestCase
{
    use BuildsSchool, RefreshDatabase;

    private $teacher;
    private $room;
    private $student;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        [$this->teacher, $this->room, $this->student] = $this->makeClass($this->makeSchool());
        $this->student->update(['name' => 'سارا رضایی', 'phone' => '09121110001', 'password' => Hash::make('ghazal12')]);
    }

    private function register(string $first, string $pass)
    {
        $theme = Theme::firstOrCreate(['key' => 'stars'], ['name' => 'ستاره', 'emoji' => '⭐', 'is_active' => true, 'skin' => [], 'narrative' => []]);

        return $this->post(route('register.student.store'), ['first_name' => $first, 'last_name' => 'رضایی', 'phone' => '۰۹۱۲ ۱۱۱ ۰۰۰۱', 'password' => $pass, 'password_confirmation' => $pass,
            'classroom_id' => $this->room->id, 'join_code' => $this->room->join_code, 'theme_id' => $theme->id, 'parent_phone' => '09121110001']);
    }

    public function test_a_sibling_can_register_with_the_same_phone_but_not_the_same_child_twice(): void
    {
        $this->register('سارا', 'ghazal12')->assertSessionHasErrors('phone');
        $this->register('علی', 'ghazal12')->assertSessionHasNoErrors();
        $this->assertSame(2, User::where('phone', '09121110001')->count());
        $this->post('/logout');

        // شماره و رمزِ یکسان ← کدام فرزند؟
        $this->post('/login', ['login' => '09121110001', 'password' => 'ghazal12'])->assertRedirect(route('login.which'));
        $this->assertGuest();
        $cards = $this->get(route('login.which'))->assertOk()->viewData('page')['props']['accounts'];
        $this->assertSame(['سارا رضایی', 'علی رضایی'], array_column($cards, 'name'));
        $this->post(route('login.which'), ['id' => $this->teacher->id])->assertRedirect(route('login'));   // حسابِ بیرون از فهرست
        $this->assertGuest();

        $this->post('/login', ['login' => '09121110001', 'password' => 'ghazal12']);
        $ali = User::where('name', 'علی رضایی')->sole();
        $this->post(route('login.which'), ['id' => $ali->id])->assertRedirect(route('dashboard', absolute: false));
        $this->assertAuthenticatedAs($ali);
    }

    public function test_different_passwords_go_straight_in_and_a_wrong_one_lists_nobody(): void
    {
        $ali = $this->addStudent($this->teacher->school, $this->room);
        $ali->update(['phone' => '09121110001', 'password' => Hash::make('other-pass')]);
        $this->post('/login', ['login' => '09121110001', 'password' => 'nope'])->assertSessionHasErrors('login');
        $this->get(route('login.which'))->assertRedirect(route('login'));
        $this->post('/login', ['login' => '09121110001', 'password' => 'other-pass']);
        $this->assertAuthenticatedAs($ali);
    }

    public function test_sms_reset_asks_which_child(): void
    {
        $ali = $this->addStudent($this->teacher->school, $this->room);
        $ali->update(['phone' => '09121110001', 'name' => 'علی رضایی']);
        Cache::put('otp:09121110001', '123456', 300);
        $form = ['phone' => '09121110001', 'code' => '۱۲۳۴۵۶', 'password' => 'taze-ramz', 'password_confirmation' => 'taze-ramz'];
        $this->post(route('password.phone.reset'), ['code' => '000000'] + $form)->assertSessionHasErrors('code')->assertSessionMissing('otp_accounts');
        $this->post(route('password.phone.reset'), $form)->assertSessionHas('otp_accounts');
        $this->assertFalse(Hash::check('taze-ramz', $ali->fresh()->password));
        $this->post(route('password.phone.reset'), $form + ['user_id' => $ali->id])->assertRedirect(route('login'));
        $this->assertTrue(Hash::check('taze-ramz', $ali->fresh()->password));
        $this->assertTrue(Hash::check('ghazal12', $this->student->fresh()->password));
    }

    public function test_two_staff_members_cannot_share_a_phone(): void
    {
        $admin = $this->makeUser($this->teacher->school, Roles::SCHOOL_ADMIN);
        $mate = $this->makeUser($this->teacher->school, Roles::TEACHER);
        $this->actingAs($admin)->from('/school')->put(route('manage.users.update', $mate), ['name' => $mate->name, 'phone' => $this->teacher->phone])->assertSessionHasErrors('phone');
        $this->actingAs($admin)->from('/school')->put(route('manage.users.update', $mate), ['name' => $mate->name, 'phone' => '09121110001'])->assertSessionHasNoErrors();
    }

    public function test_homework_done_with_a_photo_reaches_the_teacher(): void
    {
        Storage::fake('public');
        $other = $this->addStudent($this->teacher->school, $this->room);
        $room2 = Classroom::create(['school_id' => $this->teacher->school_id, 'name' => 'کلاسِ دوم', 'teacher_id' => $this->teacher->id, 'grade' => 'چهارم', 'join_code' => Str::upper(Str::random(6))]);
        $stranger = $this->addStudent($this->teacher->school, $room2);
        $this->actingAs($this->teacher)->post(route('teacher.materials.store'), ['type' => 'homework', 'title' => 'صفحه‌ی ۲۰', 'classroom_id' => $this->room->id])->assertSessionHasNoErrors();
        $hw = ClassContent::sole();

        $props = $this->actingAs($this->student)->get(route('my.content', ['tab' => 'homework']))->viewData('page')['props'];
        $this->assertFalse($props['homework'][0]['done']);
        $this->postJson(route('my.homework.done', $hw), ['photo' => UploadedFile::fake()->create('a.php', 10)])->assertStatus(422);
        $this->postJson(route('my.homework.done', $hw))->assertOk()->assertJson(['ok' => true, 'photo' => null]);
        $this->postJson(route('my.homework.done', $hw), ['photo' => UploadedFile::fake()->create('a.jpg', 10, 'image/jpeg')])->assertOk();
        $this->postJson(route('my.homework.done', $hw), ['photo' => UploadedFile::fake()->create('b.jpg', 10, 'image/jpeg')])->assertOk();
        $this->assertCount(1, Storage::disk('public')->allFiles('homework-photos'));
        $this->assertSame(1, ContentView::count());
        // تکلیفِ کلاسِ دیگر: نه می‌بیند، نه می‌تواند ثبت کند
        $this->assertSame([], $this->actingAs($stranger)->get(route('my.content'))->viewData('page')['props']['homework']);
        $this->postJson(route('my.homework.done', $hw))->assertForbidden();

        $item = json_decode(json_encode($this->actingAs($this->teacher)->get(route('teacher.materials'))->viewData('page')['props']['items'][0]), true);
        $this->assertSame([1, [$other->name]], [$item['completed_count'], $item['pending']]);
        $this->assertNotNull($item['viewers'][0]['photo']);
        $this->delete(route('teacher.materials.destroy', $hw));
        $this->assertSame([], Storage::disk('public')->allFiles('homework-photos'));
    }

    public function test_dashboard_hides_expired_missions_and_ranks_everyone_in_the_team(): void
    {
        $theme = Theme::firstOrCreate(['key' => 'stars'], ['name' => 'ستاره', 'emoji' => '⭐', 'is_active' => true, 'skin' => [], 'narrative' => []]);
        $this->student->update(['theme_id' => $theme->id]);
        foreach (range(1, 7) as $i) {
            $s = $this->addStudent($this->teacher->school, $this->room);
            $s->update(['theme_id' => $theme->id]);
            \App\Models\XpEntry::create(['student_id' => $s->id, 'amount' => 10 * $i, 'reason' => 'تست']);
        }
        $base = ['school_id' => $this->teacher->school_id, 'teacher_id' => $this->teacher->id, 'type' => 'quiz', 'is_active' => true, 'xp_reward' => 5];
        Mission::create($base + ['title' => 'گذشته', 'repeat_mode' => 'daily', 'ends_on' => now()->subDay()]);
        Mission::create($base + ['title' => 'امروز', 'repeat_mode' => 'daily']);
        $p = $this->actingAs($this->student)->get(route('dashboard'))->viewData('page')['props'];
        $this->assertSame(['امروز'], collect($p['missionsToday'])->pluck('title')->all());
        $this->assertSame(8, $p['me']['rank_group']);
    }

    public function test_a_new_assignment_is_announced_and_listed_beside_homework(): void
    {
        $subject = \App\Models\Subject::create(['name' => 'ریاضی', 'slug' => 'math', 'grade' => 'چهارم', 'is_active' => true]);
        $topic = \App\Models\Topic::create(['subject_id' => $subject->id, 'name' => 'جمع', 'slug' => 'add']);
        $skill = \App\Models\Skill::create(['topic_id' => $topic->id, 'name' => 'جمعِ ساده', 'slug' => 'add1']);
        $foreign = $this->makeClass($this->makeSchool('other'))[1];
        $data = ['title' => 'تمرینِ جمع', 'type' => 'homework', 'skill_ids' => [$skill->id], 'question_count' => 5];
        $this->actingAs($this->teacher)->post(route('teacher.assignments.store'), $data + ['classroom_id' => $foreign->id])->assertNotFound();
        $this->post(route('teacher.assignments.store'), $data + ['classroom_id' => $this->room->id])->assertRedirect();
        $a = Assignment::sole();
        $this->assertDatabaseHas('announcement_recipients', ['user_id' => $this->student->id]);
        $this->assertSame([$a->id], array_column($this->actingAs($this->student)->get(route('my.content'))->viewData('page')['props']['tests'], 'id'));
    }
}
