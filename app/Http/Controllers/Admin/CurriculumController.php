<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CurriculumBook;
use App\Support\Levels;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** ادمین کل: مدیریت دروس/کتاب‌های هر پایه (سراسری). */
class CurriculumController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Admin/Curriculum', [
            'levels' => Levels::MAP,
            'books' => CurriculumBook::orderBy('sort')->get()
                ->map(fn ($b) => [
                    'id' => $b->id, 'level' => $b->level, 'grade' => $b->grade,
                    'name' => $b->name, 'icon' => $b->icon, 'is_active' => $b->is_active,
                ]),
            // فصل‌های سراسری، گروه‌بندی‌شده با «پایه|درس»
            'chapters' => \App\Models\CurriculumChapter::whereNull('school_id')->orderBy('number')->get()
                ->groupBy(fn ($c) => $c->grade . '|' . $c->subject)
                ->map(fn ($g) => $g->map(fn ($c) => [
                    'id' => $c->id, 'number' => $c->number, 'title' => $c->title,
                    'lessons' => implode('؛ ', (array) ($c->lessons ?? [])),
                ])->values()),
            // «تطبیق با فهرستِ کتاب» — فقط وقتی دکمه‌اش زده شود حساب می‌شود
            'compare' => Inertia::optional(fn () => app(\App\Services\ChapterSync::class)->compare(
                array_values(array_intersect((array) request('grades', []), Levels::allGrades()))
            )),
        ]);
    }

    /** اعمالِ تغییرهای تیک‌خورده‌ی یک کتاب از «تطبیق با فهرستِ کتاب». */
    public function sync(Request $request, \App\Services\ChapterSync $sync): RedirectResponse
    {
        $data = $request->validate([
            'grade' => ['required', \Illuminate\Validation\Rule::in(Levels::allGrades())],
            'subject' => ['required', 'string', 'max:80'],
            'keys' => ['required', 'array', 'min:1', 'max:120'],
            'keys.*' => ['string', 'max:24'],
        ]);
        $n = $sync->apply($data['grade'], $data['subject'], $data['keys']);

        return back()->with('flash', $n
            ? \App\Support\Jalali::fa((string) $n) . " تغییر در «{$data['subject']} {$data['grade']}» اعمال شد ✅"
            : 'چیزی برای تغییر نمانده بود.');
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'level' => ['required', 'string', 'max:30'],
            'grade' => ['required', 'string', 'max:30'],
            'name'  => ['required', 'string', 'max:60'],
            'icon'  => ['nullable', 'string', 'max:16'],
        ]);
        abort_unless(Levels::isValidLevel($data['level']) && in_array($data['grade'], Levels::grades($data['level']), true), 422);

        CurriculumBook::create($data + ['sort' => (CurriculumBook::where('grade', $data['grade'])->max('sort') ?? 0) + 1]);
        return back()->with('flash', "درس «{$data['name']}» اضافه شد ✅");
    }

    public function update(Request $request, CurriculumBook $curriculumBook): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'icon' => ['nullable', 'string', 'max:16'],
        ]);
        $curriculumBook->update($data);
        return back()->with('flash', 'درس به‌روزرسانی شد ✅');
    }

    public function destroy(CurriculumBook $curriculumBook): RedirectResponse
    {
        $curriculumBook->delete();
        return back()->with('flash', 'درس حذف شد.');
    }
}
