<?php

namespace App\Services;

use App\Models\EduGame;
use App\Models\EduGameAttempt;
use App\Models\LiveContest;
use App\Models\LiveContestAnswer;
use App\Models\OnlinePoll;
use App\Models\OnlineRoom;
use App\Models\SmartExam;
use App\Models\SmartExamAnswer;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * منبع‌های سؤال برای «آزمونِ کلاسی»: آزمون‌ها، بازی‌ها و مسابقه‌های زنده‌ی معلم،
 * و «اشتباه‌های پرتکرارِ این کلاس». همه به یک شکلِ مشترک برمی‌گردند:
 * {type, prompt, choices[{value,correct}], answer, explanation, media_url, bank_id, points, time_limit}.
 */
class ClassQuestionSources
{
    /** فهرستِ آزمون‌ها، بازی‌ها و مسابقه‌های این معلم (تازه‌ترین اول). */
    public function lists(User $teacher): array
    {
        $exams = SmartExam::withCount('questions')->where('teacher_id', $teacher->id)->whereNotIn('status', ['archived'])
            ->where('kind', '!=', 'class')->latest('id')->limit(80)->get(['id', 'title', 'kind', 'status', 'created_at']);
        // «آزمون‌های کلاسی»: قالب‌های ذخیره‌شده + آزمون‌هایی که سرِ کلاس ساخته و اجرا شده‌اند
        $class = SmartExam::withCount('questions')->where('teacher_id', $teacher->id)->where('kind', 'class')
            ->whereNotIn('status', ['archived'])->latest('updated_at')->latest('id')->limit(80)->get(['id', 'title', 'rules', 'created_at', 'updated_at']);
        $runs = \App\Models\OnlineExam::ready() && $class->isNotEmpty()
            ? \App\Models\OnlineExam::whereIn('smart_exam_id', $class->pluck('id'))->selectRaw('smart_exam_id, count(*) as n, max(created_at) as last')
                ->groupBy('smart_exam_id')->get()->keyBy('smart_exam_id') : collect();
        $games = EduGame::withCount('questions')->where('teacher_id', $teacher->id)->latest('id')->limit(80)->get(['id', 'title', 'status', 'created_at']);
        $contests = LiveContest::where('teacher_id', $teacher->id)->latest('id')->limit(80)->get(['id', 'title', 'questions', 'created_at']);
        $at = fn ($d) => $d ? \App\Support\Jalali::format($d) : null;

        return [
            'class' => $class->filter(fn ($e) => $e->questions_count > 0)->map(fn ($e) => ['id' => $e->id, 'title' => $e->title,
                'n' => $e->questions_count, 'at' => $at($e->updated_at ?? $e->created_at), 'saved' => ! empty($e->rules['saved']),
                'runs' => (int) ($runs[$e->id]->n ?? 0),
                'settings' => \App\Services\OnlineExamService::cleanSettings((array) ($e->rules['class'] ?? []))])
                // قالب‌های آماده (هنوز اجرانشده) اول
                ->sortBy(fn ($e) => $e['saved'] && ! $e['runs'] ? 0 : 1)->values(),
            'exams' => $exams->filter(fn ($e) => $e->questions_count > 0)->map(fn ($e) => ['id' => $e->id, 'title' => $e->title,
                'n' => $e->questions_count, 'kind' => $e->kind, 'status' => $e->status, 'at' => $at($e->created_at)])->values(),
            'games' => $games->filter(fn ($g) => $g->questions_count > 0)->map(fn ($g) => ['id' => $g->id, 'title' => $g->title,
                'n' => $g->questions_count, 'at' => $at($g->created_at)])->values(),
            'contests' => $contests->map(fn ($c) => ['id' => $c->id, 'title' => $c->title, 'n' => count($c->questions ?? []),
                'at' => $at($c->created_at)])->filter(fn ($c) => $c['n'] > 0)->values(),
        ];
    }

    /** سؤال‌های یک آزمون/بازی/مسابقه‌ی همین معلم، به شکلِ مشترک. */
    public function questions(User $teacher, string $kind, int $id): array
    {
        return match ($kind) {
            'exam' => SmartExam::with('questions')->where('teacher_id', $teacher->id)->findOrFail($id)->questions
                ->map(fn ($q) => $this->fromModel($q, 'exam'))->values()->all(),
            'game' => EduGame::with('questions')->where('teacher_id', $teacher->id)->findOrFail($id)->questions
                ->map(fn ($q) => $this->fromModel($q, 'game'))->filter()->values()->all(),
            'contest' => collect(LiveContest::where('teacher_id', $teacher->id)->findOrFail($id)->questions ?? [])
                ->map(fn ($q) => $this->fromContest($q))->filter()->values()->all(),
            default => abort(422),
        };
    }

    /** سؤالِ آزمون یا بازی → شکلِ مشترک («کوتاه‌پاسخِ» بازی = «جای خالی»). */
    public function fromModel(object $q, string $src): ?array
    {
        $type = $q->type === 'short' ? 'blank' : $q->type;
        if (! in_array($type, ['mc', 'tf', 'blank', 'desc'], true) || trim((string) $q->prompt) === '') {
            return null;
        }
        $answer = $q->answer;
        if (is_array($answer)) {
            $answer = $answer[0] ?? null;
        }
        if ($type === 'blank' && ($answer === null || $answer === '')) {
            $answer = collect($q->choices ?? [])->first(fn ($c) => ! empty($c['correct']))['value'] ?? ($q->choices[0]['value'] ?? null);
        }

        return [
            'type' => $type, 'prompt' => (string) $q->prompt,
            'choices' => in_array($type, ['mc', 'tf'], true)
                ? collect($q->choices ?? [])->map(fn ($c) => ['value' => (string) ($c['value'] ?? ''), 'correct' => ! empty($c['correct'])])->values()->all() : [],
            'answer' => $type === 'blank' ? (string) $answer : null,
            'explanation' => $q->explanation ?? null,
            'media_url' => \App\Support\QuestionMedia::url($q->media_path ?? null),
            'bank_id' => $q->bank_id ?? null, 'difficulty' => $q->difficulty ?? 'medium',
            'points' => $src === 'game' ? 1 : max(1, (int) ($q->points ?? 1)),
            'time_limit' => $q->time_limit ?? null, 'source' => 'manual',
        ];
    }

    /** سؤالِ مسابقه‌ی زنده: {prompt, choices[string], answer:int} → چندگزینه‌ای. */
    public function fromContest(array $q): ?array
    {
        $choices = collect($q['choices'] ?? [])->map(fn ($c) => is_array($c) ? (string) ($c['value'] ?? $c['text'] ?? '') : (string) $c)->values();
        $ans = isset($q['answer']) && is_numeric($q['answer']) ? (int) $q['answer'] : -1;
        if (trim((string) ($q['prompt'] ?? '')) === '' || $choices->count() < 2 || ! isset($choices[$ans])) {
            return null;
        }

        return ['type' => 'mc', 'prompt' => (string) $q['prompt'], 'answer' => null, 'explanation' => null, 'media_url' => null,
            'bank_id' => null, 'difficulty' => 'medium', 'points' => 1, 'time_limit' => null, 'source' => 'manual',
            'choices' => $choices->map(fn ($v, $k) => ['value' => $v, 'correct' => $k === $ans])->all()];
    }

    /**
     * «اشتباه‌های پرتکرارِ این کلاس»: سؤال‌هایی که دانش‌آموزانِ این کلاس در آزمون‌ها، بازی‌ها و مسابقه‌های
     * همین معلم، و سؤال‌های سریعِ کلاس‌های آنلاینش، اشتباه جواب داده‌اند — مرتب با تعدادِ بچه‌ها.
     *
     * @param  array<string>  $kinds  exam|game|contest|poll
     */
    public function mistakes(OnlineRoom $room, User $teacher, int $days = 30, array $kinds = ['exam', 'game', 'contest', 'poll']): array
    {
        $students = collect($room->audienceIds());
        if ($students->isEmpty()) {
            return [];
        }
        $since = now()->subDays(max(1, min(365, $days)));
        $names = User::whereIn('id', $students)->pluck('name', 'id');
        /** @var Collection<string, array> $agg */
        $agg = collect();
        $add = function (?array $q, int $student, string $src, string $title, $at) use (&$agg) {
            if (! $q) {
                return;
            }
            $key = $q['bank_id'] ? 'b' . $q['bank_id'] : 'p' . md5(mb_strtolower(preg_replace('/\s+/u', ' ', trim($q['prompt']))));
            $row = $agg->get($key) ?? ['key' => $key, 'q' => $q, 'students' => [], 'sources' => [], 'last' => null];
            $row['students'][$student] = true;
            $row['sources'][$src . ':' . $title] = ['kind' => $src, 'title' => $title];
            $row['last'] = max($row['last'] ?? 0, $at ? $at->getTimestamp() : 0);
            $agg->put($key, $row);
        };

        if (in_array('exam', $kinds, true)) {
            SmartExamAnswer::query()->where('correct', false)
                ->join('smart_exam_attempts as a', 'a.id', '=', 'smart_exam_answers.attempt_id')
                ->join('smart_exams as e', 'e.id', '=', 'a.smart_exam_id')
                ->where('e.teacher_id', $teacher->id)->whereIn('a.student_id', $students)->where('a.finished_at', '>=', $since)
                ->when(\App\Services\ShadowService::ready('smart_exam_attempts'), fn ($q) => $q->where('a.shadow', false))
                ->select('smart_exam_answers.question_id', 'smart_exam_answers.value', 'a.student_id', 'e.title', 'a.finished_at')->limit(5000)->get()
                // بی‌جواب (وقت تمام شد / رد شد) اشتباه حساب نشود
                ->filter(fn ($r) => trim((string) ((is_array($r->value) ? $r->value : (array) json_decode((string) $r->value, true))['value'] ?? '')) !== '')
                ->groupBy('question_id')->each(function ($rows, $qid) use ($add) {
                    $q = \App\Models\SmartExamQuestion::find($qid);
                    foreach ($rows as $r) {
                        $add($q ? $this->fromModel($q, 'exam') : null, (int) $r->student_id, 'exam', (string) $r->title, \Illuminate\Support\Carbon::parse($r->finished_at));
                    }
                });
        }
        if (in_array('game', $kinds, true)) {
            EduGameAttempt::with('game.questions')->whereIn('student_id', $students)->where('updated_at', '>=', $since)
                ->when(\App\Services\ShadowService::ready('edu_game_attempts'), fn ($q) => $q->where('shadow', false))
                ->whereHas('game', fn ($g) => $g->where('teacher_id', $teacher->id))->limit(2000)->get()
                ->each(function ($att) use ($add) {
                    $detail = (array) (($att->progress ?? [])['answers'] ?? []);
                    foreach ($att->game?->questions?->values() ?? [] as $i => $q) {
                        if (isset($detail[$i]) && ($detail[$i]['picked'] ?? null) !== null && empty($detail[$i]['correct'])) {
                            $add($this->fromModel($q, 'game'), (int) $att->student_id, 'game', (string) $att->game->title, $att->updated_at);
                        }
                    }
                });
        }
        if (in_array('contest', $kinds, true)) {
            $contests = LiveContest::where('teacher_id', $teacher->id)->where('updated_at', '>=', $since)->get(['id', 'title', 'questions', 'updated_at'])->keyBy('id');
            if ($contests->isNotEmpty()) {
                LiveContestAnswer::whereIn('live_contest_id', $contests->keys())->whereIn('student_id', $students)->where('correct', false)
                    ->limit(5000)->get()->each(function ($a) use ($add, $contests) {
                        $c = $contests[$a->live_contest_id];
                        $q = ($c->questions ?? [])[$a->q_index] ?? null;
                        $add($q ? $this->fromContest($q) : null, (int) $a->student_id, 'contest', (string) $c->title, $a->created_at ?? $c->updated_at);
                    });
            }
        }
        if (in_array('poll', $kinds, true)) {
            $rooms = OnlineRoom::where('teacher_id', $teacher->id)->pluck('title', 'id');
            $polls = OnlinePoll::whereIn('room_id', $rooms->keys())->whereNotNull('correct')->where('created_at', '>=', $since)->get()->keyBy('id');
            if ($polls->isNotEmpty()) {
                DB::table('online_poll_answers')->whereIn('poll_id', $polls->keys())->whereIn('user_id', $students)->get()
                    ->each(function ($a) use ($add, $polls, $rooms) {
                        $p = $polls[$a->poll_id];
                        if ((int) $a->choice === (int) $p->correct) {
                            return;
                        }
                        $add($this->fromContest(['prompt' => $p->question, 'choices' => $p->options, 'answer' => $p->correct]), (int) $a->user_id,
                            'poll', 'سؤالِ سریع — ' . ($rooms[$p->room_id] ?? ''), $p->created_at);
                    });
            }
        }

        return $agg->sortBy([fn ($a, $b) => count($b['students']) <=> count($a['students']), fn ($a, $b) => $b['last'] <=> $a['last']])
            ->take(60)->map(fn ($r) => $r['q'] + [
            'key' => $r['key'], 'wrong' => count($r['students']),
            'who' => collect(array_keys($r['students']))->map(fn ($id) => $names[$id] ?? '—')->values()->all(),
            'from' => array_values($r['sources']),
            'last' => $r['last'] ? \App\Support\Jalali::format(\Illuminate\Support\Carbon::createFromTimestamp($r['last'])) : null,
        ])->values()->all();
    }
}
