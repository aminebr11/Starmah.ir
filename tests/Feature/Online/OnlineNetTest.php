<?php

namespace Tests\Feature\Online;

use App\Models\OnlineNetEvent;
use App\Models\OnlineParticipant;
use App\Models\OnlineRoom;
use App\Support\OnlineAccess;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsSchool;
use Tests\TestCase;

/** «🔌 اتصال و قطعی‌ها»: ثبتِ وضعیت و رویدادهای اتصالِ هر نفر، تشخیصِ «همه با هم» از «یک نفر»، و آزمایشِ سرعت. */
class OnlineNetTest extends TestCase
{
    use BuildsSchool, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        OnlineAccess::forget();
        Cache::flush();
        Carbon::setTestNow(Carbon::parse('2026-12-01 10:00:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function live(int $extra = 2): array
    {
        $this->seedRoles();
        $school = $this->makeSchool();
        [$teacher, $classroom, $student] = $this->makeClass($school);
        $kids = [$student];
        for ($i = 0; $i < $extra; $i++) {
            $kids[] = $k = $this->makeUser($school, Roles::STUDENT);
            DB::table('classroom_student')->insert(['classroom_id' => $classroom->id, 'student_id' => $k->id]);
        }
        $admin = $this->makeUser($school, Roles::SCHOOL_ADMIN);
        $super = $this->makeUser(null, Roles::SUPER_ADMIN);
        $this->actingAs($super)->put(route('admin.online.school', $school), ['enabled' => true, 'max' => 40])->assertRedirect();
        OnlineAccess::forget();
        $this->actingAs($admin)->post(route('school.online.grant'), ['user' => $teacher->id, 'field' => 'can_host', 'value' => true])->assertRedirect();
        $this->actingAs($teacher)->post(route('teacher.online.store'), ['title' => 'ریاضی', 'classroom_id' => $classroom->id, 'duration_min' => 45])->assertRedirect();
        $room = OnlineRoom::firstOrFail();
        $this->actingAs($teacher)->postJson(route('online.join', $room))->assertOk();
        foreach ($kids as $k) {
            $this->actingAs($k)->postJson(route('online.join', $room))->assertOk();
        }

        return [$teacher, $kids, $room->fresh()];
    }

    private function ms(): int
    {
        return Carbon::now()->getTimestampMs();
    }

    public function test_sync_stores_net_and_events_and_reports_server_time(): void
    {
        [$teacher, [$student], $room] = $this->live(0);

        $res = $this->actingAs($student)->postJson(route('online.sync', $room), ['v' => 0,
            'net' => ['q' => 'poor', 'srt' => 850, 'mrt' => 140, 'loss' => 7.25, 'up' => 300, 'rc' => 2, 'fl' => 1, 'evil' => '<b>x</b>'],
            'ev' => [
                ['k' => 'media_reconnecting', 't' => $this->ms()],
                ['k' => 'media_reconnected', 't' => $this->ms(), 'd' => '6'],
                ['k' => 'srv_slow', 't' => $this->ms(), 'd' => '9999'],      // فقط سرور می‌تواند این را ثبت کند
                ['k' => 'hack', 't' => $this->ms()],                          // نوعِ ناشناخته
                ['k' => 'upload_fail', 't' => 1, 'd' => '<script>x</script>timeout'],  // ساعتِ غلط → اکنون
            ]])->assertOk();
        $this->assertIsInt($res->json('srv'));
        $this->assertNull($res->json('nets'));   // دانش‌آموز وضعیتِ بقیه را نمی‌گیرد

        $net = json_decode(OnlineParticipant::where('user_id', $student->id)->value('net'), true);
        $this->assertSame('poor', $net['q']);
        $this->assertSame(850, $net['srt']);
        $this->assertSame(7.3, $net['loss']);
        $this->assertArrayNotHasKey('evil', $net);

        $kinds = OnlineNetEvent::orderBy('id')->pluck('kind')->all();
        $this->assertSame(['media_reconnecting', 'media_reconnected', 'upload_fail'], $kinds);
        $up = OnlineNetEvent::where('kind', 'upload_fail')->first();
        $this->assertSame('xtimeout', $up->detail);
        $this->assertTrue($up->at->equalTo(Carbon::now()));

        // معلم وضعیتِ هر نفر را می‌گیرد (برای 🟢🟡🔴)
        $this->travel(11)->seconds();   // کشِ ۱۰ ثانیه‌ای
        $nets = $this->actingAs($teacher)->postJson(route('online.sync', $room), ['v' => 0])->assertOk()->json('nets');
        $this->assertSame('poor', $nets[(string) $student->id]['q']);

        // ورودیِ نامعتبر
        $this->actingAs($student)->postJson(route('online.sync', $room), ['ev' => array_fill(0, 11, ['k' => 'offline'])])->assertStatus(422);
        $this->actingAs($student)->postJson(route('online.sync', $room), ['net' => 'x'])->assertStatus(422);
    }

    public function test_report_tells_shared_outage_from_one_bad_connection(): void
    {
        [$teacher, $kids, $room] = $this->live(3);
        [$a, $b, $c, $d] = $kids;

        // دقیقه‌ی اول: فقط «a» چند بار قطع و وصل شد → اینترنتِ خودش
        foreach ([1, 2, 3] as $i) {
            $this->actingAs($a)->postJson(route('online.sync', $room), ['ev' => [
                ['k' => 'media_reconnecting', 't' => $this->ms()], ['k' => 'media_reconnected', 't' => $this->ms(), 'd' => '4'],
            ]])->assertOk();
            $this->travel(2)->minutes();
        }
        $rep = $this->actingAs($teacher)->getJson(route('online.report', $room))->assertOk()->json('net');
        $this->assertSame('warn', $rep['verdict'][0]['level']);
        $this->assertStringContainsString('اینترنتِ خودِ همان افراد', $rep['verdict'][0]['text']);
        $rowA = collect($rep['people'])->firstWhere('id', $a->id);
        $this->assertSame(3, $rowA['media_drops']);
        $this->assertSame(12, $rowA['media_down']);
        $this->assertSame([], $rep['shared']);

        // بعد: همه در یک دقیقه با هم قطع شدند → مشکلِ سرور، نه افراد
        $this->travel(5)->minutes();
        foreach ([$b, $c, $d, $teacher] as $u) {
            $this->actingAs($u)->postJson(route('online.sync', $room), ['ev' => [['k' => 'media_reconnecting', 't' => $this->ms()]]])->assertOk();
        }
        $rep = $this->actingAs($teacher)->getJson(route('online.report', $room))->assertOk()->json('net');
        $this->assertCount(1, $rep['shared']);
        $this->assertSame(4, $rep['shared'][0]['users']);
        $this->assertStringContainsString('سرورِ رسانه', $rep['verdict'][0]['text']);
    }

    public function test_host_overload_is_named_in_report(): void
    {
        [$teacher, [$student], $room] = $this->live(0);
        foreach (['508', '508', 'timeout'] as $code) {
            $this->actingAs($student)->postJson(route('online.sync', $room), ['ev' => [['k' => 'sync_fail', 't' => $this->ms(), 'd' => $code]]])->assertOk();
        }
        app(\App\Services\OnlineClassService::class)->serverNetEvent($room, $teacher->id, 'srv_slow', '2300');
        app(\App\Services\OnlineClassService::class)->serverNetEvent($room, $teacher->id, 'srv_slow', '2400');   // در همان دقیقه: یک بار
        $this->assertSame(1, OnlineNetEvent::where('kind', 'srv_slow')->count());

        $rep = $this->actingAs($teacher)->getJson(route('online.report', $room))->assertOk()->json('net');
        $this->assertSame('bad', $rep['verdict'][0]['level']);
        $this->assertStringContainsString('cPanel', $rep['verdict'][0]['text']);
        $row = collect($rep['people'])->firstWhere('id', $student->id);
        $this->assertSame(['508' => 2, 'timeout' => 1], $row['codes']);

        // جلسه‌ی بعدیِ همین کلاس از صفر
        app(\App\Services\OnlineClassService::class)->end($room->fresh(), $teacher);
        $this->travel(1)->days();
        app(\App\Services\OnlineClassService::class)->start($room->fresh());
        $this->assertNull(OnlineParticipant::where('user_id', $student->id)->value('net'));
        $rep = $this->actingAs($teacher)->getJson(route('online.report', $room))->assertOk()->json('net');
        $this->assertSame(0, $rep['events']);
    }

    public function test_check_endpoints_measure_speed_and_need_login(): void
    {
        $this->getJson(route('online.check.ping'))->assertUnauthorized();
        $this->postJson(route('online.check.upload'))->assertUnauthorized();
        $this->getJson(route('online.check.down'))->assertUnauthorized();

        $this->seedRoles();
        $user = $this->makeUser($this->makeSchool(), Roles::STUDENT);
        $this->actingAs($user)->getJson(route('online.check.ping'))->assertOk()->assertJsonStructure(['ok', 'srv', 'now']);
        $this->actingAs($user)->post(route('online.check.upload'), ['blob' => UploadedFile::fake()->create('x.bin', 500)], ['Accept' => 'application/json'])
            ->assertOk()->assertJsonPath('bytes', 500 * 1024);
        $this->actingAs($user)->post(route('online.check.upload'), ['blob' => UploadedFile::fake()->create('x.bin', 4000)], ['Accept' => 'application/json'])
            ->assertStatus(422);
        $down = $this->actingAs($user)->get(route('online.check.down'))->assertOk();
        $this->assertSame(1024 * 1024, strlen($down->getContent()));
        $this->assertStringContainsString('no-store', $down->headers->get('Cache-Control'));
    }
}
