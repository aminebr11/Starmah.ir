<?php

namespace Tests\Feature\Admin;

use App\Models\CurriculumChapter;
use App\Models\SmartQuestionBank;
use App\Services\ChapterSync;
use App\Support\Roles;
use Database\Seeders\CurriculumChapterSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSchool;
use Tests\TestCase;

/** فصل‌های چهارم و پنجم از روی کتابِ رسمی و «تطبیق با فهرستِ کتاب». */
class ChapterSyncTest extends TestCase
{
    use BuildsSchool, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\CurriculumBookSeeder::class);
    }

    private function rows(string $g, string $s)
    {
        return CurriculumChapter::whereNull('school_id')->where('grade', $g)->where('subject', $s)->orderBy('number');
    }

    public function test_official_lists_are_seeded(): void
    {
        $this->assertSame(16, $this->rows('چهارم', 'قرآن')->count());
        $this->assertSame(13, $this->rows('پنجم', 'قرآن')->count());
        $this->assertSame('کشور ما چگونه اداره می‌شود؟', last($this->rows('پنجم', 'مطالعات اجتماعی')->where('number', 2)->first()->lessons));
        $this->assertSame(0, CurriculumChapter::whereRaw('length(title) = 0')->count());
        $all = app(ChapterSync::class)->compare(['چهارم', 'پنجم']);
        $this->assertGreaterThanOrEqual(12, count($all));
        foreach ($all as $b) {
            $this->assertSame([], $b['changes'], $b['grade'] . ' ' . $b['subject']);
        }
    }

    public function test_seeder_corrects_only_our_own_untouched_text(): void
    {
        $ours = $this->rows('پنجم', 'هدیه‌های آسمانی')->where('number', 3)->first();
        $ours->update(['title' => 'درس سوم (عنوان را از کتاب بنویسید)', 'lessons' => null]);
        $edited = $this->rows('پنجم', 'مطالعات اجتماعی')->where('number', 2)->first();
        $edited->update(['lessons' => ['جمعیت ایران', 'درسِ خودم']]);
        $n = CurriculumChapter::count();
        (new CurriculumChapterSeeder)->run();
        $this->assertSame($n, CurriculumChapter::count());
        $this->assertSame('بانویی که یک سوره‌ی قرآن به نام اوست', $ours->fresh()->title);
        $this->assertSame(['جمعیت ایران', 'درسِ خودم'], $edited->fresh()->lessons);
    }

    public function test_compare_and_apply_keep_ids_and_never_delete(): void
    {
        $this->seedRoles();
        $admin = $this->makeUser(null, Roles::SUPER_ADMIN);
        $two = $this->rows('پنجم', 'ریاضی')->where('number', 2)->first();
        $two->update(['title' => 'فصلِ من']);
        $three = $this->rows('پنجم', 'ریاضی')->where('number', 3)->first();
        $three->update(['number' => 5]);
        $this->rows('پنجم', 'ریاضی')->where('title', 'آمار و احتمال')->delete();
        $extra = CurriculumChapter::create(['grade' => 'پنجم', 'subject' => 'ریاضی', 'number' => 20, 'title' => 'اضافه', 'level' => 'دبستان']);
        SmartQuestionBank::forceCreate(['school_id' => null, 'teacher_id' => $admin->id, 'chapter_id' => $two->id, 'grade' => 'پنجم', 'subject' => 'ریاضی',
            'type' => 'mc', 'prompt' => 'س', 'choices' => [], 'fingerprint' => 'x']);

        $this->actingAs($admin)->get(route('admin.curriculum'))->assertOk()->assertInertia(fn ($p) => $p->missing('compare'));
        $c = collect(app(ChapterSync::class)->compare(['پنجم'])[0]['changes']);
        $this->assertEqualsCanonicalizing(['rename', 'fix', 'add', 'extra'], $c->pluck('kind')->all());
        $this->assertFalse($c->firstWhere('kind', 'rename')['safe']);
        $this->assertSame(1, $c->firstWhere('kind', 'rename')['used']);

        $keys = $c->pluck('key')->all();
        $this->actingAs($admin)->post(route('admin.curriculum.sync'), ['grade' => 'پنجم', 'subject' => 'ریاضی', 'keys' => $keys])->assertSessionHasNoErrors();
        $this->assertSame('کسر', $two->fresh()->title);
        $this->assertSame(3, $three->fresh()->number);
        $this->assertFalse($extra->fresh()->is_active);
        $this->assertSame([], app(ChapterSync::class)->compare(['پنجم'])[0]['changes']);

        $teacher = $this->makeUser(null, Roles::TEACHER);
        $this->actingAs($teacher)->post(route('admin.curriculum.sync'), ['grade' => 'پنجم', 'subject' => 'ریاضی', 'keys' => ['n1']])->assertForbidden();
    }
}
