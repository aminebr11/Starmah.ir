<?php

namespace Tests\Feature\Online;

use App\Models\OnlineParticipant;
use App\Models\OnlineRoom;
use App\Models\Setting;
use App\Models\XpEntry;
use App\Support\OnlineAccess;
use App\Support\Roles;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsSchool;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** «🎥 کلاسِ آنلاین»: دسترسیِ سه‌لایه، ورود، همگام‌سازی، اتصال، گفت‌وگو، نظرسنجی، امتیاز و گزارش. */
class OnlineClassTest extends TestCase
{
    use BuildsSchool, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        OnlineAccess::forget();
    }

    /** مدرسه‌ی فعال + معلمِ مجاز + یک کلاسِ زنده. */
    private function live(): array
    {
        $this->seedRoles();
        $school = $this->makeSchool();
        [$teacher, $classroom, $student] = $this->makeClass($school);
        $admin = $this->makeUser($school, Roles::SCHOOL_ADMIN);
        $super = $this->makeUser(null, Roles::SUPER_ADMIN);
        $this->actingAs($super)->put(route('admin.online.school', $school), ['enabled' => true, 'max' => 40])->assertRedirect();
        OnlineAccess::forget();
        $this->actingAs($admin)->post(route('school.online.grant'), ['user' => $teacher->id, 'field' => 'can_host', 'value' => true])->assertRedirect();

        $this->actingAs($teacher)->post(route('teacher.online.store'), ['title' => 'ریاضی آنلاین', 'classroom_id' => $classroom->id, 'duration_min' => 45])
            ->assertSessionHasNoErrors()->assertRedirect();
        $room = OnlineRoom::firstOrFail();
        $this->actingAs($teacher)->postJson(route('online.join', $room))->assertOk()->assertJsonPath('me.role', 'host');

        return [$school, $teacher, $classroom, $student, $admin, $super, $room->fresh()];
    }

    public function test_three_layer_access(): void
    {
        $this->seedRoles();
        $school = $this->makeSchool();
        [$teacher, $classroom] = $this->makeClass($school);
        $admin = $this->makeUser($school, Roles::SCHOOL_ADMIN);
        $super = $this->makeUser(null, Roles::SUPER_ADMIN);

        // مدرسه خاموش: معلم نمی‌سازد، منو نیست
        $this->actingAs($teacher)->post(route('teacher.online.store'), ['title' => 'x'])->assertForbidden();
        $this->assertFalse(OnlineAccess::menuFor($teacher));

        // ادمینِ کل روشن می‌کند؛ هنوز اجازه‌ی معلم لازم است
        $this->actingAs($super)->get(route('admin.online'))->assertOk();
        $this->actingAs($super)->put(route('admin.online.school', $school), ['enabled' => true, 'max' => 30]);
        OnlineAccess::forget();
        $this->actingAs($teacher)->post(route('teacher.online.store'), ['title' => 'x'])->assertForbidden();
        $this->actingAs($teacher)->get(route('teacher.online'))->assertOk()->assertInertia(fn ($p) => $p->where('allowed', false)->where('schoolOn', true));

        // مدیرِ مدرسه اجازه می‌دهد؛ معلمِ مدرسه‌ی دیگر را نمی‌تواند
        $this->actingAs($admin)->get(route('school.online'))->assertOk();
        $other = $this->makeClass($this->makeSchool('other'))[0];
        $this->actingAs($admin)->post(route('school.online.grant'), ['user' => $other->id, 'field' => 'can_host', 'value' => true])->assertNotFound();
        $this->actingAs($admin)->post(route('school.online.grant'), ['all' => true, 'field' => 'can_host', 'value' => true])->assertRedirect();
        $this->actingAs($teacher)->post(route('teacher.online.store'), ['title' => 'ریاضی', 'classroom_id' => $classroom->id])->assertRedirect();
        $this->assertTrue(OnlineAccess::menuFor($teacher));

        // نقش‌ها و کنترلِ دسترسیِ صفحه‌ها
        $this->actingAs($teacher)->get(route('school.online'))->assertForbidden();
        $this->actingAs($admin)->get(route('admin.online'))->assertForbidden();
        $this->assertSame(30, OnlineAccess::maxParticipants($school->id));
    }

    public function test_join_sync_signal_and_waiting_room(): void
    {
        $this->seedRoles();
        $school = $this->makeSchool();
        [$teacher, $classroom, $student] = $this->makeClass($school);
        $super = $this->makeUser(null, Roles::SUPER_ADMIN);
        $this->actingAs($super)->put(route('admin.online.school', $school), ['enabled' => true, 'max' => 40]);
        DB::table('online_hosts')->insert(['school_id' => $school->id, 'user_id' => $teacher->id, 'can_host' => true, 'supervisor' => false]);
        OnlineAccess::forget();
        $this->actingAs($teacher)->post(route('teacher.online.store'), ['title' => 'علوم', 'classroom_id' => $classroom->id]);
        $room = OnlineRoom::firstOrFail();
        $outsider = $this->makeClass($this->makeSchool('other'))[2];

        // پیش از شروع: اتاقِ انتظار
        $this->actingAs($student)->get(route('online.room', $room))->assertOk()->assertInertia(fn ($p) => $p->component('Online/Room')->where('me.role', 'student'));
        $this->actingAs($student)->postJson(route('online.join', $room))->assertOk()->assertJsonPath('waiting', true);
        $this->actingAs($outsider)->get(route('online.room', $room))->assertForbidden();

        // معلم وارد می‌شود → کلاس شروع و اعلان
        $this->actingAs($teacher)->postJson(route('online.join', $room))->assertOk();
        $this->assertSame('live', $room->fresh()->status);
        $this->assertDatabaseHas('announcement_recipients', ['user_id' => $student->id]);

        $join = $this->actingAs($student)->postJson(route('online.join', $room))->assertOk()->json();
        $this->assertSame('student', $join['me']['role']);
        $this->assertFalse($join['me']['can_speak']);
        $this->assertCount(2, $join['state']['people']);

        // دانش‌آموز فقط به معلم پیامِ اتصال می‌فرستد
        $this->actingAs($student)->postJson(route('online.signal', $room), ['to' => $teacher->id, 'kind' => 'hello'])->assertOk();
        $this->actingAs($student)->postJson(route('online.signal', $room), ['to' => $student->id + 999, 'kind' => 'offer', 'payload' => '{}'])->assertForbidden();
        $sync = $this->actingAs($teacher)->postJson(route('online.sync', $room), ['v' => 0])->assertOk()->json();
        $this->assertSame([['from' => $student->id, 'kind' => 'hello', 'payload' => null]], $sync['signals']);
        $this->assertArrayHasKey('state', $sync);
        // پیام‌ها پس از تحویل پاک می‌شوند؛ بدونِ تغییر، وضعیتِ کامل نمی‌آید
        $again = $this->actingAs($teacher)->postJson(route('online.sync', $room), ['v' => $sync['v']])->json();
        $this->assertSame([], $again['signals']);
        $this->assertArrayNotHasKey('state', $again);
        $this->actingAs($teacher)->postJson(route('online.signal', $room), ['to' => $student->id, 'kind' => 'offer', 'payload' => '{"sdp":"x","n":1}'])->assertOk();
        $this->actingAs($student)->postJson(route('online.sync', $room), ['v' => 0, 'ms' => 'ready'])->assertJsonPath('signals.0.kind', 'offer');
        $this->assertSame('ready', OnlineParticipant::where('user_id', $student->id)->value('media_state'));
    }

    public function test_chat_hand_permissions_poll_star_and_end_with_xp(): void
    {
        [$school, $teacher, $classroom, $student, $admin, , $room] = $this->live();
        $this->actingAs($student)->postJson(route('online.join', $room))->assertOk();

        // گفت‌وگو و بستنِ آن
        $this->actingAs($student)->postJson(route('online.chat', $room), ['body' => 'سلام'])->assertOk();
        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'chat', 'value' => false])->assertOk();
        $this->actingAs($student)->postJson(route('online.chat', $room), ['body' => 'باز'])->assertStatus(423);
        $this->actingAs($student)->postJson(route('online.control', $room), ['action' => 'chat', 'value' => true])->assertForbidden();

        // دست بالا → اجازه‌ی صحبت (دست پایین می‌آید)
        $this->actingAs($student)->postJson(route('online.hand', $room), ['up' => true])->assertOk();
        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'perm', 'user' => $student->id, 'perm' => 'can_speak', 'value' => true])->assertOk();
        $me = $this->actingAs($student)->postJson(route('online.sync', $room), ['v' => 0])->json('me');
        $this->assertTrue($me['can_speak']);
        $this->assertFalse($me['hand']);
        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'mute_all'])->assertOk();
        $this->assertFalse((bool) OnlineParticipant::where('user_id', $student->id)->value('can_speak'));

        // نظرسنجی با پاسخِ درست و امتیاز
        $this->actingAs($teacher)->postJson(route('online.poll', $room), ['question' => '۲+۲؟', 'options' => ['۳', '۴'], 'correct' => 1, 'xp' => 7])->assertOk();
        $poll = \App\Models\OnlinePoll::firstOrFail();
        $state = $this->actingAs($student)->postJson(route('online.sync', $room), ['v' => 0])->json('state.poll');
        $this->assertNull($state['correct']);         // پیش از پایان، پاسخ لو نمی‌رود
        $this->assertNull($state['counts']);
        $this->actingAs($student)->postJson(route('online.poll.answer', [$room, $poll]), ['choice' => 1])->assertOk();
        $this->actingAs($student)->postJson(route('online.poll.answer', [$room, $poll]), ['choice' => 0])->assertOk()->assertJsonPath('mine', 1);
        $this->actingAs($teacher)->postJson(route('online.poll.close', [$room, $poll]))->assertOk();
        $this->assertSame(7, (int) XpEntry::where('student_id', $student->id)->where('source_type', \App\Models\OnlinePoll::class)->sum('amount'));
        $this->actingAs($student)->postJson(route('online.poll.answer', [$room, $poll]), ['choice' => 1])->assertStatus(423);

        // ستاره
        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'star', 'user' => $student->id])->assertOk()->assertJsonPath('xp', 5);

        // تایمر و صحنه
        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'timer', 'value' => 120])->assertOk();
        $this->assertNotNull($room->fresh()->opt('timer_end'));

        // حضور: ۱۰ دقیقه بعد کلاس تمام می‌شود
        $this->travel(4)->minutes();
        $this->actingAs($student)->postJson(route('online.sync', $room), ['v' => 0]);
        OnlineParticipant::where('user_id', $student->id)->update(['seconds' => 700]);
        $this->travel(6)->minutes();
        $this->actingAs($admin)->post(route('online.end', $room))->assertRedirect();
        $room->refresh();
        $this->assertSame('ended', $room->status);
        $this->assertTrue($room->xp_done);
        $this->assertSame(10, (int) XpEntry::where('student_id', $student->id)->where('reason', 'like', '🎥 حضور%')->sum('amount'));

        // گزارشِ حضور: معلم و مدیر بله، دانش‌آموز نه
        $rep = $this->actingAs($teacher)->getJson(route('online.report', $room))->assertOk()->json();
        $this->assertSame(1, $rep['present']);
        $this->assertSame(1, $rep['rows'][0]['stars']);
        $this->actingAs($admin)->getJson(route('online.report', $room))->assertOk();
        $this->actingAs($student)->getJson(route('online.report', $room))->assertForbidden();
        $this->actingAs($student)->postJson(route('online.sync', $room))->assertJsonPath('status', 'ended');
    }

    public function test_kick_lock_and_capacity(): void
    {
        [$school, $teacher, $classroom, $student] = $this->live();
        $room = OnlineRoom::firstOrFail();
        $late = $this->addStudent($school, $classroom);
        $this->actingAs($student)->postJson(route('online.join', $room))->assertOk();

        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'lock', 'value' => true])->assertOk();
        $this->actingAs($late)->postJson(route('online.join', $room))->assertStatus(423)->assertJsonPath('error', 'کلاس بسته است؛ از معلم بخواه بازش کند.');
        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'lock', 'value' => false]);

        DB::table('online_schools')->where('school_id', $school->id)->update(['max_participants' => 1]);
        OnlineAccess::forget();
        $this->actingAs($late)->postJson(route('online.join', $room))->assertStatus(423)->assertJsonPath('error', 'ظرفیتِ کلاس پر است. کمی بعد دوباره امتحان کن.');

        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'kick', 'user' => $student->id])->assertOk();
        $this->actingAs($student)->postJson(route('online.sync', $room))->assertJsonPath('kicked', true);
        $this->actingAs($student)->postJson(route('online.join', $room))->assertStatus(423);
    }

    /** بیرون‌گذاشته: تلاشِ برگشت به معلم خبر داده می‌شود؛ معلم از فهرستِ «بیرون‌گذاشته‌ها» اجازه‌ی برگشت می‌دهد. */
    public function test_removed_student_can_knock_and_be_readmitted(): void
    {
        [$school, $teacher, $classroom, $student] = $this->live();
        $room = OnlineRoom::firstOrFail();
        $other = $this->addStudent($school, $classroom);
        $this->actingAs($student)->postJson(route('online.join', $room))->assertOk();
        $this->actingAs($other)->postJson(route('online.join', $room))->assertOk();
        $state = fn ($u) => $this->actingAs($u)->postJson(route('online.sync', $room), ['v' => 0])->assertOk()->json('state');
        $part = fn () => OnlineParticipant::where('room_id', $room->id)->where('user_id', $student->id)->firstOrFail();

        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'perm', 'user' => $student->id, 'perm' => 'can_speak', 'value' => true])->assertOk();
        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'kick', 'user' => $student->id])->assertOk();
        $removed = $state($teacher)['removed'];
        $this->assertSame([[$student->id, null]], array_map(fn ($r) => [$r['id'], $r['knock']], $removed));
        $this->assertNotContains($student->id, array_column($state($teacher)['people'], 'id'));
        $this->assertSame([], $state($other)['removed']);                 // بچه‌ها فهرست را نمی‌بینند

        // در می‌زند → معلم می‌بیند (و پیام به دانش‌آموز)
        $v = (int) $room->fresh()->version;
        $this->actingAs($student)->postJson(route('online.join', $room))->assertStatus(423)->assertJsonPath('kicked', true);
        $this->assertGreaterThan($v, (int) $room->fresh()->version);
        $this->assertNotNull($state($teacher)['removed'][0]['knock']);
        // در زدن‌های پشتِ سرِ هم کلاس را شلوغ نمی‌کند (هر ۱۵ ثانیه یک بار)
        $v = (int) $room->fresh()->version;
        $this->actingAs($student)->postJson(route('online.join', $room))->assertStatus(423);
        $this->assertSame($v, (int) $room->fresh()->version);
        // «پایین آوردنِ دست‌ها» و قفلِ دست، در زدن را پاک نمی‌کند
        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'lower_hands'])->assertOk();
        $this->assertNotNull($part()->hand_at);

        // فقط معلم/ناظر؛ و فقط برای بیرون‌گذاشته
        $this->actingAs($other)->postJson(route('online.control', $room), ['action' => 'readmit', 'user' => $student->id])->assertForbidden();
        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'readmit', 'user' => $other->id])->assertStatus(422);
        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'readmit', 'user' => $student->id])->assertOk();
        $this->assertSame([], $state($teacher)['removed']);
        $p = $part();
        $this->assertSame([false, null, false], [$p->kicked, $p->hand_at, $p->can_speak]);   // دسترسی‌های قبلی برنمی‌گردد

        // دوباره وارد می‌شود
        $this->actingAs($student)->postJson(route('online.join', $room))->assertOk();
        $this->assertContains($student->id, array_column($state($teacher)['people'], 'id'));
        $this->assertFalse($this->actingAs($student)->postJson(route('online.sync', $room))->json('kicked') ?? false);
    }

    public function test_board_assets_recording_and_livekit_token(): void
    {
        Storage::fake('local');
        [$school, $teacher, $classroom, $student] = $this->live();
        $room = OnlineRoom::firstOrFail();
        $this->actingAs($student)->postJson(route('online.join', $room))->assertOk();

        $ops = json_encode([['id' => 'a', 'k' => 'pen', 'p' => [1, 2, 3, 4]]]);
        $this->actingAs($teacher)->postJson(route('online.board.save', $room), ['page' => 0, 'bg' => 'lines', 'ops' => $ops])->assertOk()->assertJsonPath('version', 1);
        $this->actingAs($student)->postJson(route('online.board.save', $room), ['page' => 0, 'ops' => '[]'])->assertForbidden();
        $this->actingAs($student)->getJson(route('online.board', $room) . '?page=0')->assertOk()->assertJsonPath('bg', 'lines')->assertJsonPath('ops.0.k', 'pen');

        $up = $this->actingAs($teacher)->post(route('online.asset.upload', $room), ['file' => UploadedFile::fake()->image('slide.png', 800, 450)])->assertOk()->json('url');
        $this->actingAs($student)->get($up)->assertOk();

        $this->actingAs($teacher)->post(route('online.record', $room), ['seq' => 0, 'chunk' => UploadedFile::fake()->createWithContent('a.webm', 'AAAA')])->assertOk()->assertJsonPath('size', 4);
        $this->actingAs($teacher)->post(route('online.record', $room), ['seq' => 1, 'chunk' => UploadedFile::fake()->createWithContent('b.webm', 'BB')])->assertOk()->assertJsonPath('size', 6);
        $this->actingAs($student)->post(route('online.record', $room), ['seq' => 2, 'chunk' => UploadedFile::fake()->createWithContent('c.webm', 'C')])->assertForbidden();
        $this->actingAs($student)->get(route('online.recording', $room))->assertOk();

        // بدونِ تنظیم: توکن نیست
        $this->actingAs($student)->getJson(route('online.token', $room))->assertNotFound();
        Setting::put('online_media', 'livekit');
        Setting::put('online_livekit_url', 'wss://live.example.ir');
        Setting::put('online_livekit_key', 'APIkey');
        Setting::put('online_livekit_secret', \Illuminate\Support\Facades\Crypt::encryptString('s3cret'));
        $t = $this->actingAs($student)->getJson(route('online.token', $room))->assertOk()->json();
        [$h, $b, $sig] = explode('.', $t['token']);
        $this->assertSame(rtrim(strtr(base64_encode(hash_hmac('sha256', "$h.$b", 's3cret', true)), '+/', '-_'), '='), $sig);
        $claims = json_decode(base64_decode(strtr($b, '-_', '+/')), true);
        $this->assertSame((string) $student->id, $claims['sub']);
        $this->assertSame('starmah-' . $school->id . '-' . $room->id, $claims['video']['room']);
        $this->assertFalse($claims['video']['roomAdmin']);
        $this->assertSame('livekit', OnlineAccess::media());
    }

    public function test_student_list_and_live_banner(): void
    {
        [$school, $teacher, $classroom, $student] = $this->live();
        $this->actingAs($student)->get(route('online.list'))->assertOk()
            ->assertInertia(fn ($p) => $p->where('on', true)->where('rooms.0.status', 'live'));
        $this->actingAs($student)->get(route('online.list'))->assertInertia(fn ($p) => $p->where('onlineClass', true)
            ->where('onlineNow.title', 'ریاضی آنلاین'));
    }

    public function test_student_board_fallback_undo_conflict_and_kid_board_view(): void
    {
        [$school, $teacher, $classroom, $student] = $this->live();
        $room = OnlineRoom::firstOrFail();
        $this->actingAs($student)->postJson(route('online.join', $room))->assertOk();

        $op = ['id' => 'st-1', 'k' => 'pen', 'p' => [10, 10, 20, 20], 'c' => '#000', 'w' => 4];
        // بدونِ اجازه نمی‌تواند بنویسد
        $this->actingAs($student)->postJson(route('online.board.op', $room), ['page' => 0, 'kind' => 'op', 'op' => $op])->assertForbidden();

        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'perm', 'user' => $student->id, 'perm' => 'can_draw', 'value' => true])->assertOk();
        $v1 = $this->actingAs($student)->postJson(route('online.board.op', $room), ['page' => 0, 'kind' => 'op', 'op' => $op])->assertOk()->json('version');
        // دوباره‌فرستادنِ همان خط چیزی را دو بار ثبت نمی‌کند
        $this->actingAs($student)->postJson(route('online.board.op', $room), ['page' => 0, 'kind' => 'op', 'op' => $op])->assertOk();
        $ops = $this->actingAs($teacher)->getJson(route('online.board', $room) . '?page=0')->assertOk()->json('ops');
        $this->assertCount(1, $ops);
        $this->assertSame($student->id, $ops[0]['by']);

        // معلم با نسخه‌ی قدیمی ذخیره می‌کند: باید ۴۰۹ بگیرد و کار بچه پاک نشود
        $this->actingAs($teacher)->postJson(route('online.board.save', $room), ['page' => 0, 'ops' => '[]', 'base' => 0])
            ->assertStatus(409)->assertJsonPath('conflict', true);
        $this->assertCount(1, $this->actingAs($teacher)->getJson(route('online.board', $room) . '?page=0')->json('ops'));
        // با نسخه‌ی درست ذخیره می‌شود و نسخه بالا می‌رود
        $this->actingAs($teacher)->postJson(route('online.board.save', $room), ['page' => 0, 'ops' => json_encode($ops), 'base' => $v1])->assertOk();

        // دانش‌آموز فقط خط خودش را پاک می‌کند
        $this->actingAs($student)->postJson(route('online.board.op', $room), ['page' => 0, 'kind' => 'undo', 'id' => 'st-1'])->assertOk();
        $this->assertCount(0, $this->actingAs($teacher)->getJson(route('online.board', $room) . '?page=0')->json('ops'));

        // نمای بچه‌ها: فقط تخته
        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'kidview', 'value' => 'board'])->assertOk();
        $this->actingAs($student)->postJson(route('online.sync', $room), ['v' => 0])->assertJsonPath('state.settings.kid_view', 'board');
        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'kidview', 'value' => 'normal'])->assertOk();
        $this->actingAs($student)->postJson(route('online.sync', $room), ['v' => 0])->assertJsonPath('state.settings.kid_view', 'normal');
    }

    public function test_layouts_and_live_media_flags(): void
    {
        [$school, $teacher, $classroom, $student] = $this->live();
        $room = OnlineRoom::firstOrFail();
        $this->actingAs($student)->postJson(route('online.join', $room))->assertOk();

        $cases = ['board_cam' => ['board', 'normal'], 'board' => ['board', 'board'], 'cam' => ['cam', 'normal'], 'screen' => ['screen', 'normal']];
        foreach ($cases as $layout => [$stage, $kid]) {
            $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'layout', 'value' => $layout])->assertOk();
            $this->actingAs($student)->postJson(route('online.sync', $room), ['v' => 0])
                ->assertJsonPath('state.settings.stage', $stage)->assertJsonPath('state.settings.kid_view', $kid);
        }
        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'layout', 'value' => 'nope'])->assertStatus(422);
        $this->actingAs($student)->postJson(route('online.control', $room), ['action' => 'layout', 'value' => 'board'])->assertForbidden();

        // معلم دوربین را روشن و بعد خاموش می‌کند: وضعیت به بچه‌ها می‌رسد (تصویرِ مانده پنهان می‌شود)
        $this->actingAs($teacher)->postJson(route('online.sync', $room), ['v' => 0, 'ms' => 'ready+mic+cam'])->assertOk();
        $row = collect($this->actingAs($student)->postJson(route('online.sync', $room), ['v' => 0])->json('state.people'))->firstWhere('id', $teacher->id);
        $this->assertSame('ready+mic+cam', $row['ms']);
        $this->actingAs($teacher)->postJson(route('online.sync', $room), ['v' => 0, 'ms' => 'ready+mic'])->assertOk();
        $row = collect($this->actingAs($student)->postJson(route('online.sync', $room), ['v' => 0])->json('state.people'))->firstWhere('id', $teacher->id);
        $this->assertStringNotContainsString('+cam', $row['ms']);
    }

    public function test_powerpoint_conversion_through_converter_service(): void
    {
        [$school, $teacher, $classroom, $student, $admin, $super, $room] = $this->live();
        $pptx = UploadedFile::fake()->createWithContent('درس.pptx', 'PK-fake-pptx');

        // راه‌اندازی نشده: پیامِ روشن با راهنمای PDF
        $this->actingAs($teacher)->post(route('online.convert', $room), ['file' => $pptx], ['Accept' => 'application/json'])
            ->assertStatus(503)->assertJsonFragment(['message' => 'تبدیلِ پاورپوینت هنوز راه‌اندازی نشده است. در پاورپوینت از «File ← Save As ← PDF» فایل را PDF کنید و همان را بفرستید.']);

        $this->actingAs($super)->put(route('admin.online.settings'), ['media' => 'builtin', 'budget' => 3000, 'default_max' => 40, 'recording' => true, 'ice' => '',
            'convert_url' => 'http://10.0.0.5:7890/', 'convert_token' => 'secret-token'])->assertRedirect();
        $this->assertSame('http://10.0.0.5:7890', OnlineAccess::converter()['url']);
        $this->assertSame('secret-token', OnlineAccess::converter()['token']);
        $this->assertNotSame('secret-token', Setting::get('online_convert_token'));   // رمز ذخیره‌شده رمزنگاری شده است

        $health = 200;
        Http::fake([
            '10.0.0.5:7890/health' => function () use (&$health) { return Http::response(['ok' => $health === 200], $health); },
            '10.0.0.5:7890/convert*' => Http::response('%PDF-1.7 fake', 200, ['Content-Type' => 'application/pdf']),
        ]);
        $this->actingAs($super)->postJson(route('admin.online.test-convert'))->assertOk()->assertJsonPath('ok', true);

        $res = $this->actingAs($teacher)->post(route('online.convert', $room), ['file' => $pptx], ['Accept' => 'application/json'])->assertOk();
        $this->assertSame('application/pdf', $res->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', $res->getContent());
        Http::assertSent(fn ($r) => str_contains($r->url(), '/convert?ext=pptx') && $r->header('X-Token')[0] === 'secret-token');

        // فقط معلمِ کلاس؛ و فقط نوع‌های مجاز
        $this->actingAs($student)->postJson(route('online.join', $room))->assertOk();
        $this->actingAs($student)->post(route('online.convert', $room), ['file' => $pptx], ['Accept' => 'application/json'])->assertForbidden();
        $exe = UploadedFile::fake()->createWithContent('x.exe', 'MZ');
        $this->actingAs($teacher)->post(route('online.convert', $room), ['file' => $exe], ['Accept' => 'application/json'])->assertStatus(422);

        // رمزِ اشتباه
        $health = 401;
        $this->actingAs($super)->postJson(route('admin.online.test-convert'))->assertJsonPath('ok', false);
    }

    public function test_connection_check_page_reports_livekit_problems(): void
    {
        [$school, $teacher, $classroom, $student, $admin, $super] = $this->live();
        $this->actingAs($student)->get(route('online.check'))->assertOk()
            ->assertInertia(fn ($p) => $p->component('Online/Check')->where('mode', 'builtin'));
        $this->actingAs($student)->postJson(route('online.check.server'))->assertOk()->assertJsonPath('ok', false)->assertJsonPath('step', 'config');

        Setting::put('online_media', 'livekit');
        Setting::put('online_livekit_url', 'wss://live.example.ir');
        Setting::put('online_livekit_key', 'APIkey');
        Setting::put('online_livekit_secret', \Illuminate\Support\Facades\Crypt::encryptString('s3cret'));
        OnlineAccess::forget();

        $valid = true;
        Http::fake([
            'live.example.ir/rtc/validate*' => function () use (&$valid) { return $valid ? Http::response('success') : Http::response('invalid token: eyJabc.def.ghi', 401); },
            'live.example.ir/*' => Http::response('OK'),
        ]);
        $r = $this->actingAs($student)->postJson(route('online.check.server'))->assertOk()->assertJsonPath('ok', true)->assertJsonPath('http', 'https://live.example.ir')->json();
        $this->assertStringContainsString('.', $r['token']);
        $this->actingAs($student)->get(route('online.check'))->assertInertia(fn ($p) => $p->where('mode', 'livekit')->where('url', 'wss://live.example.ir'));

        $valid = false;
        $bad = $this->actingAs($student)->postJson(route('online.check.server'))->assertJsonPath('ok', false)->assertJsonPath('step', 'keys')->json('message');
        $this->assertStringNotContainsString('eyJabc', $bad);   // توکن در پیام نمی‌آید
    }

    public function test_each_recording_is_kept_listed_and_shared_with_students(): void
    {
        Storage::fake('local');
        [$school, $teacher, $classroom, $student, $admin, $super, $room] = $this->live();
        $chunk = fn () => UploadedFile::fake()->createWithContent('part.webm', str_repeat('x', 2048));

        // ضبطِ اول: دو تکه در یک فایل
        $rec1 = $this->actingAs($teacher)->post(route('online.record', $room), ['seq' => 0, 'chunk' => $chunk()], ['Accept' => 'application/json'])->assertOk()->json('rec');
        $this->actingAs($teacher)->post(route('online.record', $room), ['seq' => 1, 'rec' => $rec1, 'chunk' => $chunk()], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('size', 4096);
        $this->actingAs($teacher)->postJson(route('online.record.finish', $room), ['duration_ms' => 61000, 'rec' => $rec1])->assertOk();
        // ضبطِ دوم در همان کلاس: فایلِ جدا (اولی پاک نمی‌شود)
        $rec2 = $this->actingAs($teacher)->post(route('online.record', $room), ['seq' => 0, 'chunk' => $chunk()], ['Accept' => 'application/json'])->assertOk()->json('rec');
        $this->assertNotSame($rec1, $rec2);
        $recs = \App\Models\OnlineRecording::orderBy('id')->get();
        $this->assertCount(2, $recs);
        $this->assertSame(4096, (int) $recs[0]->size);
        $this->assertSame(61000, (int) $recs[0]->duration_ms);
        Storage::disk('local')->assertExists($recs[0]->path);
        Storage::disk('local')->assertExists($recs[1]->path);

        // دانش‌آموز نمی‌تواند ضبط کند
        $this->actingAs($student)->postJson(route('online.join', $room))->assertOk();
        $this->actingAs($student)->post(route('online.record', $room), ['seq' => 0, 'chunk' => $chunk()], ['Accept' => 'application/json'])->assertForbidden();

        // فهرستِ معلم و بچه‌ها
        $this->actingAs($teacher)->get(route('teacher.online'))->assertInertia(fn ($p) => $p->has('recordings', 2)->where('recordings.0.minutes', null)->where('recordings.1.minutes', 1));
        $this->actingAs($student)->get(route('online.list'))->assertInertia(fn ($p) => $p->has('recordings', 2));
        $this->actingAs($student)->get(route('online.recording', [$room, 'rec' => $rec1]))->assertOk();

        // معلم «برای بچه‌ها» را خاموش می‌کند
        $this->actingAs($teacher)->post(route('online.recording.share', $room), ['shared' => false])->assertRedirect();
        $this->actingAs($student)->get(route('online.list'))->assertInertia(fn ($p) => $p->has('recordings', 0));
        $this->actingAs($student)->get(route('online.recording', [$room, 'rec' => $rec1]))->assertNotFound();

        // حذفِ فقط یکی
        $path1 = $recs[0]->path;
        $this->actingAs($teacher)->post(route('online.recording.share', $room), ['delete' => true, 'rec' => $rec1])->assertRedirect();
        Storage::disk('local')->assertMissing($path1);
        $this->assertSame([$rec2], \App\Models\OnlineRecording::pluck('id')->all());
        $this->assertSame($recs[1]->path, $room->fresh()->recording_path);
    }

    public function test_textbook_upload_open_notes_progress_and_access(): void
    {
        Storage::fake('local');
        [$school, $teacher, $classroom, $student, $admin, $super, $room] = $this->live();
        $this->actingAs($student)->postJson(route('online.join', $room))->assertOk();
        $pdf = "%PDF-1.4\n" . str_repeat('x', 5000);

        // بارگذاریِ دوتکه‌ای
        $this->actingAs($teacher)->post(route('online.books.upload', $room), ['upload' => 'abc12345', 'seq' => 0, 'total' => 2, 'title' => 'ریاضیِ سوم',
            'chunk' => UploadedFile::fake()->createWithContent('a.bin', substr($pdf, 0, 3000))], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('done', false);
        $book = $this->actingAs($teacher)->post(route('online.books.upload', $room), ['upload' => 'abc12345', 'seq' => 1, 'total' => 2, 'title' => 'ریاضیِ سوم',
            'chunk' => UploadedFile::fake()->createWithContent('b.bin', substr($pdf, 3000))], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('done', true)->json('book');
        $model = \App\Models\OnlineBook::findOrFail($book['id']);
        $this->assertSame(strlen($pdf), (int) $model->size);
        Storage::disk('local')->assertExists($model->path);
        // فایلِ غیرِ PDF رد می‌شود؛ دانش‌آموز نمی‌تواند کتاب بگذارد
        $this->actingAs($teacher)->post(route('online.books.upload', $room), ['upload' => 'zzz12345', 'seq' => 0, 'total' => 1, 'title' => 'x',
            'chunk' => UploadedFile::fake()->createWithContent('x.bin', 'hello')], ['Accept' => 'application/json'])->assertStatus(422);
        $this->actingAs($student)->getJson(route('online.books', $room))->assertForbidden();
        $this->actingAs($student)->get(route('online.book.file', [$room, $model]))->assertForbidden();

        // باز کردن (۱۰ صفحه) → صفحه‌ی ۱ = صفحه‌ی ۱۰۰۰ تخته
        $this->actingAs($teacher)->postJson(route('online.book.open', [$room, $model]), ['pages' => 10])->assertOk()->assertJsonPath('board', 1000);
        $this->actingAs($student)->postJson(route('online.sync', $room), ['v' => 0])->assertJsonPath('state.settings.page', 1000)
            ->assertJsonPath('state.settings.book.pages', 10);
        // تصویرِ صفحه که مرورگرِ معلم ساخته
        $this->actingAs($teacher)->post(route('online.book.image', [$room, $model]), ['page' => 1, 'file' => UploadedFile::fake()->image('p1.jpg', 50, 70)], ['Accept' => 'application/json'])->assertOk();
        $bg = $this->actingAs($student)->getJson(route('online.board', $room) . '?page=1000')->assertOk()->json('bg');
        $this->assertStringContainsString('/book-img/' . $model->id . '/1', $bg);
        $this->actingAs($student)->get(parse_url($bg, PHP_URL_PATH))->assertOk();

        // نوشته روی صفحه‌ی ۳ کتاب و رفتن به آن
        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'page', 'value' => 1002])->assertOk();
        $this->actingAs($teacher)->postJson(route('online.board.save', $room), ['page' => 1002, 'ops' => json_encode([['id' => 'n1', 'k' => 'pen', 'p' => [1, 2, 3, 4]]])])->assertOk();
        $this->assertSame(3, $model->fresh()->pageFor($classroom->id));
        // صفحه‌ی بیرون از کتاب
        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'page', 'value' => 1010])->assertStatus(422);

        // بستن → تخته؛ تصویرِ کتاب دیگر برای بچه‌ها در دسترس نیست
        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'book_close'])->assertOk();
        $this->actingAs($student)->postJson(route('online.sync', $room), ['v' => 0])->assertJsonPath('state.settings.page', 0)->assertJsonPath('state.settings.book', null);
        $this->actingAs($student)->get(parse_url($bg, PHP_URL_PATH))->assertNotFound();

        // دوباره باز کردن: از صفحه‌ی ۳ با همان نوشته
        $this->actingAs($teacher)->postJson(route('online.book.open', [$room, $model]))->assertOk()->assertJsonPath('page', 3);
        $this->assertSame('n1', $this->actingAs($student)->getJson(route('online.board', $room) . '?page=1002')->json('ops.0.id'));
        $this->actingAs($teacher)->getJson(route('online.books', $room))->assertJsonPath('books.0.page', 3)->assertJsonPath('books.0.notes', 1);

        // حذف
        $this->actingAs($teacher)->deleteJson(route('online.book.destroy', [$room, $model]))->assertOk();
        $this->assertNull(\App\Models\OnlineBook::find($model->id));
        Storage::disk('local')->assertMissing($model->path);
        $this->actingAs($student)->postJson(route('online.sync', $room), ['v' => 0])->assertJsonPath('state.settings.book', null);
    }

    public function test_poll_results_delete_reactions_playing_and_long_timer(): void
    {
        [$school, $teacher, $classroom, $student, $admin, $super, $room] = $this->live();
        $this->actingAs($student)->postJson(route('online.join', $room))->assertOk();

        // سؤال: دانش‌آموز نادرست می‌زند؛ معلم پس از پایان فهرستِ کامل را می‌بیند
        $this->actingAs($teacher)->postJson(route('online.poll', $room), ['question' => '۷×۸؟', 'options' => ['۵۶', '۵۴'], 'correct' => 0, 'xp' => 5])->assertOk();
        $pollId = \App\Models\OnlinePoll::latest('id')->value('id');
        $this->actingAs($student)->postJson(route('online.poll.answer', [$room, $pollId]), ['choice' => 1])->assertOk();
        $this->actingAs($teacher)->postJson(route('online.sync', $room), ['v' => 0])->assertJsonPath('state.poll.who', null);   // هنوز باز است
        $this->actingAs($teacher)->postJson(route('online.poll.close', [$room, $pollId]))->assertOk();
        $who = $this->actingAs($teacher)->postJson(route('online.sync', $room), ['v' => 0])->json('state.poll.who');
        $this->assertSame([['id' => $student->id, 'name' => $student->name, 'choice' => 1, 'ok' => false]], $who);
        // دانش‌آموز فهرستِ بقیه را نمی‌گیرد
        $this->actingAs($student)->postJson(route('online.sync', $room), ['v' => 0])->assertJsonPath('state.poll.who', null);
        // پاک کردن: دیگر نشان داده نمی‌شود (و سؤالِ قبلی هم برنمی‌گردد)
        $this->actingAs($student)->deleteJson(route('online.poll.destroy', [$room, $pollId]))->assertForbidden();
        $this->actingAs($teacher)->deleteJson(route('online.poll.destroy', [$room, $pollId]))->assertOk();
        $this->actingAs($student)->postJson(route('online.sync', $room), ['v' => 0])->assertJsonPath('state.poll', null);

        // شکلک‌ها، «در حالِ پخش» و تایمرِ طولانی
        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'reactions', 'value' => false])->assertOk();
        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'playing', 'value' => ['name' => 'سرود ملی', 'kind' => 'audio']])->assertOk();
        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'timer', 'value' => 2 * 3600])->assertOk();
        $st = $this->actingAs($student)->postJson(route('online.sync', $room), ['v' => 0])->json('state.settings');
        $this->assertFalse($st['reactions']);
        $this->assertSame(['name' => 'سرود ملی', 'kind' => 'audio'], $st['playing']);
        $this->assertGreaterThan(now()->addMinutes(110)->getTimestampMs(), $st['timer_end']);
        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'playing', 'value' => null])->assertOk();
        $this->actingAs($student)->postJson(route('online.sync', $room), ['v' => 0])->assertJsonPath('state.settings.playing', null);
        $this->actingAs($student)->postJson(route('online.control', $room), ['action' => 'reactions', 'value' => true])->assertForbidden();
    }

    public function test_supervisor_only_sees_and_controls_assigned_classes(): void
    {
        [$school, $teacher, $classA, $student, $admin, $super, $roomA] = $this->live();
        // کلاسِ دوم در همان مدرسه، با کلاسِ آنلاینِ زنده‌ی خودش
        [$t2, $classB] = $this->makeClass($school);
        $this->actingAs($admin)->post(route('school.online.grant'), ['user' => $t2->id, 'field' => 'can_host', 'value' => true]);
        $this->actingAs($t2)->post(route('teacher.online.store'), ['title' => 'علوم', 'classroom_id' => $classB->id]);
        $roomB = OnlineRoom::where('classroom_id', $classB->id)->firstOrFail();
        $this->actingAs($t2)->postJson(route('online.join', $roomB))->assertOk();
        $foreign = $this->makeClass($this->makeSchool('other-school'))[1];

        // مدیر «فقط ناظر» می‌سازد: کلاس لازم ندارد، ولی دستِ‌کم یک کلاسِ نظارت لازم است
        $this->actingAs($admin)->post(route('school.teachers.store'), ['kind' => 'supervisor', 'name' => 'ناظر', 'phone' => '09125550000'])
            ->assertSessionHasErrors('supervise');
        $this->actingAs($admin)->post(route('school.teachers.store'), ['kind' => 'supervisor', 'name' => 'ناظر', 'phone' => '09125550000',
            'supervise' => [$classA->id, $foreign->id]])->assertSessionHasNoErrors()->assertRedirect();
        $nazem = \App\Models\User::where('phone', '09125550000')->firstOrFail();
        $nazem->forceFill(['must_change_password' => false])->save();   // اولین ورود: تغییرِ رمز (این‌جا لازم نیست)
        $this->assertTrue($nazem->hasRole(Roles::TEACHER));
        $this->assertSame(0, \App\Models\Classroom::where('teacher_id', $nazem->id)->count());
        $this->assertSame([$classA->id], \App\Support\ClassSupervision::classroomIds($nazem));   // کلاسِ مدرسه‌ی دیگر پذیرفته نشد

        // صفحه‌ی نظارت: فقط کلاسِ A و کلاسِ آنلاینِ A
        $this->actingAs($nazem)->get(route('teacher.supervise'))->assertOk()->assertInertia(fn ($p) => $p->component('Online/Supervise')
            ->has('classes', 1)->where('classes.0.id', $classA->id)->where('classes.0.students', 1)
            ->has('rooms', 1)->where('rooms.0.id', $roomA->id)->where('onlineSup', true));
        $this->actingAs($nazem)->get(route('online.supervise'))->assertRedirect(route('teacher.supervise'));
        $this->actingAs($nazem)->get(route('teacher.online'))->assertInertia(fn ($p) => $p->where('supervisor', true)->where('allowed', false));
        $this->actingAs($nazem)->get(route('teacher.dashboard'))->assertInertia(fn ($p) => $p->where('supervises', 1));

        // کلاسِ A: ورود به‌عنوانِ ناظر و ابزارهای مدیر؛ کلاسِ B: راهی ندارد
        $this->actingAs($nazem)->postJson(route('online.join', $roomA))->assertOk()->assertJsonPath('me.role', 'observer');
        $this->actingAs($nazem)->postJson(route('online.control', $roomA), ['action' => 'mute_all'])->assertOk();
        $this->actingAs($nazem)->getJson(route('online.report', $roomA))->assertOk();
        $this->actingAs($nazem)->getJson(route('online.books', $roomA))->assertForbidden();
        $this->assertNull(OnlineAccess::roleIn($nazem, $roomB));
        $this->actingAs($nazem)->get(route('online.room', $roomB))->assertForbidden();
        $this->actingAs($nazem)->getJson(route('online.report', $roomB))->assertForbidden();
        $this->actingAs($nazem)->post(route('online.end', $roomB))->assertForbidden();

        // حضور و غیاب: کلاسِ A را دارد، B را نه
        $this->actingAs($nazem)->get(route('teacher.attendance', ['classroom_id' => $classA->id]))->assertOk()
            ->assertInertia(fn ($p) => $p->has('classrooms', 1)->where('classroom.id', $classA->id));
        $this->actingAs($nazem)->get(route('teacher.attendance.report', ['classroom_id' => $classB->id]))->assertOk()
            ->assertInertia(fn ($p) => $p->has('classrooms', 1));

        // ناظر معلم یا ناظر نمی‌سازد
        $this->actingAs($nazem)->post(route('school.teachers.store'), ['name' => 'x', 'phone' => '09120000999', 'class_name' => 'y', 'grade' => 'چهارم'])->assertForbidden();
        $this->actingAs($nazem)->put(route('school.teachers.supervise', $t2), ['classes' => [$classA->id]])->assertForbidden();

        // مدیر کلاسِ B را هم می‌سپارد، بعد نظارت را برمی‌دارد
        $this->actingAs($admin)->put(route('school.teachers.supervise', $nazem), ['classes' => [$classA->id, $classB->id]])->assertRedirect();
        \App\Support\ClassSupervision::forget();
        $this->assertSame('observer', OnlineAccess::roleIn($nazem, $roomB));
        $this->actingAs($admin)->get(route('school.teachers'))->assertInertia(fn ($p) => $p->where('teachers', fn ($t) => collect($t)->firstWhere('id', $nazem->id)['supervises'] === [$classA->id, $classB->id] || collect($t)->firstWhere('id', $nazem->id)['supervises'] === [$classB->id, $classA->id]));
        $this->actingAs($nazem)->post(route('online.end', $roomA))->assertRedirect();
        $this->assertSame('ended', $roomA->fresh()->status);

        $this->actingAs($admin)->put(route('school.teachers.supervise', $nazem), ['classes' => []])->assertRedirect();
        \App\Support\ClassSupervision::forget();
        $this->actingAs($nazem)->get(route('teacher.supervise'))->assertForbidden();
        $this->assertNull(OnlineAccess::roleIn($nazem, $roomB));
        // مدیرِ مدرسه‌ی دیگر نمی‌تواند ناظرِ این مدرسه را تغییر دهد
        $otherAdmin = $this->makeUser(\App\Models\School::where('slug', 'other-school')->first(), Roles::SCHOOL_ADMIN);
        $this->actingAs($otherAdmin)->put(route('school.teachers.supervise', $nazem), ['classes' => [$foreign->id]])->assertNotFound();
    }

    /** دستِ بالا → دسترسی در همان‌جا (دست بالا می‌ماند)، پایین آوردنِ دستِ یک نفر، قطعِ همه با یک لمس، زمانِ ورود در فهرست. */
    public function test_hand_grants_keep_hand_single_lower_and_revoke_all(): void
    {
        [, $teacher, $classroom, $student, , , $room] = $this->live();
        $other = $this->makeUser($teacher->school, Roles::STUDENT);
        DB::table('classroom_student')->insert(['classroom_id' => $classroom->id, 'student_id' => $other->id]);
        $this->actingAs($student)->postJson(route('online.join', $room))->assertOk();
        $this->actingAs($other)->postJson(route('online.join', $room))->assertOk();
        $this->actingAs($student)->postJson(route('online.hand', $room), ['up' => true])->assertOk();
        $this->actingAs($other)->postJson(route('online.hand', $room), ['up' => true])->assertOk();
        $ctl = fn (array $d) => $this->actingAs($teacher)->postJson(route('online.control', $room), $d);
        $part = fn ($u) => OnlineParticipant::where('room_id', $room->id)->where('user_id', $u->id)->firstOrFail();

        // از روی کارتِ «دستِ بالا»: صحبت + دوربین + تخته، دست هنوز بالاست
        foreach (['can_speak', 'can_video', 'can_draw'] as $perm) {
            $ctl(['action' => 'perm', 'user' => $student->id, 'perm' => $perm, 'value' => true, 'keep_hand' => true])->assertOk();
        }
        $p = $part($student);
        $this->assertTrue($p->can_speak && $p->can_video && $p->can_draw);
        $this->assertNotNull($p->hand_at);
        // «رسیدگی شد»: فقط دستِ همین یک نفر پایین می‌آید
        $ctl(['action' => 'lower_hands', 'user' => $student->id])->assertOk();
        $this->assertNull($part($student)->hand_at);
        $this->assertNotNull($part($other)->hand_at);
        // اجازه‌ی صحبتِ معمولی (از فهرست) مثلِ قبل دست را پایین می‌آورد
        $ctl(['action' => 'perm', 'user' => $other->id, 'perm' => 'can_speak', 'value' => true])->assertOk();
        $this->assertNull($part($other)->hand_at);

        // فهرست: زمانِ ورود و وضعیتِ «میکِ همه باز»
        $state = $this->actingAs($teacher)->postJson(route('online.sync', $room), ['v' => 0])->assertOk()->json('state');
        $this->assertFalse($state['settings']['open_mics']);
        $this->assertIsInt(collect($state['people'])->firstWhere('id', $student->id)['joined']);

        // قطعِ همه‌ی دسترسی‌های یک نفر
        $ctl(['action' => 'perm', 'user' => $student->id, 'perm' => 'all', 'value' => false])->assertOk();
        $p = $part($student);
        $this->assertFalse($p->can_speak || $p->can_video || $p->can_draw);
        $this->assertTrue($part($other)->can_speak);
        // قطعِ دسترسیِ همه
        $ctl(['action' => 'perm', 'user' => $student->id, 'perm' => 'can_draw', 'value' => true])->assertOk();
        $ctl(['action' => 'revoke_all'])->assertOk();
        $this->assertSame(0, OnlineParticipant::where('room_id', $room->id)->where('role', 'student')
            ->where(fn ($q) => $q->where('can_speak', true)->orWhere('can_video', true)->orWhere('can_draw', true))->count());
        // دانش‌آموز نمی‌تواند به کسی دسترسی بدهد
        $this->actingAs($student)->postJson(route('online.control', $room), ['action' => 'revoke_all'])->assertForbidden();
        $this->actingAs($student)->postJson(route('online.control', $room), ['action' => 'perm', 'user' => $student->id, 'perm' => 'all', 'value' => true])->assertForbidden();
    }

    /** جلسه‌ی تازه‌ی همان کلاس با اجازه‌های جلسه‌ی قبل شروع نمی‌شود (میکروفونِ بچه‌ها بسته). */
    /** «✋ دست بالا» را معلم قفل می‌کند: بالا بردن ۴۲۳، پایین آوردن آزاد، دست‌های بالا پایین می‌آیند. */
    public function test_teacher_can_lock_hand_raising(): void
    {
        [, $teacher, $classroom, $student, , , $room] = $this->live();
        $other = $this->makeUser($teacher->school, Roles::STUDENT);
        DB::table('classroom_student')->insert(['classroom_id' => $classroom->id, 'student_id' => $other->id]);
        $this->actingAs($student)->postJson(route('online.join', $room))->assertOk();
        $this->actingAs($other)->postJson(route('online.join', $room))->assertOk();
        $part = fn ($u) => OnlineParticipant::where('room_id', $room->id)->where('user_id', $u->id)->firstOrFail();
        $state = fn ($u) => $this->actingAs($u)->postJson(route('online.sync', $room), ['v' => 0])->assertOk()->json('state');

        $this->assertTrue($state($student)['settings']['hands']);
        $this->actingAs($student)->postJson(route('online.hand', $room), ['up' => true])->assertOk();
        $this->assertNotNull($part($student)->hand_at);

        // دانش‌آموز نمی‌تواند قفل کند
        $this->actingAs($student)->postJson(route('online.control', $room), ['action' => 'hands', 'value' => false])->assertForbidden();
        // معلم قفل می‌کند → دستِ بالا پایین می‌آید و دیگر بالا نمی‌رود
        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'hands', 'value' => false])->assertOk();
        $this->assertNull($part($student)->hand_at);
        $this->assertFalse($state($other)['settings']['hands']);
        $this->actingAs($other)->postJson(route('online.hand', $room), ['up' => true])->assertStatus(423);
        $this->assertNull($part($other)->hand_at);
        $this->actingAs($other)->postJson(route('online.hand', $room), ['up' => false])->assertOk();
        $this->assertNull(collect($state($teacher)['people'])->firstWhere('id', $other->id)['hand']);

        // باز کردن
        $this->actingAs($teacher)->postJson(route('online.control', $room), ['action' => 'hands', 'value' => true])->assertOk();
        $this->assertTrue($state($student)['settings']['hands']);
        $this->actingAs($other)->postJson(route('online.hand', $room), ['up' => true])->assertOk();
        $this->assertNotNull(collect($state($teacher)['people'])->firstWhere('id', $other->id)['hand']);
    }

    /** کلاسِ ۵۰ نفره: وضعیتِ مشترک یک بار ساخته می‌شود، ولی پیام‌ها و پاسخِ هر نفر مالِ خودش است. */
    public function test_activity_report_counts_mic_cam_talk_chat_hands_and_nudge_with_penalty(): void
    {
        [$school, $teacher, $classroom, $student, $admin, , $room] = $this->live();
        $other = $this->addStudent($school, $classroom);
        $absent = $this->addStudent($school, $classroom);
        $this->actingAs($student)->postJson(route('online.join', $room))->assertOk();
        $this->actingAs($other)->postJson(route('online.join', $room))->assertOk();
        $ctl = fn (array $d) => $this->actingAs($teacher)->postJson(route('online.control', $room), $d)->assertOk();
        $ctl(['action' => 'perm', 'user' => $student->id, 'perm' => 'can_speak', 'value' => true]);
        $part = fn ($u) => OnlineParticipant::where('room_id', $room->id)->where('user_id', $u->id)->firstOrFail();

        // میکروفون فقط با اجازه شمرده می‌شود؛ دوربین بی‌اجازه هم نه
        $sync = fn ($u, array $in = []) => $this->actingAs($u)->postJson(route('online.sync', $room), $in + ['v' => 0]);
        $sync($student, ['ms' => 'ready+mic+cam'])->assertOk();
        $sync($other, ['ms' => 'ready+mic+cam'])->assertOk();
        for ($i = 0; $i < 3; $i++) {
            $this->travel(25)->seconds();
            $sync($student)->assertOk();
            $sync($other)->assertOk();
        }
        $this->assertSame([75, 0], [$part($student)->mic_seconds, $part($student)->cam_seconds]);
        $this->assertSame([0, 0], [$part($other)->mic_seconds, $part($other)->cam_seconds]);

        // زمانِ صحبت فقط از صفحه‌ی معلم، محدود به ۳۰ ثانیه در هر دور
        $sync($teacher, ['tk' => [$student->id => 12]])->assertOk();
        $sync($student, ['tk' => [$student->id => 30]])->assertOk();          // دانش‌آموز نمی‌تواند برای خودش بنویسد
        $sync($teacher, ['tk' => [$student->id => 500]])->assertStatus(422);
        $this->assertSame(12, $part($student)->talk_seconds);

        // پیام و دست بالا (دست بالای دوباره، تا وقتی پایین نیامده، یک بار است)
        $this->actingAs($student)->postJson(route('online.chat', $room), ['body' => 'سلام'])->assertOk();
        $this->actingAs($student)->postJson(route('online.chat', $room), ['body' => 'جواب ۴ است'])->assertOk();
        $this->actingAs($other)->postJson(route('online.hand', $room), ['up' => true])->assertOk();
        $this->actingAs($other)->postJson(route('online.hand', $room), ['up' => true])->assertOk();
        $this->actingAs($other)->postJson(route('online.hand', $room), ['up' => false])->assertOk();
        $this->actingAs($other)->postJson(route('online.hand', $room), ['up' => true])->assertOk();
        $this->assertSame(2, $part($other)->hands);

        // گزارش: فقط معلم/ناظر
        $this->actingAs($student)->getJson(route('online.activity', $room))->assertForbidden();
        $d = $this->actingAs($teacher)->getJson(route('online.activity', $room))->assertOk()->json();
        $this->assertSame(5, $d['penalty']);
        $rows = collect($d['rows'])->keyBy('id');
        $s = $rows[$student->id];
        $this->assertSame([2, 1, 0.2, 0, 1, 0], [$s['msgs'], $s['mic'], $s['talk'], $s['cam'], $s['joins'], $s['exits']]);
        $this->assertSame(2, $rows[$other->id]['hands']);
        $this->assertGreaterThan($rows[$other->id]['score'], $s['score']);
        $this->assertSame('absent', $rows[$absent->id]['level']);
        $this->assertSame([$student->id, $other->id, $absent->id], array_column($d['rows'], 'id'));   // فعال‌ترین بالا، نیامده آخر
        $this->assertStringContainsString('۲ پیام', $s['summary']);
        $this->assertStringContainsString('به کلاس نیامده', $rows[$absent->id]['summary']);

        // پیامِ معلم با نمره‌ی منفی
        $this->actingAs($student)->postJson(route('online.nudge', $room), ['user' => $other->id, 'body' => 'فعال‌تر باش', 'xp' => 5])->assertForbidden();
        $this->actingAs($teacher)->postJson(route('online.nudge', $room), ['user' => $absent->id, 'body' => 'x', 'xp' => 5])->assertNotFound();
        $this->actingAs($teacher)->postJson(route('online.nudge', $room), ['user' => $other->id, 'body' => 'فعال‌تر باش', 'xp' => 7])->assertStatus(422);
        $this->actingAs($teacher)->postJson(route('online.nudge', $room), ['user' => $other->id, 'body' => 'فعال‌تر باش', 'xp' => 5])
            ->assertOk()->assertJsonPath('xp', 5);
        $this->assertSame(-5, (int) XpEntry::where('student_id', $other->id)->where('amount', '<', 0)->sum('amount'));
        $me = $sync($other)->json('me');
        $this->assertSame(['فعال‌تر باش', 5], [$me['nudge']['body'], $me['nudge']['xp']]);
        $this->actingAs($other)->postJson(route('online.nudge.seen', $room))->assertOk();
        $this->assertNull($sync($other)->json('me.nudge'));
        $this->assertSame(1, $part($other)->nudges);

        // مدرسه «فعالیتِ کم» را خاموش کرده: فقط پیام، بی‌کسر
        DB::table('schools')->where('id', $school->id)->update(['xp_rules' => json_encode(['online_low' => ['on' => false]])]);
        \App\Support\XpRules::forget();
        $this->assertSame(0, $this->actingAs($teacher)->getJson(route('online.activity', $room))->json('penalty'));
        $this->actingAs($teacher)->postJson(route('online.nudge', $room), ['user' => $other->id, 'body' => 'باز هم', 'xp' => 10])
            ->assertOk()->assertJsonPath('xp', 0);
        $this->assertSame(-5, (int) XpEntry::where('student_id', $other->id)->where('amount', '<', 0)->sum('amount'));
        $this->assertSame('باز هم', $sync($other)->json('me.nudge.body'));

        // گزارشِ پایانِ کلاس هم صحبت و دوربین را دارد
        $r = collect($this->actingAs($teacher)->getJson(route('online.report', $room))->json('rows'))->keyBy('id');
        $this->assertSame([0.2, 0, 2], [$r[$student->id]['talk'], $r[$student->id]['cam'], $r[$other->id]['hands']]);
    }

    public function test_fifty_students_share_one_state_build(): void
    {
        [, $teacher, $classroom, $student, , , $room] = $this->live();
        DB::table('online_schools')->update(['max_participants' => 80]);
        OnlineAccess::forget();
        $kids = collect([$student]);
        for ($i = 1; $i < 50; $i++) {
            $u = $this->makeUser($teacher->school, Roles::STUDENT);
            DB::table('classroom_student')->insert(['classroom_id' => $classroom->id, 'student_id' => $u->id]);
            $kids->push($u);
        }
        foreach ($kids as $k) {
            $this->actingAs($k)->postJson(route('online.join', $room))->assertOk();
        }
        // کش روشن و «فقط داده‌ی ساده» (مثلِ کشِ فایل/پایگاه‌داده)
        config(['cache.online_reuse' => 0.8, 'cache.stores.array.serialize' => true]);
        \Illuminate\Support\Facades\Cache::forgetDriver('array');

        $old = (int) $room->fresh()->version;
        $this->actingAs($teacher)->postJson(route('online.chat', $room), ['body' => 'سلام بچه‌ها'])->assertOk()->assertJsonPath('message.body', 'سلام بچه‌ها');
        $pid = $this->actingAs($teacher)->postJson(route('online.poll', $room), ['question' => '۲+۲؟', 'options' => ['۳', '۴'], 'correct' => 1])->assertOk()->json('id');
        $this->actingAs($kids[0])->postJson(route('online.poll.answer', [$room, $pid]), ['choice' => 1])->assertOk();
        $msgId = (int) \App\Models\OnlineMessage::max('id');

        $builds = 0;
        DB::listen(function ($q) use (&$builds) {
            if ($q->sql === 'select * from "online_participants" where "room_id" = ?') {      // فهرستِ نفرات (sharedState)
                $builds++;
            }
        });
        foreach ($kids as $i => $k) {
            $st = $this->actingAs($k)->postJson(route('online.sync', $room), ['v' => $old, 'msg' => $i === 2 ? $msgId : 0])->assertOk()->json('state');
            $this->assertNotNull($st, "student $i got no state");
            $this->assertSame($i === 0 ? 1 : null, $st['poll']['mine']);
            $this->assertNull($st['poll']['counts']);                 // نتیجه پیش از بستن برای بچه‌ها پنهان
            $this->assertCount(51, $st['people']);
            $this->assertSame($i === 2 ? [] : ['سلام بچه‌ها'], collect($st['messages'])->pluck('body')->all());
        }
        $this->assertLessThanOrEqual(2, $builds, 'state rebuilt per student');
        // معلم وضعیتِ جدای خودش را دارد (با شمارشِ پاسخ‌ها)
        $t = $this->actingAs($teacher)->postJson(route('online.sync', $room), ['v' => $old])->assertOk()->json('state');
        $this->assertSame([0, 1], $t['poll']['counts']);
        // همگام‌سازیِ «فوری» بعد از کارِ خودِ کاربر آخرین نسخه را می‌گیرد
        $this->actingAs($kids[5])->postJson(route('online.hand', $room), ['up' => true])->assertOk();
        $d = $this->actingAs($kids[5])->postJson(route('online.sync', $room), ['v' => $old, 'f' => 1])->assertOk()->json();
        $this->assertSame((int) $room->fresh()->version, $d['v']);
        $this->assertNotNull(collect($d['state']['people'])->firstWhere('id', $kids[5]->id)['hand']);

        // «📊 گزارشِ فعالیت» برای ۵۰ نفر: چند کوئریِ ثابت، نه یکی برای هر نفر
        $n = 0;
        DB::listen(function () use (&$n) { $n++; });
        $rows = $this->actingAs($teacher)->getJson(route('online.activity', $room))->assertOk()->json('rows');
        $this->assertCount(50, $rows);
        $this->assertLessThan(25, $n, "activity ran $n queries");
    }

    public function test_new_session_starts_with_no_student_permissions(): void
    {
        [, $teacher, , $student, , , $room] = $this->live();
        $this->actingAs($student)->postJson(route('online.join', $room))->assertOk();
        $ctl = fn (array $d) => $this->actingAs($teacher)->postJson(route('online.control', $room), $d);
        $ctl(['action' => 'open_mics', 'value' => true])->assertOk();
        $ctl(['action' => 'perm', 'user' => $student->id, 'perm' => 'all', 'value' => true])->assertOk();
        $this->actingAs($student)->postJson(route('online.hand', $room), ['up' => true])->assertOk();

        // جلسه‌ی بعد (همان اتاق دوباره برگزار می‌شود)
        $room->fresh()->forceFill(['status' => 'scheduled'])->save();
        $this->actingAs($teacher)->postJson(route('online.join', $room))->assertOk()->assertJsonPath('me.role', 'host');
        $p = OnlineParticipant::where('room_id', $room->id)->where('user_id', $student->id)->firstOrFail();
        $this->assertFalse($p->can_speak || $p->can_video || $p->can_draw);
        $this->assertNull($p->hand_at);
        $this->assertFalse((bool) $room->fresh()->opt('open_mics', false));
        $me = $this->actingAs($student)->postJson(route('online.join', $room))->assertOk()->json('me');
        $this->assertFalse($me['can_speak']);
    }

    /** درخواست‌های هم‌زمان: امتیازِ حضور/سؤال یک بار، تنظیم‌ها پاک نمی‌شوند، تکه‌ی تکراریِ ضبط دو بار نوشته نمی‌شود. */
    public function test_concurrent_requests_do_not_double_xp_or_lose_settings(): void
    {
        [, $teacher, , $student, , , $room] = $this->live();
        Storage::fake('local');
        $svc = app(\App\Services\OnlineClassService::class);
        $this->actingAs($student)->postJson(route('online.join', $room))->assertOk();

        // دو درخواست با یک نسخه‌ی قدیمی از کلاس: صفحه‌ی ورق‌خورده با ذخیره‌ی بزرگ‌نمایی برنمی‌گردد
        $stale = OnlineRoom::findOrFail($room->id);
        $room->fresh()->setOpts(['page' => 3]);
        $stale->setOpts(['view' => ['page' => 0, 'z' => 2]]);
        $this->assertSame(3, (int) $room->fresh()->opt('page'));

        // سؤال: دو بار «پایان» با مدلِ قدیمی → امتیاز یک بار
        $this->actingAs($teacher)->postJson(route('online.poll', $room), ['question' => '۱+۱؟', 'options' => ['۲', '۳'], 'correct' => 0, 'xp' => 4])->assertOk();
        $poll = \App\Models\OnlinePoll::firstOrFail();
        $this->actingAs($student)->postJson(route('online.poll.answer', [$room, $poll]), ['choice' => 0])->assertOk();
        $p1 = \App\Models\OnlinePoll::findOrFail($poll->id);
        $p2 = \App\Models\OnlinePoll::findOrFail($poll->id);
        $svc->closePoll($room->fresh(), $p1, $teacher);
        $svc->closePoll($room->fresh(), $p2, $teacher);
        $this->assertSame(4, (int) XpEntry::where('student_id', $student->id)->where('source_type', \App\Models\OnlinePoll::class)->sum('amount'));

        // پایانِ هم‌زمان (همگام‌سازی‌های چند بچه + دکمه‌ی معلم) → امتیازِ حضور یک بار
        OnlineParticipant::where('user_id', $student->id)->update(['seconds' => 900]);
        $this->travel(20)->minutes();
        $a = OnlineRoom::findOrFail($room->id);
        $b = OnlineRoom::findOrFail($room->id);
        $svc->end($a, $teacher);
        $svc->end($b, $teacher);
        $this->assertSame(10, (int) XpEntry::where('student_id', $student->id)->where('reason', 'like', '🎥 حضور%')->sum('amount'));

        // ضبط: تکه‌ای که دوباره فرستاده شد (پاسخِ بارِ اول گم شد) یک بار نوشته می‌شود؛ تکه‌ی اولِ تکراری ضبطِ دوم نمی‌سازد
        $room->fresh()->forceFill(['status' => 'scheduled'])->save();
        $this->actingAs($teacher)->postJson(route('online.join', $room))->assertOk();
        $chunk = fn (int $seq, string $body) => $this->actingAs($teacher)->post(route('online.record', $room),
            ['seq' => $seq, 'key' => 'abc123', 'chunk' => UploadedFile::fake()->createWithContent("p$seq.webm", $body)])->assertOk();
        $chunk(0, 'AAAA')->assertJsonPath('size', 4);
        $chunk(0, 'AAAA')->assertJsonPath('size', 4);
        $chunk(1, 'BB')->assertJsonPath('size', 6);
        $chunk(1, 'BB')->assertJsonPath('size', 6);
        $chunk(2, 'C')->assertJsonPath('size', 7);
        $this->assertSame(1, \App\Models\OnlineRecording::where('room_id', $room->id)->count());
    }

    /** تصویرِ خوش‌آمد، سابقه‌ی گفت‌وگو در گزارش، چیدمانِ «همه‌ی دوربین‌ها» و بازگشتِ ناظر. */
    public function test_welcome_image_chat_history_gallery_and_supervisor_back_link(): void
    {
        Storage::fake('local');
        [$school, $teacher, $classroom, $student, $admin, , $room] = $this->live();
        // تصویرِ خوش‌آمد: فقط معلمِ همان کلاس
        $this->actingAs($student)->post(route('teacher.online.cover', $room), ['welcome' => 'x'])->assertForbidden();
        $this->actingAs($teacher)->postJson(route('teacher.online.cover', $room), [
            'file' => UploadedFile::fake()->image('hello.jpg', 800, 600), 'welcome' => 'سلام بچه‌ها 🌟',
        ])->assertOk()->assertJsonPath('welcome', 'سلام بچه‌ها 🌟');
        $name = $room->fresh()->opt('cover');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{24}\.jpg$/', $name);
        Storage::disk('local')->assertExists("online/{$room->id}/{$name}");
        // بچه‌ها: در فهرست و صفحه‌ی کلاس می‌بینند و فایل را می‌گیرند
        $this->actingAs($student)->get(route('online.list'))->assertInertia(fn ($p) => $p->where('rooms.0.welcome', 'سلام بچه‌ها 🌟')->where('rooms.0.cover', fn ($u) => str_contains($u, $name)));
        $this->actingAs($student)->get(route('online.room', $room))->assertInertia(fn ($p) => $p->where('room.welcome', 'سلام بچه‌ها 🌟'));
        $this->actingAs($student)->get(route('online.asset', [$room, $name]))->assertOk();
        // عوض کردن عکس فایلِ قبلی را پاک می‌کند؛ برداشتن همه را
        $this->actingAs($teacher)->postJson(route('teacher.online.cover', $room), ['file' => UploadedFile::fake()->image('b.png', 400, 300)])->assertOk();
        Storage::disk('local')->assertMissing("online/{$room->id}/{$name}");
        $this->actingAs($teacher)->post(route('teacher.online.cover', $room), ['remove' => 1])->assertRedirect();
        $this->assertNull($room->fresh()->opt('cover'));
        $this->assertNull($room->fresh()->opt('welcome'));

        // گفت‌وگو → سابقه در گزارش (پیامِ پنهان‌شده هم با نشانه)
        $this->actingAs($student)->postJson(route('online.join', $room))->assertOk();
        $id = $this->actingAs($student)->postJson(route('online.chat', $room), ['body' => 'سلام خانم'])->assertOk()->json('id');
        $this->actingAs($teacher)->postJson(route('online.chat', $room), ['body' => 'سلام عزیزم'])->assertOk();
        $this->actingAs($teacher)->deleteJson(route('online.chat.hide', [$room, $id]))->assertOk();
        $this->actingAs($teacher)->post(route('online.end', $room));
        $rep = $this->actingAs($teacher)->getJson(route('online.report', $room))->assertOk()->json();
        $this->assertSame(2, $rep['messages']);
        $this->assertSame(['سلام خانم', 'سلام عزیزم'], array_column($rep['chat'], 'body'));
        $this->assertTrue($rep['chat'][0]['hidden']);
        $this->assertTrue($rep['chat'][1]['teacher']);
        $this->actingAs($admin)->getJson(route('online.report', $room))->assertOk()->assertJsonCount(2, 'chat');
        $this->actingAs($student)->getJson(route('online.report', $room))->assertForbidden();

        // ناظر (حسابِ معلم): بازگشت به صفحه‌ی نظارتِ خودش، نه صفحه‌ی مدیر
        $this->actingAs($teacher)->post(route('teacher.online.store'), ['title' => 'علوم', 'classroom_id' => $classroom->id]);
        $room2 = OnlineRoom::where('title', 'علوم')->firstOrFail();
        $this->actingAs($teacher)->postJson(route('online.join', $room2))->assertOk();
        $this->actingAs($teacher)->postJson(route('online.control', $room2), ['action' => 'layout', 'value' => 'gallery'])->assertOk();
        $this->assertSame(['cam', 'gallery'], [$room2->fresh()->opt('stage'), $room2->fresh()->opt('kid_view')]);
        $this->actingAs($admin)->post(route('school.teachers.store'), ['kind' => 'supervisor', 'name' => 'ناظر', 'phone' => '09125550001', 'supervise' => [$classroom->id]])->assertSessionHasNoErrors();
        $nazem = \App\Models\User::where('phone', '09125550001')->firstOrFail();
        $nazem->forceFill(['must_change_password' => false])->save();
        \App\Support\ClassSupervision::forget();
        $this->actingAs($nazem)->get(route('online.room', $room2))->assertOk()->assertInertia(fn ($p) => $p->where('me.role', 'observer')->where('back', route('teacher.supervise')));
        $this->actingAs($admin)->get(route('online.room', $room2))->assertInertia(fn ($p) => $p->where('back', route('school.online')));
        $this->actingAs($nazem)->getJson(route('online.report', $room))->assertOk();
        $this->actingAs($nazem)->post(route('teacher.online.cover', $room2), ['remove' => 1])->assertForbidden();
    }
}
