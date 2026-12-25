<?php

namespace Tests\Feature\Security;

use App\Models\Setting;
use App\Models\SmartExam;
use App\Models\SmartExamAttempt;
use App\Models\WeeklyReport;
use App\Services\SchoolPurger;
use App\Services\SmsService;
use App\Services\WeeklyReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsSchool;
use Tests\TestCase;

/** نسخه‌ی ۱۲۶: شمارنده‌ی جدا برای هر مسیر، سقفِ پیامکِ بازیابی، گزارشِ یک‌باره، نامِ بچه و حذفِ کاملِ مدرسه. */
class LimitsAndPurgeTest extends TestCase
{
    use BuildsSchool, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
    }

    public function test_each_route_has_its_own_counter(): void
    {
        Route::middleware(['web', 'auth', 'throttle:3,1'])->get('/t-a', fn () => 'a')->name('t.a');
        Route::middleware(['web', 'auth', 'throttle:3,1'])->get('/t-b', fn () => 'b')->name('t.b');
        [, , $student] = $this->makeClass($this->makeSchool());
        $this->actingAs($student);
        foreach ([1, 2, 3] as $i) {
            $this->get('/t-a')->assertOk();
        }
        $this->get('/t-a')->assertStatus(429);
        $this->get('/t-b')->assertOk();
    }

    public function test_password_reset_sms_has_a_daily_and_a_site_wide_cap(): void
    {
        [, , $student] = $this->makeClass($this->makeSchool());
        $student->update(['phone' => '09121112233']);
        $sent = 0;
        $this->mock(SmsService::class, function ($m) use (&$sent) {
            $m->shouldReceive('enabled')->andReturn(true);
            $m->shouldReceive('send')->andReturnUsing(function () use (&$sent) { $sent++;

                return ['ok' => true]; });
        });
        foreach (range(1, 12) as $i) {
            $this->travel(3)->minutes();
            $this->post(route('password.phone.send'), ['phone' => '09121112233']);
        }
        $this->assertSame(6, $sent);
    }

    public function test_a_weekly_report_is_sent_once(): void
    {
        [$teacher, $classroom, $student] = $this->makeClass($this->makeSchool());
        $this->actingAs($teacher)->post(route('teacher.weekly.build'), ['classroom_id' => $classroom->id]);
        $a = WeeklyReport::where('student_id', $student->id)->firstOrFail();
        $b = WeeklyReport::find($a->id);   // اجرای هم‌زمان: هر دو پیش از ارسال خوانده‌اند
        $svc = app(WeeklyReportService::class);
        $this->assertTrue($svc->send($a, $teacher)['ok']);
        $this->assertFalse($svc->send($b, $teacher)['ok']);
    }

    public function test_childs_name_never_reaches_the_ai_service(): void
    {
        Setting::put('smart_lab_enabled', true);
        Setting::put('smart_scope', 'all');
        Setting::put('ai_provider', 'anthropic');
        Setting::put('anthropic_key', 'k');
        $this->assertTrue(app(\App\Services\AiContentService::class)->isConfigured());
        [$teacher, , $student] = $this->makeClass($this->makeSchool());
        $student->update(['name' => 'آوینا رستگارپور']);
        $teacher->update(['name' => 'سیمین دلاورزاده']);
        $bodies = [];
        Http::fake(function ($r) use (&$bodies) {
            $bodies[] = json_encode($r->data(), JSON_UNESCAPED_UNICODE);

            return Http::response(['content' => [['type' => 'text', 'text' => 'سلام [کاربر]، عالی بود.']]]);
        });
        $r = app(\App\Services\AssistantService::class)->reply($student, [['role' => 'user', 'content' => 'من آوینا رستگارپور هستم']], 'درسِ علوم را برایم توضیح بده');
        $this->assertNotEmpty($bodies);
        $this->assertStringNotContainsString('آوینا', implode($bodies));
        $this->assertStringNotContainsString('سیمین', implode($bodies));
        $this->assertStringContainsString('سلام آوینا رستگارپور', $r['reply']);
    }

    public function test_deleting_a_school_removes_its_files_and_every_row(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $school = $this->makeSchool();
        [$teacher, $classroom, $student] = $this->makeClass($school);
        [$t2] = $this->makeClass($this->makeSchool('other'));
        foreach (['ws/a.jpg', 'ws/b.jpg', 'ws/shared.jpg', 'audio/x.mp3', 'audio/marked.jpg', 'keep/other.jpg'] as $f) {
            Storage::disk('public')->put($f, 'x');
        }
        $ws = fn ($t, $extra) => DB::table('worksheets')->insertGetId($extra + ['school_id' => $t->school_id, 'teacher_id' => $t->id, 'title' => 'کاربرگ', 'created_at' => now(), 'updated_at' => now()]);
        $ws($teacher, ['file_path' => 'ws/a.jpg', 'files' => json_encode(['ws/a.jpg', 'ws/b.jpg', 'ws/shared.jpg'])]);
        $ws($t2, ['file_path' => 'ws/shared.jpg']);
        $ws($t2, ['file_path' => 'keep/other.jpg']);
        $task = DB::table('audio_tasks')->insertGetId(['school_id' => $school->id, 'teacher_id' => $teacher->id, 'classroom_id' => $classroom->id, 'kind' => 'dictation', 'title' => 'املا', 'audio_path' => 'audio/x.mp3', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('audio_submissions')->insert(['audio_task_id' => $task, 'student_id' => $student->id, 'marked_path' => 'audio/marked.jpg', 'created_at' => now(), 'updated_at' => now()]);
        $room = \App\Models\OnlineRoom::create(['school_id' => $school->id, 'teacher_id' => $teacher->id, 'classroom_id' => $classroom->id, 'title' => 'کلاس', 'status' => 'ended']);
        Storage::disk('local')->put("online/{$room->id}/board.jpg", 'x');
        DB::table('online_messages')->insert(['room_id' => $room->id, 'user_id' => $student->id, 'body' => 'سلام', 'created_at' => now()]);

        $out = app(SchoolPurger::class)->purge($school);

        $this->assertSame(['keep/other.jpg', 'ws/shared.jpg'], Storage::disk('public')->allFiles());
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(5, $out['_files']);
        foreach (['audio_tasks', 'audio_submissions', 'online_rooms', 'online_messages'] as $t) {
            $this->assertSame(0, DB::table($t)->count(), $t);
        }
        $this->assertSame(2, DB::table('worksheets')->count());
        $this->assertDatabaseHas('users', ['id' => $t2->id]);
    }
}
