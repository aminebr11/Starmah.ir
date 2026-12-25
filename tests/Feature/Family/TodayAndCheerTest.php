<?php

namespace Tests\Feature\Family;

use App\Models\ClassContent;
use App\Models\Classroom;
use App\Models\ContentView;
use App\Models\FamilyCheer;
use App\Models\Mission;
use App\Models\Theme;
use App\Models\User;
use App\Support\FamilySummary;
use App\Support\ParentPin;
use App\Support\Roles;
use App\Support\Today;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSchool;
use Tests\TestCase;

/** نسخه‌ی ۱۲۷: کارتِ «امروز»، سه جمله‌ی والدین و «آفرینِ خانواده». */
class TodayAndCheerTest extends TestCase
{
    use BuildsSchool, RefreshDatabase;

    private $school;
    private User $teacher;
    private User $student;
    private Classroom $room;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedRoles();
        $this->school = $this->makeSchool();
        [$this->teacher, $this->room, $this->student] = $this->makeClass($this->school);
        $theme = Theme::firstOrCreate(['key' => 'stars'], ['name' => 'ستاره', 'emoji' => '⭐', 'is_active' => true, 'skin' => [], 'narrative' => []]);
        $this->student->update(['theme_id' => $theme->id, 'name' => 'سارا احمدی', 'settings' => ['guardian' => ['pin' => ParentPin::make('4321')]]]);
        
    }

    private function homework(string $title, $due): ClassContent
    {
        return ClassContent::create(['school_id' => $this->school->id, 'teacher_id' => $this->teacher->id, 'type' => 'homework', 'title' => $title, 'due_at' => $due, 'is_visible' => true]);
    }

    public function test_today_shows_at_most_three_and_most_urgent_first(): void
    {
        $this->homework('هفته‌ی بعد', now()->addDays(6));
        $urgent = $this->homework('برای امروز', now()->endOfDay());
        $this->homework('گذشته', now()->subDays(2));
        foreach (range(1, 4) as $i) {
            Mission::create(['school_id' => $this->school->id, 'teacher_id' => $this->teacher->id, 'title' => "مأموریت {$i}", 'type' => 'quiz', 'question_count' => 3, 'xp_reward' => 10, 'is_active' => true]);
        }
        $t = Today::for($this->student);
        $this->assertCount(3, $t['items']);
        $this->assertSame('برای امروز', $t['items'][0]['title']);
        $this->assertSame('mission', $t['items'][1]['kind']);
        $this->assertSame(3, $t['more']); // ۲ تکلیف + ۴ مأموریت = ۶
        $this->assertNotContains('گذشته', array_column($t['items'], 'title'));

        ContentView::create(['class_content_id' => $urgent->id, 'student_id' => $this->student->id, 'completed_at' => now()]);
        $t = Today::for($this->student);
        $this->assertNotContains('برای امروز', array_column($t['items'], 'title'));
        $this->assertSame(1, $t['done']);
    }

    public function test_dashboard_has_today_card(): void
    {
        $this->homework('تمرین', now()->addDay());
        $this->actingAs($this->student)->get('/dashboard')->assertInertia(fn ($p) => $p->where('today.items.0.title', 'تمرین')->has('cheers', 0));
    }

    public function test_cheer_needs_parent_pin_and_reaches_child_once(): void
    {
        $body = ['emoji' => '🌟', 'text' => 'به تلاشت افتخار می‌کنم!'];
        $this->actingAs($this->student)->post('/family/cheer', $body)->assertForbidden();
        $this->post('/family/unlock', ['pin' => '4321']);
        $this->post('/family/cheer', $body)->assertSessionHasNoErrors();
        $this->get('/dashboard')->assertInertia(fn ($p) => $p->where('cheers.0.text', $body['text']));
        $this->post('/family/cheer/seen');
        $this->get('/dashboard')->assertInertia(fn ($p) => $p->has('cheers', 0));

        foreach (range(2, FamilyCheer::PER_DAY) as $i) {
            $this->post('/family/cheer', $body)->assertSessionHasNoErrors();
        }
        $this->post('/family/cheer', $body)->assertSessionHasErrors('text');
    }

    public function test_parent_account_cheers_only_own_child(): void
    {
        $parent = $this->makeUser($this->school, Roles::PARENT);
        $parent->children()->attach($this->student->id);
        $other = $this->addStudent($this->school, $this->room);
        $body = ['emoji' => '🤗', 'text' => 'خیلی دوستت دارم.'];
        $this->actingAs($parent)->post("/parent/{$this->student->id}/cheer", $body)->assertSessionHasNoErrors();
        $this->post("/parent/{$other->id}/cheer", $body)->assertForbidden();
        $this->assertSame(1, FamilyCheer::count());
        $this->get('/parent')->assertInertia(fn ($p) => $p->has('summary.lines', 3)->has('cheers.sent', 1)->has('today.items'));
    }

    public function test_summary_is_three_plain_sentences_without_rank_or_percent(): void
    {
        $lines = array_column(FamilySummary::for($this->student)['lines'], 'text');
        $this->assertCount(3, $lines);
        $this->assertStringContainsString('سارا', $lines[0]);
        foreach ($lines as $l) {
            $this->assertStringNotContainsString('رتبه', $l);
            $this->assertStringNotContainsString('٪', $l);
            $this->assertStringNotContainsString('میانگین', $l);
        }
    }
}
