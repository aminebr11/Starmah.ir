<?php

namespace Tests\Feature\Learning;

use App\Models\CurriculumChapter;
use App\Models\Mission;
use App\Models\SmartQuestionBank;
use App\Models\Theme;
use App\Support\BankAccess;
use App\Support\StarterPack;
use Database\Seeders\CurriculumChapterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSchool;
use Tests\TestCase;

/** فصل‌های پیشنهادی، بسته‌ی سؤالِ آغازین (با تأییدِ معلم) و مثالِ حل‌شده. */
class StarterContentTest extends TestCase
{
    use BuildsSchool, RefreshDatabase;

    public function test_chapters_fill_only_empty_books_and_never_duplicate(): void
    {
        CurriculumChapter::whereNull('school_id')->delete();
        (new CurriculumChapterSeeder)->run();
        $n = CurriculumChapter::whereNull('school_id')->count();
        $this->assertGreaterThan(200, $n);
        // مدیر یک عنوان را اصلاح و یک فصل را حذف کرده → اجرای دوباره دست نمی‌زند
        $c = CurriculumChapter::where('grade', 'پنجم')->where('subject', 'ریاضی')->where('number', 2)->firstOrFail();
        $c->update(['title' => 'کسرِ من']);
        CurriculumChapter::where('grade', 'پنجم')->where('subject', 'ریاضی')->where('number', 7)->delete();
        (new CurriculumChapterSeeder)->run();
        $this->assertSame($n - 1, CurriculumChapter::whereNull('school_id')->count());
        $this->assertSame('کسرِ من', $c->fresh()->title);
    }

    /** جواب‌های حساب‌کردنی با محاسبه سنجیده می‌شوند؛ هیچ گزینه‌ی غلطی برابرِ جواب نیست. */
    public function test_starter_answers_are_right(): void
    {
        $checked = 0;
        $keys = [];
        foreach (StarterPack::questions() as $q) {
            $values = array_column($q['choices'], 'value');
            $this->assertCount(4, array_unique($values), $q['prompt']);
            $this->assertNotSame('', $q['hint']);
            $this->assertNotSame('', $q['explanation']);
            $this->assertLessThanOrEqual(200, max(array_map('mb_strlen', $values)));
            $keys[] = $q['key'];
            if (! $q['check']) {
                continue;
            }
            $this->assertMatchesRegularExpression('/^[\d+\-*\/%().,a-z]+$/', $q['check']);
            $want = eval('return ' . $q['check'] . ';');
            $this->assertEqualsWithDelta($want, $this->num($values[0]), 1e-9, $q['prompt']);
            foreach (array_slice($values, 1) as $v) {
                if (($x = $this->num($v)) !== null) {
                    $this->assertGreaterThan(1e-9, abs($x - $want), $q['prompt'] . ' ← ' . $v);
                }
            }
            $checked++;
        }
        $this->assertSame(count($keys), count(array_unique($keys)));
        $this->assertGreaterThan(50, $checked);
        foreach (['اول', 'دوم', 'سوم', 'چهارم', 'پنجم', 'ششم'] as $g) {
            $this->assertNotEmpty(StarterPack::examples([$g]), $g);
        }
    }

    private function num(string $s): ?float
    {
        $s = str_replace('٬', '', strtr($s, array_combine(['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹', '٫'], [...range(0, 9), '.'])));
        if (preg_match('/^(?:(\d+) و )?(\d+)\/(\d+)$/u', $s, $m)) {
            return (int) $m[1] + $m[2] / $m[3];
        }

        return is_numeric($s) ? (float) $s : null;
    }

    public function test_nothing_reaches_the_bank_until_a_teacher_approves(): void
    {
        $this->seedRoles();
        [$teacher, $classroom, $student] = $this->makeClass($this->makeSchool());
        $this->assertSame(0, BankAccess::visibleQuery($teacher)->where('source', 'starter')->count());
        $this->actingAs($student)->get(route('teacher.starter'))->assertForbidden();
        $page = $this->actingAs($teacher)->get(route('teacher.starter'))->assertOk()->viewData('page')['props'];
        $this->assertCount(count(StarterPack::questions()), $page['questions']);
        $this->assertNull(collect($page['questions'])->firstWhere('done', '!=', null));

        $two = array_slice(array_values(array_filter(StarterPack::questions(), fn ($q) => $q['grade'] === 'چهارم' && $q['subject'] === 'ریاضی')), 1, 2);
        $items = array_map(fn ($q) => ['key' => $q['key'], 'prompt' => $q['prompt'], 'choices' => $q['choices'], 'hint' => $q['hint'], 'explanation' => $q['explanation']], $two);
        $items[1]['prompt'] = 'متنِ اصلاح‌شده‌ی معلم؟';
        $this->post(route('teacher.starter.approve'), ['items' => $items])->assertSessionHasNoErrors();
        $rows = SmartQuestionBank::withoutGlobalScopes()->where('source', 'starter')->orderBy('id')->get();
        $this->assertCount(2, $rows);
        $this->assertSame($teacher->id, $rows[0]->teacher_id);
        $this->assertSame('approved', $rows[0]->approval);
        $this->assertNotNull($rows[0]->hint);
        $this->assertSame($two[0]['choices'][0]['value'], collect($rows[0]->choices)->firstWhere('correct', true)['value']);
        $this->assertNotNull($rows[0]->chapter_id, 'به فصلِ کتاب وصل شد');

        // دوباره‌زدن سؤالِ تکراری نمی‌سازد؛ نسخه‌ی اصلاح‌شده هم «در بانک» دیده می‌شود
        $this->post(route('teacher.starter.approve'), ['items' => $items]);
        $this->assertSame(2, SmartQuestionBank::withoutGlobalScopes()->where('source', 'starter')->count());
        $page = $this->get(route('teacher.starter'))->viewData('page')['props'];
        $this->assertSame(2, collect($page['questions'])->whereNotNull('done')->count());

        // دو جوابِ درست یا کلیدِ ساختگی پذیرفته نمی‌شود
        $bad = $items[0];
        $bad['choices'][1]['correct'] = true;
        $this->post(route('teacher.starter.approve'), ['items' => [$bad]])->assertStatus(422);
        $this->post(route('teacher.starter.approve'), ['items' => [['key' => str_repeat('0', 16)] + $items[0]]])->assertStatus(422);
        $this->get(route('teacher.missions', ['pick' => $rows->pluck('id')->implode(',') . ',99999']))
            ->assertInertia(fn ($p) => $p->where('pickIds', $rows->pluck('id')->all()));
    }

    public function test_mission_shows_worked_example_first(): void
    {
        $this->seedRoles();
        [$teacher, $classroom, $student] = $this->makeClass($this->makeSchool());
        $student->update(['theme_id' => Theme::firstOrCreate(['key' => 'stars'], ['name' => 'ستاره‌ها', 'skin' => [], 'narrative' => []])->id]);
        $this->makeQuestions($teacher, 3);
        $base = ['title' => 'با مثال', 'type' => 'quiz', 'question_count' => 3, 'xp_reward' => 10, 'pass_percent' => 50, 'repeat_mode' => 'daily', 'is_active' => true];
        $this->actingAs($teacher)->post(route('teacher.missions.store'), $base + ['example' => ['prompt' => '۳ + ۴؟', 'steps' => ['از ۳ شروع کن.', '', '۴ تا بشمار.'], 'answer' => '۷']])->assertSessionHasNoErrors();
        $m = Mission::latest('id')->firstOrFail();
        $this->assertSame(['prompt' => '۳ + ۴؟', 'steps' => ['از ۳ شروع کن.', '۴ تا بشمار.'], 'answer' => '۷'], $m->example);
        $this->actingAs($student)->get(route('missions.play', $m))->assertInertia(fn ($p) => $p->where('mission.example.answer', '۷'));
        // مثالِ نیمه‌کاره ذخیره نمی‌شود
        $this->actingAs($teacher)->put(route('teacher.missions.update', $m), $base + ['example' => ['prompt' => '', 'steps' => ['x'], 'answer' => '']])->assertSessionHasNoErrors();
        $this->assertNull($m->fresh()->example);
    }
}
