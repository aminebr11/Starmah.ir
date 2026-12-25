<?php

namespace Tests\Feature\Learning;

use App\Models\LabRun;
use App\Models\Mission;
use App\Models\MissionCompletion;
use App\Models\Theme;
use App\Support\Lab;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSchool;
use Tests\TestCase;

/** 🔬 آزمایشگاه: چالش را سرور می‌سازد و بررسی می‌کند؛ مأموریت فقط با کارِ واقعی کامل می‌شود. */
class LabTest extends TestCase
{
    use BuildsSchool, RefreshDatabase;

    private function room(): array
    {
        $this->seedRoles();
        [$teacher, $classroom, $student] = $this->makeClass($this->makeSchool());
        $theme = Theme::firstOrCreate(['key' => 'stars'], ['name' => 'ستاره‌ها', 'emoji' => '⭐', 'is_active' => true, 'skin' => [], 'narrative' => []]);
        $student->update(['theme_id' => $theme->id]);

        return [$teacher, $classroom, $student];
    }

    private function right(string $tool): mixed
    {
        $a = session("lab.$tool")['answer'];

        return match ($tool) {
            'fraction' => ['n' => $a[0], 'd' => $a[1]],
            'placevalue' => array_pad(array_map('intval', str_split(strrev((string) $a))), 4, 0),
            default => $a,
        };
    }

    private function solve(string $tool): void
    {
        $id = $this->postJson(route('lab.challenge', $tool))->assertOk()->json('id');
        $this->postJson(route('lab.check', $tool), ['id' => $id, 'answer' => $this->right($tool)])->assertOk()->assertJsonPath('ok', true);
    }

    /** ده‌ها چالش در هر پایه: جواب در محدوده‌ی ابزار است و خودِ بررسی آن را قبول می‌کند. */
    public function test_every_generated_challenge_is_solvable_with_its_tool(): void
    {
        foreach (array_keys(Lab::TOOLS) as $tool) {
            for ($g = 1; $g <= 6; $g++) {
                for ($i = 0; $i < 60; $i++) {
                    $c = Lab::challenge($tool, $g);
                    $a = $c['answer'];
                    $this->assertNotSame('', $c['hint'] . $c['why']);
                    if (isset($c['goal']['choices'])) {
                        $v = array_map('strval', array_column($c['goal']['choices'], 'v'));
                        $this->assertCount(4, array_unique($v));
                        $this->assertContains((string) $a, $v);
                    }
                    if ($tool === 'fraction') {
                        $this->assertTrue($a[1] <= 12 && $a[0] > 0 && $a[0] < $a[1]);
                    }
                    if ($tool === 'numberline') {
                        [$min, $max, $minor] = Lab::lineRange($g);
                        $s = $c['goal']['start'];
                        $this->assertTrue($a >= $min && $a <= $max && $s >= $min && $s <= $max && ($a - $min) % $minor === 0, "$g: {$c['prompt']}");
                    }
                    if ($tool === 'placevalue') {
                        $this->assertLessThanOrEqual($c['goal']['places'], strlen((string) $a));
                        $this->assertFalse(Lab::check($tool, $c, $c['goal']['start'])['ok']);
                    }
                    $given = match ($tool) {
                        'fraction' => ['n' => $a[0], 'd' => $a[1]],
                        'placevalue' => array_pad(array_map('intval', str_split(strrev((string) $a))), 4, 0),
                        default => $a,
                    };
                    $this->assertTrue(Lab::check($tool, $c, $given)['ok']);
                }
            }
        }
    }

    public function test_the_answer_never_reaches_the_browser_and_two_tries_end_the_challenge(): void
    {
        [, , $student] = $this->room();
        $this->actingAs($student);
        $r = $this->postJson(route('lab.challenge', 'fraction'))->assertOk();
        $this->assertEqualsCanonicalizing(['id', 'prompt', 'goal'], array_keys($r->json()));
        $id = $r->json('id');
        $bad = ['n' => 0, 'd' => 1];
        $this->postJson(route('lab.check', 'fraction'), ['id' => $id, 'answer' => $bad])->assertJsonPath('done', false)->assertJsonPath('answer', null)->assertJsonPath('why', null);
        $end = $this->postJson(route('lab.check', 'fraction'), ['id' => $id, 'answer' => $bad])->assertJsonPath('done', true);
        $this->assertNotEmpty($end->json('answer'));
        $this->assertNotEmpty($end->json('why'));
        // چالشِ بسته‌شده دیگر پذیرفته نمی‌شود
        $this->postJson(route('lab.check', 'fraction'), ['id' => $id, 'answer' => $bad])->assertStatus(409);
        $this->assertSame(0, LabRun::solvedToday($student->id, 'fraction'));
    }

    public function test_a_lab_mission_pays_only_after_enough_solved_challenges(): void
    {
        [$teacher, $classroom, $student] = $this->room();
        $m = Mission::create(['school_id' => $teacher->school_id, 'teacher_id' => $teacher->id, 'classroom_id' => $classroom->id, 'title' => 'کسر بساز', 'type' => 'lab',
            'tool' => 'fraction', 'question_count' => 2, 'pass_percent' => 60, 'xp_reward' => 20, 'is_active' => true, 'repeat_mode' => 'daily']);
        $this->actingAs($student);
        $this->get(route('lab', ['tool' => 'fraction', 'mission' => $m->id]))->assertOk()->assertInertia(fn ($p) => $p->component('Lab')->where('mission.need', 2)->where('mission.done', false));
        $this->solve('fraction');
        $this->solve('solar');
        $this->post(route('missions.claim', $m));
        $this->assertSame(0, MissionCompletion::where('mission_id', $m->id)->count());
        $this->solve('fraction');
        $this->post(route('missions.claim', $m));
        $this->post(route('missions.claim', $m));
        $this->assertSame(1, MissionCompletion::where('mission_id', $m->id)->count());
        $this->get(route('missions'))->assertInertia(fn ($p) => $p->where('missions.0.done_today', true));
    }

    public function test_the_teacher_must_choose_a_real_tool(): void
    {
        [$teacher, $classroom] = $this->room();
        $base = ['title' => 'آزمایشگاه', 'type' => 'lab', 'classroom_id' => $classroom->id, 'question_count' => 4, 'pass_percent' => 60, 'xp_reward' => 20, 'repeat_mode' => 'daily', 'is_active' => true];
        $this->actingAs($teacher);
        $this->post(route('teacher.missions.store'), $base)->assertSessionHasErrors('tool');
        $this->post(route('teacher.missions.store'), $base + ['tool' => 'rocket'])->assertSessionHasErrors('tool');
        $this->post(route('teacher.missions.store'), $base + ['tool' => 'placevalue'])->assertSessionHasNoErrors();
        $this->assertSame('placevalue', Mission::where('type', 'lab')->value('tool'));
        $this->get(route('lab', 'solids'))->assertOk()->assertInertia(fn ($p) => $p->where('isStudent', false));
        $this->postJson(route('lab.challenge', 'solids'))->assertOk();
        $this->assertSame(0, LabRun::count());
    }

    public function test_parents_and_guests_do_not_enter(): void
    {
        $this->seedRoles();
        $this->get('/lab')->assertRedirect();
        $this->actingAs($this->makeUser($this->makeSchool(), \App\Support\Roles::PARENT))->get('/lab')->assertForbidden();
    }
}
