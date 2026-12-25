<?php

namespace App\Http\Controllers;

use App\Models\XpEntry;
use App\Support\LevelConfig;
use App\Support\Streak;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * رقابتِ کلاس: فقط سه نفرِ اول + پیشرفتِ خودِ دانش‌آموز نسبت به هفته‌ی قبلِ خودش.
 * رتبه‌ی بقیه (و خودش اگر در سه نفر نباشد) نه نشان داده می‌شود و نه به مرورگر می‌رود.
 */
class LeaderboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $user = $request->user();
        $classroom = $user->classrooms()->first();

        $top = $classroom ? $classroom->students()->withXp()->get()
            ->map(fn ($s) => ['id' => $s->id, 'name' => $s->name, 'xp' => $s->totalXp(), 'is_me' => $s->id === $user->id])
            ->filter(fn ($r) => $r['xp'] > 0)
            ->sortByDesc('xp')->take(3)->values()
            ->map(fn ($r, $i) => [...$r, 'rank' => $i + 1])->all() : [];

        $xp = $user->totalXp();
        $per = max(1, LevelConfig::xpPerLevel($user->school_id));
        $sum = fn ($from, $to) => (int) XpEntry::where('student_id', $user->id)
            ->where('created_at', '>=', $from)->where('created_at', '<', $to)->sum('amount');
        $weeks = collect(range(5, 0))->map(fn ($i) => $sum(now()->subDays(7 * ($i + 1)), $i ? now()->subDays(7 * $i) : now()->addMinute()))->all();

        return Inertia::render('Student/Leaderboard', [
            'classroom'   => $classroom?->name,
            'leaderboard' => $top,
            'me' => [
                'name'    => $user->name,
                'xp'      => $xp,
                'level'   => LevelConfig::levelOf($xp, $per),
                'to_next' => $per - ((($xp % $per) + $per) % $per),
                'per'     => $per,
                'weeks'   => $weeks,   // شش هفته‌ی اخیر، آخری همین هفته
                'streak'  => Streak::days($user),
                'best_streak' => Streak::best($user),
                'in_top'  => collect($top)->contains('is_me', true),
            ],
        ]);
    }
}
