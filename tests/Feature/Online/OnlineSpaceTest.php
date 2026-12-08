<?php

namespace Tests\Feature\Online;

use App\Models\OnlineParticipant;
use App\Models\OnlineRoom;
use App\Models\OnlineSpace;
use App\Models\User;
use App\Models\XpEntry;
use App\Support\OnlineAccess;
use App\Support\OnlineSpaces;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\BuildsSchool;
use Tests\TestCase;

/** «کلاسِ آنلاینِ مستقل»: درخواست، تأیید، ورودِ برگزارکننده و مهمان، ظرفیت، قرنطینه، انقضا و جداییِ کامل از کلاسِ مدرسه. */
class OnlineSpaceTest extends TestCase
{
    use BuildsSchool, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        OnlineAccess::forget();
    }

    private function request(array $over = []): OnlineSpace
    {
        $this->post(route('space.request'), array_merge([
            'name' => 'مریم احمدی', 'phone' => '۰۹۱۲۱۱۱۲۲۳۳', 'title' => 'ریاضیِ خصوصی', 'capacity' => 3, 'days' => 30,
        ], $over))->assertSessionHasNoErrors()->assertRedirect();

        return OnlineSpace::latest('id')->firstOrFail();
    }

    /** درخواست + تأییدِ ادمین. خروجی: [space, رمز, ادمینِ کل] */
    private function approved(int $capacity = 3): array
    {
        $this->seedRoles();
        $super = $this->makeUser(null, Roles::SUPER_ADMIN);
        $space = $this->request();
        $this->actingAs($super)->post(route('admin.spaces.approve', $space), ['capacity' => $capacity, 'days' => 30])
            ->assertSessionHasNoErrors()->assertRedirect()->assertSessionHas('space_cred');
        $cred = session('space_cred');
        Auth::logout();

        return [$space->fresh(), $cred['password'], $super];
    }

    /** برگزارکننده وارد می‌شود و کلاس را شروع می‌کند. */
    private function started(int $capacity = 3): array
    {
        [$space, $pass, $super] = $this->approved($capacity);
        $this->post(route('space.host', $space->code), ['username' => '09121112233', 'password' => $pass])->assertRedirect(route('space.show', $space->code));
        $host = User::find($space->host_id);
        $this->assertAuthenticatedAs($host);
        $this->post(route('space.start', $space->code))->assertRedirect();
        $room = OnlineRoom::where('space_id', $space->id)->firstOrFail();
        $this->postJson(route('online.join', $room))->assertOk()->assertJsonPath('me.role', 'host');
        Auth::logout();

        return [$space->fresh(), $room->fresh(), $host, $super];
    }

    private function guest(OnlineSpace $space, string $name): User
    {
        Auth::logout();
        $this->post(route('space.guest', $space->code), ['name' => $name])->assertRedirect();
        $u = Auth::user();
        $this->assertNotNull($u);

        return $u;
    }

    public function test_public_request_form_honeypot_and_limits(): void
    {
        $this->get(route('space.landing'))->assertOk()->assertInertia(fn ($p) => $p->component('Public/OnlineClass')->where('maxCapacity', 100));
        $this->post(route('space.request'), ['name' => 'ربات', 'phone' => '09120000000', 'title' => 'x', 'capacity' => 5, 'days' => 7, 'website' => 'spam'])
            ->assertRedirect(route('space.landing'));
        $this->assertSame(0, OnlineSpace::count());

        $this->post(route('space.request'), ['name' => 'مریم احمدی', 'phone' => '123', 'title' => 'ریاضی', 'capacity' => 5000, 'days' => 5])
            ->assertSessionHasErrors(['phone', 'capacity', 'days']);

        $space = $this->request();
        $this->assertSame('pending', $space->state());
        $this->assertSame('09121112233', $space->phone);          // ارقامِ فارسی یکدست شد
        $this->assertNull($space->code);                           // پیش از تأیید لینکی نیست
        $this->get(route('space.landing', ['t' => $space->track]))->assertInertia(fn ($p) => $p->where('done.track', $space->track));

        // سقفِ درخواست: ۳ در انتظار برای هر شماره، ۵ در ساعت برای هر IP — با پیام روی فرم
        $this->request();
        $this->request();
        $this->post(route('space.request'), ['name' => 'مریم احمدی', 'phone' => '09121112233', 'title' => 'ریاضیِ خصوصی', 'capacity' => 3, 'days' => 7])->assertSessionHasErrors('phone');
        $this->request(['phone' => '09127778899']);
        $this->request(['phone' => '09127778800']);
        $this->post(route('space.request'), ['name' => 'مریم احمدی', 'phone' => '09127778811', 'title' => 'ریاضیِ خصوصی', 'capacity' => 3, 'days' => 7])->assertSessionHasErrors('name');
        $this->assertSame(5, OnlineSpace::count());
    }

    public function test_admin_approves_and_host_account_is_isolated(): void
    {
        [$space, $pass] = $this->approved();
        $this->assertSame('active', $space->status);
        $this->assertSame(8, strlen($space->code));
        $host = User::find($space->host_id);
        $this->assertNull($host->school_id);
        $this->assertNull($host->phone);
        $this->assertTrue(Hash::check($pass, $host->password));
        $this->assertSame($space->id, OnlineSpaces::of($host));

        // از صفحه‌ی ورودِ اصلیِ سایت نمی‌شود وارد شد
        $this->post('/login', ['login' => '09121112233', 'password' => $pass]);
        $this->assertGuest();

        // رمزِ اشتباه
        $this->post(route('space.host', $space->code), ['username' => '09121112233', 'password' => 'wrong'])->assertSessionHasErrors('password');
        $this->assertGuest();

        // کدِ ناشناخته / درخواستِ تأییدنشده: ۴۰۴
        $this->get('/c/zzzzzzzz')->assertNotFound();

        // صفحه‌ی لینک برای مهمان و برگزارکننده
        $this->get(route('space.show', $space->code))->assertOk()->assertInertia(fn ($p) => $p->component('Online/Space')->where('me', null)->where('username', null));
        $this->post(route('space.host', $space->code), ['username' => '۰۹۱۲۱۱۱۲۲۳۳', 'password' => $pass]);
        $this->get(route('space.show', $space->code))->assertInertia(fn ($p) => $p->where('me.kind', 'host')->where('username', '09121112233'));

        // قرنطینه: داشبورد و صفحه‌های دیگر به لینکِ کلاس برمی‌گردند
        $this->get('/dashboard')->assertRedirect(route('space.show', $space->code));
        $this->get(route('online.list'))->assertRedirect(route('space.show', $space->code));
        $this->getJson('/profile')->assertStatus(403);

        // تغییرِ رمز
        $this->post(route('space.password', $space->code), ['current' => $pass, 'password' => 'newpass1', 'password_confirmation' => 'newpass1'])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('newpass1', $host->fresh()->password));
    }

    public function test_host_starts_guests_join_with_full_name_and_use_the_class(): void
    {
        [$space, $room, $host] = $this->started();
        $this->assertSame(0, (int) $room->school_id);
        $this->assertSame($space->id, (int) $room->space_id);
        $this->assertSame('live', $room->status);

        // فقط نام → رد
        $this->post(route('space.guest', $space->code), ['name' => 'علی'])->assertSessionHasErrors('name');
        $this->assertGuest();

        $ali = $this->guest($space, 'علي رضايي');
        $this->assertSame('علی رضایی', $ali->name);
        $this->assertSame('guest', $ali->settings['space_role']);
        $this->assertNull($ali->school_id);
        $join = $this->actingAs($ali)->postJson(route('online.join', $room))->assertOk()->json();
        $this->assertSame('student', $join['me']['role']);
        $this->actingAs($ali)->get(route('online.room', $room))->assertOk()->assertInertia(fn ($p) => $p->where('config.space', true)->where('config.recording', false)->where('config.max', 3));

        $this->actingAs($ali)->postJson(route('online.chat', $room), ['body' => 'سلام استاد'])->assertOk();
        $this->actingAs($ali)->postJson(route('online.hand', $room), ['up' => true])->assertOk();
        $this->actingAs($host)->postJson(route('online.control', $room), ['action' => 'perm', 'user' => $ali->id, 'perm' => 'can_speak', 'value' => true])->assertOk();
        $this->assertTrue($this->actingAs($ali)->postJson(route('online.sync', $room), ['v' => 0])->json('me.can_speak'));

        // ستاره و سؤالِ سریع بدونِ امتیاز
        $this->actingAs($host)->postJson(route('online.control', $room), ['action' => 'star', 'user' => $ali->id])->assertOk();
        $this->actingAs($host)->postJson(route('online.poll', $room), ['question' => '۲+۲؟', 'options' => ['۳', '۴'], 'correct' => 1, 'xp' => 7])->assertOk();
        $poll = \App\Models\OnlinePoll::firstOrFail();
        $this->actingAs($ali)->postJson(route('online.poll.answer', [$room, $poll]), ['choice' => 1])->assertOk();
        $this->actingAs($host)->postJson(route('online.poll.close', [$room, $poll]))->assertOk();

        // ضبط و آزمونِ کلاسی بسته است
        $this->actingAs($host)->post(route('online.record', $room), ['seq' => 0, 'chunk' => UploadedFile::fake()->createWithContent('a.webm', 'AAAA')])->assertForbidden();

        // مهمان با نامِ تکراری که الان در کلاس است، حسابِ جدا می‌گیرد؛ پس از رفتن، همان حساب
        $other = $this->guest($space, 'علی رضایی');
        $this->assertNotSame($ali->id, $other->id);

        // پایان و گزارش (مهمان‌ها در گزارش هستند) و بدونِ امتیاز
        $this->travel(11)->minutes();
        $this->actingAs($host)->postJson(route('online.control', $room), ['action' => 'end'])->assertOk();
        $this->assertSame(0, XpEntry::count());
        $rep = $this->actingAs($host)->getJson(route('online.report', $room))->assertOk()->json();
        $this->assertContains('علی رضایی', collect($rep['rows'])->pluck('name')->all());
        $this->actingAs($host)->get(route('space.show', $space->code))->assertInertia(fn ($p) => $p->has('sessions', 1));

        // پس از پایانِ کلاس، همان نام همان حساب را می‌گیرد
        $again = $this->guest($space, 'علی رضایی');
        $this->assertContains($again->id, [$ali->id, $other->id]);
    }

    public function test_capacity_and_guest_waits_until_teacher_starts(): void
    {
        [$space, $pass] = $this->approved(1);

        // مهمانِ زودرس: صفحه‌ی لینک (منتظرِ معلم)
        $this->post(route('space.guest', $space->code), ['name' => 'سارا محمدی'])->assertRedirect(route('space.show', $space->code));
        $this->getJson(route('space.status', $space->code))->assertJsonPath('live', null);
        Auth::logout();

        $this->post(route('space.host', $space->code), ['username' => '09121112233', 'password' => $pass]);
        $this->post(route('space.start', $space->code));
        $room = OnlineRoom::where('space_id', $space->id)->firstOrFail();
        $this->postJson(route('online.join', $room))->assertOk();
        $this->getJson(route('space.status', $space->code))->assertJsonPath('live', $room->id);

        $a = $this->guest($space, 'سارا محمدی');
        $this->actingAs($a)->postJson(route('online.join', $room))->assertOk();
        $b = $this->guest($space, 'رضا کریمی');
        $this->actingAs($b)->postJson(route('online.join', $room))->assertStatus(423);
    }

    public function test_guests_cannot_cross_spaces_or_enter_school_rooms(): void
    {
        [$space, $room] = $this->started();
        $ali = $this->guest($space, 'علی رضایی');

        // فضای دوم
        $super = User::role(Roles::SUPER_ADMIN)->first();
        Auth::logout();
        $two = $this->request(['phone' => '09125556677']);
        $this->actingAs($super)->post(route('admin.spaces.approve', $two), ['capacity' => 5, 'days' => 7]);
        $pass2 = session('space_cred')['password'];
        Auth::logout();
        $two = $two->fresh();
        // نام کاربری و رمزِ فضای اول روی لینکِ فضای دوم کار نمی‌کند
        $this->post(route('space.host', $two->code), ['username' => '09121112233', 'password' => $pass2])->assertSessionHasErrors('password');
        $this->assertGuest();
        $this->post(route('space.host', $two->code), ['username' => '09125556677', 'password' => $pass2]);
        $host2 = User::find($two->host_id);
        $this->assertAuthenticatedAs($host2);
        $this->post(route('space.start', $two->code));
        $room2 = OnlineRoom::where('space_id', $two->id)->firstOrFail();
        $this->postJson(route('online.join', $room2))->assertOk();
        // برگزارکننده‌ی دوم به صفحه‌ی شروعِ فضای اول راه ندارد
        $this->post(route('space.start', $space->code))->assertForbidden();

        OnlineAccess::forget();
        $this->actingAs($ali)->postJson(route('online.join', $room2))->assertForbidden();
        $this->actingAs($ali)->postJson(route('online.sync', $room2), ['v' => 0])->assertForbidden();
        $this->actingAs(User::find($space->host_id))->postJson(route('online.join', $room2))->assertForbidden();
        $this->actingAs($host2)->postJson(route('online.control', $room), ['action' => 'lock', 'value' => true])->assertForbidden();
    }

    public function test_school_rooms_are_closed_to_space_users_and_space_rooms_to_school_users(): void
    {
        [$space, $room, $host] = $this->started();
        $ali = $this->guest($space, 'علی رضایی');

        $school = $this->makeSchool();
        [$teacher, $classroom, $student] = $this->makeClass($school);
        $schoolRoom = OnlineRoom::create(['school_id' => $school->id, 'teacher_id' => $teacher->id, 'classroom_id' => $classroom->id,
            'title' => 'کلاسِ مدرسه', 'status' => 'live', 'started_at' => now()]);
        OnlineAccess::forget();

        $this->actingAs($ali)->postJson(route('online.join', $schoolRoom))->assertForbidden();
        $this->actingAs($host)->postJson(route('online.join', $schoolRoom))->assertForbidden();
        $this->actingAs($student)->postJson(route('online.join', $room))->assertForbidden();
        $this->actingAs($teacher)->postJson(route('online.join', $room))->assertForbidden();
        // ادمینِ کل ناظر است
        $super = User::role(Roles::SUPER_ADMIN)->first();
        $this->actingAs($super)->postJson(route('online.join', $room))->assertOk()->assertJsonPath('me.role', 'observer');
    }

    public function test_expiry_and_disable_close_the_class(): void
    {
        [$space, $room, $host, $super] = $this->started();
        $ali = $this->guest($space, 'علی رضایی');
        $this->actingAs($ali)->postJson(route('online.join', $room))->assertOk();

        // غیرفعال: کلاسِ زنده بسته می‌شود و ورود و شروع بسته است
        $this->actingAs($super)->post(route('admin.spaces.toggle', $space))->assertRedirect();
        $this->assertSame('disabled', $space->fresh()->status);
        $this->assertSame('ended', $room->fresh()->status);
        $this->actingAs($ali)->postJson(route('online.join', $room))->assertForbidden();
        $this->actingAs($host)->post(route('space.start', $space->code))->assertForbidden();
        Auth::logout();
        $this->post(route('space.guest', $space->code), ['name' => 'رضا کریمی'])->assertForbidden();

        // فعال + انقضا
        $this->actingAs($super)->post(route('admin.spaces.toggle', $space));
        $this->actingAs($host)->post(route('space.start', $space->code))->assertRedirect();
        $live = OnlineRoom::where('space_id', $space->id)->latest('id')->first();
        $this->actingAs($host)->postJson(route('online.join', $live))->assertOk();
        $space->forceFill(['expires_at' => now()->subMinute()])->save();
        $this->actingAs($host)->postJson(route('online.sync', $live), ['v' => 0]);
        $this->assertSame('ended', $live->fresh()->status);
        $this->assertSame('expired', $space->fresh()->state());

        // تمدید
        $this->actingAs($super)->post(route('admin.spaces.extend', $space), ['days' => 7])->assertRedirect();
        $this->assertSame('active', $space->fresh()->state());
    }

    public function test_admin_page_reject_and_destroy(): void
    {
        [$space, , , $super] = $this->started();
        $ali = $this->guest($space, 'علی رضایی');
        $this->actingAs($super)->get(route('admin.spaces'))->assertOk()->assertInertia(fn ($p) => $p->component('Admin/OnlineSpaces')->has('spaces', 1));

        Auth::logout();
        $two = $this->request(['phone' => '09125556677']);
        $this->actingAs($super)->post(route('admin.spaces.reject', $two), ['admin_note' => 'ظرفیت پر است'])->assertRedirect();
        $this->assertSame('rejected', $two->fresh()->status);

        $this->actingAs($super)->post(route('admin.spaces.settings'), ['_method' => 'PUT', 'max' => 40])->assertRedirect();
        $this->assertSame(40, \App\Http\Controllers\Online\SpaceController::maxCapacity());

        $this->actingAs($super)->delete(route('admin.spaces.destroy', $space))->assertRedirect();
        $this->assertNull(OnlineSpace::find($space->id));
        $this->assertNull(User::find($ali->id));
        $this->assertNull(User::find($space->host_id));
        $this->assertSame(0, OnlineRoom::where('space_id', $space->id)->count());
        $this->assertNotNull(User::find($super->id));

        // فقط ادمینِ کل
        $this->seedRoles();
        $teacher = $this->makeUser($this->makeSchool(), Roles::TEACHER);
        $this->actingAs($teacher)->get(route('admin.spaces'))->assertForbidden();
    }
}
