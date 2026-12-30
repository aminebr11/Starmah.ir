<?php

namespace Tests\Feature\Learning;

use App\Models\User;
use App\Models\XpEntry;
use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Concerns\BuildsSchool;
use Tests\TestCase;

/** «رتبه‌ی من»: هفته، ماه و کل، فقط میانِ هم‌کلاسی‌ها و بدونِ نامِ نفرهای پایین. */
class MyRankTest extends TestCase
{
    use BuildsSchool, RefreshDatabase;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        $this->seedRoles();
        Carbon::setTestNow(Carbon::parse('2026-12-30 10:00', 'Asia/Tehran'));   // چهارشنبه ۹ دی ۱۴۰۵، هفته‌ی ۱۵
    }

    private function xp(User $u, int $amount, string $at = '2026-12-28 09:00'): void
    {
        $e = XpEntry::create(['student_id' => $u->id, 'amount' => $amount, 'reason' => 'x', 'source_type' => 't', 'source_id' => ++$this->n]);
        XpEntry::whereKey($e->id)->update(['created_at' => $at]);
    }

    private function ranks(User $u): array
    {
        return $this->actingAs($u)->get('/my-rank')->assertOk()->viewData('page')['props']['ranks'];
    }

    private function kids(int $count): array
    {
        $school = $this->makeSchool();
        [$teacher, $classroom, $me] = $this->makeClass($school);
        $kids = [$me];
        for ($i = 1; $i < $count; $i++) {
            $kids[] = $this->addStudent($school, $classroom);
        }
        foreach ($kids as $i => $k) {
            $k->forceFill(['name' => "بچه‌ی شماره {$i}"])->save();
        }

        return [$school, $teacher, $classroom, $kids];
    }

    public function test_rank_for_each_week_each_month_and_overall(): void
    {
        [, , , [$me, $a, $b]] = $this->kids(3);
        // این هفته (شنبه ۵ دی): نفرِ ۲ · هفته‌ی پیش (آذر/دی): نفرِ ۳ · آبان: نفرِ ۱
        $this->xp($me, 50); $this->xp($a, 80);
        $this->xp($me, 10, '2026-12-19 00:00'); $this->xp($a, 20, '2026-12-25 23:59'); $this->xp($b, 30, '2026-12-20 12:00');
        $this->xp($me, 500, '2026-11-05 12:00'); $this->xp($me, -100, '2026-11-06 12:00');

        $r = $this->ranks($me);
        $this->assertCount(15, $r['weeks']);
        $w = end($r['weeks']);
        $this->assertSame(['2026-12-26', 2, 3, 50, 30, 1, true], [$w['key'], $w['rank'], $w['size'], $w['xp'], $w['gap'], $w['delta'], $w['current']]);
        $this->assertSame([3, 10, 10, false], [$r['weeks'][13]['rank'], $r['weeks'][13]['xp'], $r['weeks'][13]['gap'], $r['weeks'][13]['current']]);

        $this->assertSame(['مهر', 'آبان', 'آذر', 'دی'], array_column($r['months'], 'tick'));
        $this->assertNull($r['months'][0]['rank']);
        $this->assertSame([1, 400, null], [$r['months'][1]['rank'], $r['months'][1]['xp'], $r['months'][1]['gap']]);
        $this->assertSame([1, 460], [$r['total']['rank'], $r['total']['xp']]);
        $this->assertTrue(collect($r['weeks'])->firstWhere('key', '2026-10-31')['rank'] === 1);
    }

    public function test_equal_points_share_a_rank_and_no_points_means_no_rank(): void
    {
        [, , , [$me, $a, $b, $c, $d]] = $this->kids(5);
        $this->xp($a, 90); $this->xp($b, 40); $this->xp($c, 40); $this->xp($me, 40);

        $t = $this->ranks($me)['total'];
        $this->assertSame([2, 50], [$t['rank'], $t['gap']]);
        $this->assertSame([1, 2, 2], array_column($t['top'], 'rank'));
        $this->assertTrue($t['top'][1]['me'], 'در امتیازِ برابر، خودِ بچه روی سکو دیده شود');

        $none = $this->ranks($d);
        $this->assertNull($none['total']['rank']);
        $this->assertSame(40, $none['total']['gap']);
        $this->assertNull(end($none['weeks'])['delta']);
    }

    public function test_only_classmates_count_and_lower_names_never_reach_the_browser(): void
    {
        [$school, , , $kids] = $this->kids(6);
        foreach ($kids as $i => $k) {
            $this->xp($k, 600 - $i * 100);
        }
        [, , $other] = $this->makeClass($school);
        $this->xp($other, 9999);

        $r = $this->ranks($kids[4]);
        $this->assertSame([5, 6, 200, 100], [$r['total']['rank'], $r['total']['size'], $r['total']['xp'], $r['total']['gap']]);
        $json = json_encode($r, JSON_UNESCAPED_UNICODE);
        $this->assertStringContainsString($kids[0]->name, $json);
        foreach ([$kids[3], $kids[5], $other] as $hidden) {
            $this->assertStringNotContainsString($hidden->name, $json);
        }
    }

    public function test_student_without_class_and_other_roles(): void
    {
        $school = $this->makeSchool();
        $this->assertNull($this->ranks($this->makeUser($school, Roles::STUDENT))['classroom']);
        foreach ([Roles::TEACHER, Roles::PARENT] as $role) {
            $this->assertNotSame(200, $this->actingAs($this->makeUser($school, $role))->get('/my-rank')->status(), $role);
        }
    }
}
