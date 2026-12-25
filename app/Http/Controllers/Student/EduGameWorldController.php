<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\EduGame;
use App\Models\EduGameAttempt;
use App\Models\User;
use App\Services\GamificationService;
use App\Support\Jalali;
use App\Support\LevelConfig;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

/** «دنیای بازی‌های آموزشی» — صفحه‌ی دانش‌آموز + اجرای بازی. */
class EduGameWorldController extends Controller
{
    /** بازی‌هایی که برای این دانش‌آموز در دسترس‌اند (بدون فیلترِ وضعیت). */
    private function baseQuery(User $user)
    {
        $teacherIds = $user->classrooms()->with('teacher')->get()->pluck('teacher_id')->filter()->unique();
        return EduGame::whereIn('teacher_id', $teacherIds)
            ->where('status', 'published')
            ->with(['template', 'theme', 'targets'])
            ->withCount('questions');
    }

    private function targeted(EduGame $g, User $user): bool
    {
        if ($g->targets->isEmpty()) return true; // همه‌ی دانش‌آموزانِ کلاس
        return $g->targets->contains(fn ($t) => $t->student_id === $user->id)
            || $g->targets->contains(fn ($t) => $t->theme_id && $t->theme_id === $user->theme_id);
    }

    public function world(Request $request): Response
    {
        $user = $request->user();

        // ورود به دنیای بازی‌ها = خوانده‌شدن اعلان‌های «بازی جدید»
        \Illuminate\Support\Facades\DB::table('announcement_recipients')
            ->where('user_id', $user->id)->whereNull('read_at')
            ->whereIn('announcement_id', \App\Models\Announcement::where('title', 'like', '🎮%')->pluck('id'))
            ->update(['read_at' => now()]);

        $games = $this->baseQuery($user)->latest()->get()->filter(fn ($g) => $this->targeted($g, $user));

        $attempts = EduGameAttempt::where('student_id', $user->id)
            ->whereIn('edu_game_id', $games->pluck('id'))->get()->keyBy('edu_game_id');

        $cards = $games->map(function ($g) use ($attempts, $user) {
            $att = $attempts->get($g->id);
            $live = $g->isLive();
            $status = ! $live ? 'locked'
                : ($att && $att->status === 'completed' ? 'done'
                    : ($att ? 'in_progress' : 'new'));
            return [
                'id' => $g->id, 'title' => $g->title, 'desc' => $g->description,
                'template' => optional($g->template)->name, 'icon' => optional($g->template)->icon ?? '🎮',
                'subject' => $g->subject, 'grade' => $g->grade, 'difficulty' => $g->difficulty,
                'theme' => optional($g->theme)->name, 'theme_emoji' => optional($g->theme)->emoji,
                'teacher' => optional($g->teacher)->name,
                'cover' => $g->cover_path ? Storage::disk('public')->url($g->cover_path) : null,
                'questions' => $g->questions_count,
                'maxPoints' => (int) $g->questions()->sum('points'),
                'status' => $status,
                'score' => $att?->score,
                'lockReason' => ! $live && $g->publish_at && now()->lessThan($g->publish_at)
                    ? 'انتشار: ' . Jalali::format($g->publish_at, true)
                    : (! $live ? 'به‌زودی' : null),
                'when' => $g->publish_at ? Jalali::format($g->publish_at, true) : null,
                'published' => $g->publishedOnJalali(),
            ];
        })->values();

        // پروفایل + امتیاز + مدال‌ها + نقشه‌ی جزیره‌ها
        $xp = $user->totalXp();

        return Inertia::render('Student/GameWorld', [
            'me' => [
                'name' => $user->name, 'xp' => $xp,
                'level' => LevelConfig::levelOf($xp, LevelConfig::xpPerLevel($user->school_id)),
                'badges' => $user->badges()->count(),
            ],
            'islands' => \App\Support\Islands::for($user),
            'cards' => $cards,
            'stats' => [
                'active' => $cards->whereIn('status', ['new', 'in_progress'])->count(),
                'done' => $cards->where('status', 'done')->count(),
                'locked' => $cards->where('status', 'locked')->count(),
            ],
        ]);
    }

    public function play(Request $request, EduGame $eduGame): Response|RedirectResponse
    {
        $user = $request->user();
        $eduGame->load(['template', 'theme', 'targets', 'questions']);
        abort_unless($this->canAccess($eduGame, $user), 403);
        if (! $eduGame->isLive()) {
            return redirect()->route('gameworld')->with('flash', 'این بازی هنوز در دسترس نیست.');
        }

        $att = EduGameAttempt::firstOrCreate(
            ['edu_game_id' => $eduGame->id, 'student_id' => $user->id],
            ['max_score' => (int) $eduGame->questions->sum('points')]
        );

        return Inertia::render('Student/GamePlayer', [
            'game' => [
                'id' => $eduGame->id, 'title' => $eduGame->title, 'desc' => $eduGame->description,
                'template' => $eduGame->template_key, 'template_name' => optional($eduGame->template)->name,
                'board_html' => optional($eduGame->template)->board_html,
                'board_css' => optional($eduGame->template)->board_css,
                'difficulty' => $eduGame->difficulty,
                'rules' => $eduGame->rules ?? [],
                'theme' => $eduGame->theme ? [
                    'name' => $eduGame->theme->name, 'emoji' => $eduGame->theme->emoji,
                    'skin' => $eduGame->theme->skin,
                ] : null,
                'questions' => $eduGame->questions->map(fn ($q, $i) => [
                    'i' => $i, 'type' => $q->type, 'prompt' => $q->prompt,
                    'media' => \App\Support\QuestionMedia::url($q->media_path),
                    'choices' => collect($q->choices ?? [])->map(fn ($c) => [
                        'value' => $c['value'] ?? '', 'correct' => (bool) ($c['correct'] ?? false),
                    ])->values(),
                    'hint1' => $q->hint1, 'hint2' => $q->hint2,
                    'explanation' => $q->explanation, 'points' => $q->points,
                ])->values(),
            ],
            'attempt' => [
                'status' => $att->status, 'progress' => $att->progress ?? [],
                'score' => $att->score,
            ],
        ]);
    }

    /** ذخیره‌ی پیشرفت (ادامه‌دادن بعدی) — بدون پایان. */
    public function progress(Request $request, EduGame $eduGame): RedirectResponse
    {
        $user = $request->user();
        abort_unless($this->canAccess($eduGame, $user), 403);
        $data = $request->validate([
            'progress' => ['required', 'array'],
            'hints_used' => ['nullable', 'integer', 'min:0'],
        ]);
        EduGameAttempt::where('edu_game_id', $eduGame->id)->where('student_id', $user->id)
            ->update(['progress' => $data['progress'], 'hints_used' => $data['hints_used'] ?? 0]);
        return back();
    }

    /** پایان بازی: امتیازدهیِ معتبرِ سمت سرور + XP (یک‌بار). */
    public function finish(Request $request, EduGame $eduGame, GamificationService $game): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        $user = $request->user();
        $eduGame->load('questions');
        abort_unless($this->canAccess($eduGame, $user), 403);

        $data = $request->validate([
            'answers' => ['required', 'array'],       // { i: choiceIndex }
            'tries' => ['nullable', 'array'],         // { i: 1|2 } — ۲ یعنی در فرصتِ دوم جواب داده
            'practice' => ['nullable', 'array'],      // سؤال‌هایی که بعد از تمام‌شدنِ جان‌ها و بی‌امتیاز جواب داده شد
            'practice.*' => ['integer'],
            'hints_used' => ['nullable', 'integer', 'min:0'],
            'duration_sec' => ['nullable', 'integer', 'min:0'],
        ]);

        // امتیازدهیِ authoritative از روی دیتابیس
        $score = 0; $max = 0; $detail = [];
        $practice = array_flip(array_map('intval', $data['practice'] ?? []));
        foreach ($eduGame->questions->values() as $i => $q) {
            $max += $q->points;
            $correctIdx = collect($q->choices ?? [])->search(fn ($c) => ! empty($c['correct']));
            $picked = $data['answers'][$i] ?? null;
            // سؤالِ بی‌پاسخ (مثلاً جان‌ها تمام شد و بازی زودتر بسته شد) درست حساب نمی‌شود؛
            // قبلاً «بی‌پاسخ» به گزینه‌ی ۰ تبدیل می‌شد و اگر پاسخِ درست گزینه‌ی اول بود، امتیاز می‌گرفت.
            $answered = $picked !== null && $picked !== '' && is_numeric($picked);
            $ok = $answered && $correctIdx !== false && (int) $picked === (int) $correctIdx;
            $second = is_numeric($data['tries'][$i] ?? null) && (int) $data['tries'][$i] > 1;
            $drill = isset($practice[$i]);
            // فرصتِ دوم نصفِ امتیاز دارد؛ تمرینِ بعد از تمام‌شدنِ جان‌ها امتیاز ندارد
            if ($ok && ! $drill) $score += $second ? intdiv((int) $q->points, 2) : $q->points;
            $detail[$i] = ['picked' => $answered ? (int) $picked : null, 'correct' => $ok] + ($second ? ['second' => true] : []) + ($drill ? ['practice' => true] : []);
        }

        return GamificationService::oneAtATime($user->id, fn () => $this->finishOnce($request, $eduGame, $user, $data, $game, $score, $max, $detail));
    }

    private function finishOnce(Request $request, EduGame $eduGame, User $user, array $data, GamificationService $game, int $score, int $max, array $detail): RedirectResponse|\Illuminate\Http\JsonResponse
    {
        $att = EduGameAttempt::firstOrCreate(
            ['edu_game_id' => $eduGame->id, 'student_id' => $user->id],
            ['max_score' => $max]
        );
        $firstCompletion = $att->status !== 'completed';
        // «👻 ثبت نشود»: نتیجه برای خودش عادی، ولی بی‌امتیاز، بی‌مرور و بی‌یادآوری
        if ($firstCompletion) {
            // علامتی که بعد از شروعِ بازی گذاشته شده هم حساب شود
            \App\Services\ShadowService::stamp($att, (int) $eduGame->teacher_id, 'game');
        }
        $shadow = \App\Services\ShadowService::is($att);
        $record = $firstCompletion && ! $shadow;
        $bestScore = max((int) $att->score, $score); // تلاشِ تازه هنوز score ندارد (null) — max(null, 0) خودش null می‌شد

        $att->update([
            'score' => $bestScore, 'max_score' => $max,
            'progress' => ['answers' => $detail],
            'status' => 'completed', 'hints_used' => $data['hints_used'] ?? $att->hints_used ?? 0,
            'duration_sec' => $data['duration_sec'] ?? $att->duration_sec ?? 0,
            'completed_at' => now(),
        ]);

        // زمان‌بندیِ مرورِ فاصله‌دار — فقط بارِ اول (بازی پاسخ‌ها را به مرورگر می‌فرستد، تکرار شاهدِ واقعی نیست)
        $objOf = [];
        if ($record) {
            rescue(function () use ($eduGame, $detail, $user, $att, &$objOf) {
                if (! \App\Services\LearningService::bankReady()) {
                    return;
                }
                $objectiveOf = \App\Models\SmartQuestionBank::withoutGlobalScopes()
                    ->whereIn('id', $eduGame->questions->pluck('bank_id')->filter()->unique())->pluck('objective_id', 'id');
                $events = [];
                foreach ($eduGame->questions->values() as $i => $q) {
                    $oid = \App\Support\Objectives::forQuestion($eduGame, $q, $q->bank_id ? ($objectiveOf[$q->bank_id] ?? null) : null);
                    $objOf[$i] = $oid;
                    if ($oid && isset($detail[$i]) && $detail[$i]['picked'] !== null) {
                        $events[] = ['objective_id' => $oid, 'bank_id' => $q->bank_id,
                            // «بلد بود» فقط وقتی که بارِ اول درست زده باشد
                            'correct' => $detail[$i]['correct'] && empty($detail[$i]['second'])];
                    }
                }
                app(\App\Services\LearningService::class)->record($user, $events, 'game', $att->id, false);
            }, null, true);
        }

        // XP فقط بار اولِ تکمیل (idempotent با منبعِ Attempt)
        $gotXp = 0;
        if ($record && $bestScore > 0) {
            // قاعده‌ی امتیازِ مدرسه (ضریب یا خاموش)
            $gotXp = (int) $game->awardRule('edu_game', $user, $bestScore, '🎮 بازی — ' . $eduGame->title,
                $eduGame->teacher, EduGameAttempt::class, $att->id)?->amount;
        }

        // یادآوریِ جبرانی برای سؤال‌هایی که اشتباه زده (فقط بارِ اول که امتیاز داده می‌شود)
        $remedial = 0;
        if ($record) {
            $remedial = (int) rescue(function () use ($eduGame, $detail, $objOf, $user, $att) {
                $items = [];
                foreach ($eduGame->questions->values() as $i => $q) {
                    // فقط سؤالی که دیده و اشتباه جواب داده (نه سؤال‌هایی که بعد از تمام‌شدنِ جان‌ها نرسید)
                    if (isset($detail[$i]) && $detail[$i]['picked'] !== null && ! $detail[$i]['correct']) {
                        $items[] = ['q_key' => $q->bank_id ? 'b' . $q->bank_id : 'g' . $q->id, 'bank_id' => $q->bank_id,
                            'objective_id' => $objOf[$i] ?? null, 'question' => \App\Services\RemediationService::snapshot($q),
                            'lost_xp' => max(1, (int) $q->points)];
                    }
                }

                return app(\App\Services\RemediationService::class)->create($user, 'game', $att->id, $eduGame->id, $eduGame->title, $eduGame->teacher_id, $items);
            }, 0, true);
        }

        $fa = fn ($n) => \App\Support\Jalali::fa((string) $n);
        $correctCount = collect($detail)->where('correct', true)->count();
        $total = $eduGame->questions->count();
        $reviewNote = $remedial ? ' — 🔁 برای ' . $fa($remedial) . ' اشتباه، مرور ساخته شد (منوی «مرورِ اشتباه‌های من»)' : '';
        $head = $correctCount === 0 ? 'این بار پاسخِ درستی نبود 💪' : ($total && $correctCount / $total >= 0.5 ? 'آفرین!' : 'خوب بود!');

        if ($shadow) {
            return $this->savedMessage($request, "{$head} {$fa($correctCount)} از {$fa($total)} درست");
        }

        return $this->savedMessage($request, $firstCompletion
            ? "{$head} {$fa($correctCount)} از {$fa($total)} درست — " . ($gotXp > 0 ? '+' . $fa($gotXp) . ' امتیاز' . ($correctCount / max(1, $total) >= 0.5 ? ' 🎉' : '') : 'امتیازی نگرفتی') . $reviewNote
            : "دوباره بازی کردی؛ بهترین نتیجه‌ات ثبت است ({$fa($correctCount)} از {$fa($total)}).");
    }

    private function canAccess(EduGame $game, User $user): bool
    {
        $teaches = $user->classrooms()->whereHas('teacher', fn ($q) => $q->where('users.id', $game->teacher_id))->exists();
        if (! $teaches) return false;
        $game->relationLoaded('targets') || $game->load('targets');
        return $this->targeted($game, $user);
    }
}
