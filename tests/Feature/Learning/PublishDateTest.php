<?php

namespace Tests\Feature\Learning;

use App\Models\Assignment;
use App\Models\ClassActivity;
use App\Models\EduGame;
use App\Models\SmartExam;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSchool;
use Tests\TestCase;

/** «تاریخِ انتشار» روی کارتِ بازی و آزمون: ثبت هنگامِ انتشار، پایداری با ویرایش، زمان‌بندی، نمایش به بچه‌ها. */
class PublishDateTest extends TestCase
{
    use BuildsSchool, RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_smart_exam_stamps_publish_moment_once_and_keeps_it_on_edits(): void
    {
        $this->seedRoles();
        [$teacher] = $this->makeClass($this->makeSchool());
        Carbon::setTestNow('2026-11-01 10:00:00');
        $e = SmartExam::create(['school_id' => $teacher->school_id, 'teacher_id' => $teacher->id, 'title' => 'کسرها', 'status' => 'draft']);
        $this->assertArrayNotHasKey('published_at', $e->fresh()->rules ?? []);

        Carbon::setTestNow('2026-11-05 09:30:00');
        $e->update(['status' => 'published']);
        $stamp = $e->fresh()->rules['published_at'];
        $this->assertTrue(Carbon::parse($stamp)->isSameDay('2026-11-05'));

        // ویرایشِ بعدی (حتی اگر فرم «rules» را بازنویسی کند) تاریخ را نمی‌پراند
        Carbon::setTestNow('2026-11-20 12:00:00');
        $e->update(['title' => 'کسرها ۲', 'rules' => ['duration' => 20]]);
        $this->assertSame($stamp, $e->fresh()->rules['published_at']);
        $this->assertSame(20, $e->fresh()->rules['duration']);

        // آرشیو و انتشارِ دوباره = انتشارِ تازه
        $e->update(['status' => 'archived']);
        Carbon::setTestNow('2026-12-02 08:00:00');
        $e->update(['status' => 'published']);
        $this->assertTrue(Carbon::parse($e->fresh()->rules['published_at'])->isSameDay('2026-12-02'));
        $this->assertNotNull($e->fresh()->publishedOnJalali());

        // زمان‌بندی‌شده: تاریخِ نمایش همان زمانِ بازشدن است
        $e->update(['opens_at' => '2026-12-10 08:00:00']);
        $this->assertTrue($e->fresh()->publishedOn()->isSameDay('2026-12-10'));
    }

    public function test_old_items_fall_back_to_creation_date_and_class_game_and_assignment_stamp(): void
    {
        $this->seedRoles();
        [$teacher, $classroom, $student] = $this->makeClass($this->makeSchool());
        Carbon::setTestNow('2026-10-01 10:00:00');
        // مورد قدیمی: بدونِ تاریخ → تاریخِ ساخت
        $old = SmartExam::create(['school_id' => $teacher->school_id, 'teacher_id' => $teacher->id, 'title' => 'قدیمی', 'status' => 'published']);
        \DB::table('smart_exams')->where('id', $old->id)->update(['rules' => null]);
        $this->assertTrue($old->fresh()->publishedOn()->isSameDay('2026-10-01'));

        Carbon::setTestNow('2026-10-07 10:00:00');
        $g = ClassActivity::create(['school_id' => $teacher->school_id, 'classroom_id' => $classroom->id, 'teacher_id' => $teacher->id,
            'type' => 'game', 'title' => 'بازی', 'points' => 10, 'status' => 'closed', 'meta' => ['questions' => []]]);
        Carbon::setTestNow('2026-10-09 10:00:00');
        $g->update(['status' => 'active']);
        $this->assertTrue(Carbon::parse($g->fresh()->meta['published_at'])->isSameDay('2026-10-09'));
        $this->assertSame([], $g->fresh()->meta['questions']);

        $a = Assignment::create(['school_id' => $teacher->school_id, 'classroom_id' => $classroom->id, 'teacher_id' => $teacher->id,
            'title' => 'آزمون', 'type' => 'exam', 'question_count' => 3, 'is_published' => true, 'config' => ['questions' => []]]);
        $this->assertTrue(Carbon::parse($a->fresh()->config['published_at'])->isSameDay('2026-10-09'));

        // بچه‌ها تاریخ را در فهرستِ بازی‌ها و آزمون‌ها می‌بینند
        $this->actingAs($student)->get(route('games'))->assertInertia(fn ($p) => $p->where('games.0.published', $g->fresh()->publishedOnJalali()));
        $this->actingAs($student)->get(route('exams'))->assertInertia(fn ($p) => $p->where('exams.0.published', $a->fresh()->publishedOnJalali()));
    }
}
