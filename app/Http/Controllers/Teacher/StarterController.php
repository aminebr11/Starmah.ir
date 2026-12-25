<?php

namespace App\Http\Controllers\Teacher;

use App\Http\Controllers\Controller;
use App\Models\SmartQuestionBank;
use App\Support\BankAccess;
use App\Support\Curriculum;
use App\Support\Jalali;
use App\Support\StarterPack;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** «بسته‌ی آغازین»: معلم سؤال‌های پیشنهادی را می‌خواند، اصلاح می‌کند و فقط تأییدشده‌ها را به بانکِ خودش می‌برد. */
class StarterController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $grades = BankAccess::teacherGrades($user);
        $done = $this->approved($user);

        return Inertia::render('Teacher/Starter', [
            'grades' => $grades,
            'fresh' => array_values((array) $request->session()->get('starterIds', [])),
            'questions' => collect(StarterPack::questions())
                ->map(fn ($q) => collect($q)->except(['check', 'chapter_no', 'fp'])->all() + ['done' => $done[$q['key']] ?? null])->values(),
        ]);
    }

    public function approve(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:150'],
            'items.*.key' => ['required', 'string', 'size:16'],
            'items.*.prompt' => ['required', 'string', 'max:1000'],
            'items.*.choices' => ['required', 'array', 'min:2', 'max:6'],
            'items.*.choices.*.value' => ['required', 'string', 'max:200'],
            'items.*.choices.*.correct' => ['required', 'boolean'],
            'items.*.hint' => ['nullable', 'string', 'max:300'],
            'items.*.explanation' => ['nullable', 'string', 'max:1000'],
        ], ['items.required' => 'اول چند سؤال را انتخاب کنید.', 'items.min' => 'اول چند سؤال را انتخاب کنید.']);

        $user = $request->user();
        $pack = collect(StarterPack::questions())->keyBy('key');
        $done = $this->approved($user);
        $ids = [];
        foreach ($data['items'] as $it) {
            $src = $pack[$it['key']] ?? null;
            $choices = BankAccess::cleanChoices($it['choices']);
            abort_if(! $src || collect($choices)->where('correct', true)->count() !== 1, 422, 'هر سؤال باید دقیقاً یک جوابِ درست داشته باشد.');
            if (isset($done[$it['key']])) {
                $ids[] = $done[$it['key']];

                continue;
            }
            shuffle($choices); // جوابِ درست همیشه گزینه‌ی اول نباشد
            $ch = StarterPack::chapterFor($src);
            $id = BankAccess::autosave($user, [
                'type' => 'mc', 'prompt' => $it['prompt'], 'choices' => $choices, 'hint' => $it['hint'] ?? null,
                'explanation' => $it['explanation'] ?? null, 'difficulty' => $src['difficulty'], 'topic' => $src['topic'], 'source' => 'starter',
            ], ['grade' => $src['grade'], 'subject' => $src['subject'], 'chapter_id' => $ch?->id, 'chapter' => $ch?->label(), 'count_use' => false]);
            if ($id) {
                $ids[] = $id;
                $row = SmartQuestionBank::withoutGlobalScopes()->find($id);
                if ($row && $row->teacher_id === $user->id) {
                    $row->update(['approval' => 'approved', 'tags' => mb_substr(trim($row->tags . ',' . StarterPack::TAG . $it['key'], ','), 0, 250)]);
                }
            }
        }

        return back()->with('flash', Jalali::fa((string) count($ids)) . ' سؤال تأیید شد و به بانکِ شما رفت ✅')->with('starterIds', $ids);
    }

    /** @return array<string,int> کلیدِ سؤال → شناسه‌اش در بانکی که این معلم می‌بیند */
    private function approved($user): array
    {
        // عینِ همان متن (مثلاً همکارِ همین مدرسه قبلاً تأیید کرده) یا نسخه‌ای که خودِ معلم اصلاح کرده
        $keys = collect(StarterPack::questions())->pluck('key', 'fp');
        $out = BankAccess::visibleQuery($user)->whereIn('fingerprint', $keys->keys())->pluck('id', 'fingerprint')
            ->mapWithKeys(fn ($id, $fp) => [$keys[$fp] => $id])->all();
        $rows = SmartQuestionBank::withoutGlobalScopes()->where('teacher_id', $user->id)->where('tags', 'like', '%' . StarterPack::TAG . '%')->get(['id', 'tags']);
        foreach ($rows as $r) {
            foreach (explode(',', (string) $r->tags) as $t) {
                if (str_starts_with($t, StarterPack::TAG)) {
                    $out[substr($t, strlen(StarterPack::TAG))] = $r->id;
                }
            }
        }

        return $out;
    }
}
