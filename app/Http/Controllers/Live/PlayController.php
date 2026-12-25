<?php

namespace App\Http\Controllers\Live;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Teacher\LiveContestController;
use App\Models\LiveContest;
use App\Models\LiveContestAnswer;
use App\Models\LiveContestPlayer;
use App\Support\Jalali;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** دانش‌آموز: «🏆 مسابقه‌ی زنده» با گوشی یا تبلت. */
class PlayController extends Controller
{
    private function allowed(Request $request, LiveContest $contest): void
    {
        abort_unless($contest->phase !== 'draft' && LiveContest::forStudent($request->user())->whereKey($contest->id)->exists(), 403);
    }

    public function index(Request $request): Response
    {
        $user = $request->user();
        $list = LiveContest::ready() ? LiveContest::forStudent($user)->latest()->limit(30)->get() : collect();
        // سرِ ساعت شروع شود / نیمه‌کاره‌ها تمام شوند، حتی اگر کسی هنوز وارد نشده باشد
        $list->filter(fn ($c) => $c->phase !== 'end')->each(fn ($c) => rescue(fn () => $c->tick(), null, false));
        $mine = LiveContestPlayer::where('student_id', $user->id)->whereIn('live_contest_id', $list->pluck('id'))->get()->keyBy('live_contest_id');

        $history = \App\Models\LiveContestResult::ready()
            ? \App\Models\LiveContestResult::where('student_id', $user->id)->with('contest:id,title')->latest('finished_at')->limit(50)->get()
                ->map(fn ($r) => [
                    'id' => $r->id, 'contest' => $r->live_contest_id, 'title' => $r->contest?->title ?? 'مسابقه', 'round' => $r->round,
                    'date' => $r->finished_at ? Jalali::format($r->finished_at, true) . ' ' . Jalali::fa($r->finished_at->format('H:i')) : null,
                    'rank' => $r->rank, 'players' => $r->players, 'score' => $r->score, 'correct' => $r->correct, 'total' => $r->total,
                    'accuracy' => $r->accuracy, 'best_streak' => $r->best_streak, 'xp' => $r->xp,
                ])->values()
            : collect();

        return Inertia::render('Student/LiveContests', [
            'history' => $history,
            'contests' => $list->map(function ($c) use ($mine) {
                $p = $mine[$c->id] ?? null;
                $rank = $p && $c->phase === 'end' && ! $c->calm() ? LiveContestPlayer::where('live_contest_id', $c->id)->where('score', '>', (int) $p->score)->count() + 1 : null;

                return [
                    'id' => $c->id, 'title' => $c->title, 'calm' => $c->calm(), 'phase' => $c->phase, 'questions' => $c->total(),
                    'when' => LiveContestController::when($c), 'date' => Jalali::format($c->created_at),
                    'starts_in' => $c->phase === 'lobby' && $c->starts_at ? max(0, (int) now()->diffInSeconds($c->starts_at, false)) : null,
                    'ends' => LiveContestController::endLabel($c),
                    'score' => $p?->score, 'correct' => $p?->correct, 'rank' => $rank,
                ];
            })->values(),
        ]);
    }

    public function show(Request $request, LiveContest $contest): Response
    {
        $this->allowed($request, $contest);
        if ($contest->phase !== 'end') {
            LiveContestPlayer::firstOrCreate(['live_contest_id' => $contest->id, 'student_id' => $request->user()->id], ['last_seen_at' => now()]);
        }

        return Inertia::render('Student/LivePlay', ['contest' => ['id' => $contest->id, 'title' => $contest->title, 'total' => $contest->total(), 'seconds' => $contest->seconds,
            'calm' => $contest->calm(), 'music' => $this->trackId($contest)]]);
    }

    /** وضعیتِ سبک برای گوشیِ دانش‌آموز (هر ۱٫۵ ثانیه). */
    public function poll(Request $request, LiveContest $contest): JsonResponse
    {
        $this->allowed($request, $contest);
        $user = $request->user();
        $contest->tick();
        $player = LiveContestPlayer::where('live_contest_id', $contest->id)->where('student_id', $user->id)->first();
        if (! $player && $contest->phase !== 'end') {
            $player = LiveContestPlayer::firstOrCreate(['live_contest_id' => $contest->id, 'student_id' => $user->id], ['last_seen_at' => now()]);
        } elseif ($player && (! $player->last_seen_at || $player->last_seen_at->lt(now()->subSeconds(10)))) {
            $player->forceFill(['last_seen_at' => now()])->saveQuietly();
        }
        $q = $contest->current;
        $question = $contest->live() ? ($contest->questions[$q] ?? null) : null;
        $mine = $question ? LiveContestAnswer::where('live_contest_id', $contest->id)->where('student_id', $user->id)->where('q_index', $q)->first() : null;
        $ranking = $player && in_array($contest->phase, ['reveal', 'end'], true) ? $contest->ranking($user->id) : null;
        $row = $ranking?->firstWhere('id', $user->id);
        $calm = $contest->calm();
        $above = ! $calm && $row && $row['rank'] > 1 ? $ranking[$row['rank'] - 2] : null;
        $online = $contest->live() ? LiveContestPlayer::where('live_contest_id', $contest->id)->where('last_seen_at', '>=', now()->subSeconds(20))->count() : null;

        return response()->json([
            'phase' => $contest->phase, 'current' => $q, 'total' => $contest->total(), 'seconds' => $contest->seconds,
            'remaining' => $contest->remaining(), 'lead' => $contest->lead(), 'music' => $this->trackId($contest),
            'ends_in' => $contest->endsIn(), 'ends' => LiveContestController::endLabel($contest),
            'timed_out' => $contest->phase === 'end' && ($e = $contest->endsAt()) && $e->lte($contest->updated_at ?? now()) && $contest->current + 1 < $contest->total(),
            'golden' => $contest->live() && $contest->golden($q),
            'starts_in' => $contest->starts_at && $contest->phase === 'lobby' && $contest->starts_at->gt(now()->subHours(LiveContest::SCHEDULE_WINDOW_H))
                ? max(0, (int) now()->diffInSeconds($contest->starts_at, false)) : null,
            'question' => $question ? ['prompt' => $question['prompt'], 'choices' => $question['choices']] : null,
            'answer' => $contest->phase === 'reveal' && $question ? $question['answer'] : null,
            // توضیحِ جواب فقط بعد از بسته‌شدنِ سؤال
            'why' => $contest->phase === 'reveal' && $question ? ($question['why'] ?? null) : null,
            'calm' => $calm,
            'teams' => $calm && in_array($contest->phase, ['reveal', 'end'], true) ? $contest->teams($user->id) : null,
            'mine' => $mine ? ['choice' => $mine->choice, 'correct' => $contest->phase === 'reveal' ? $mine->correct : null,
                'points' => $contest->phase === 'reveal' ? $mine->points : null] : null,
            'me' => $player ? [
                'score' => (int) $player->score, 'correct' => (int) $player->correct, 'streak' => $calm ? 0 : (int) $player->streak,
                'rank' => $calm ? null : ($row['rank'] ?? null), 'delta' => $calm ? 0 : ($row['delta'] ?? 0),
                'gap' => $above ? max(1, $above['score'] - $row['score']) : null, 'above' => $above['name'] ?? null,
            ] : null,
            'answered' => $question ? LiveContestAnswer::where('live_contest_id', $contest->id)->where('q_index', $q)->count() : null,
            'online' => $online,
            'players' => $contest->phase === 'lobby' || $contest->phase === 'end' ? $contest->players()->count() : null,
            'names' => $contest->phase === 'lobby' ? $contest->players()->with('student:id,name')->latest('id')->limit(24)->get()->map(fn ($p) => $p->student?->name)->filter()->values() : null,
            'podium' => $contest->phase === 'end' && ! $calm ? $ranking?->take(3)->values() ?? $contest->ranking($user->id)->take(3)->values() : null,
            'summary' => $contest->phase === 'end' && $row ? $contest->summaryFor($user->id, $row['rank']) : null,
        ]);
    }

    /** آهنگِ مسابقه (اگر معلم گذاشته) — شناسه‌ی آهنگ تا گوشی بفهمد عوض شده است. */
    private function trackId(LiveContest $contest): ?int
    {
        return \App\Models\LiveTrack::ready() && $contest->music_track_id ? (int) $contest->music_track_id : null;
    }

    /** پخشِ آهنگِ مسابقه روی گوشیِ دانش‌آموز (فقط برای شرکت‌کننده‌های همین مسابقه). */
    public function music(Request $request, LiveContest $contest): \Symfony\Component\HttpFoundation\BinaryFileResponse
    {
        $this->allowed($request, $contest);
        $track = $this->trackId($contest) ? \App\Models\LiveTrack::find($contest->music_track_id) : null;
        abort_unless($track && \Illuminate\Support\Facades\Storage::disk('public')->exists($track->path), 404);

        return \App\Support\MediaFile::response($track->path, 'live-music-' . $track->id);
    }

    public function answer(Request $request, LiveContest $contest): JsonResponse
    {
        $this->allowed($request, $contest);
        $data = $request->validate(['q' => ['required', 'integer', 'min:0'], 'choice' => ['required', 'integer', 'min:0', 'max:3']]);
        $res = $contest->answer($request->user(), (int) $data['q'], (int) $data['choice']);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }
}
