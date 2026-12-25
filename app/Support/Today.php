<?php

namespace App\Support;

use App\Models\AudioSubmission;
use App\Models\AudioTask;
use App\Models\ClassContent;
use App\Models\ContentView;
use App\Models\MissionCompletion;
use App\Models\User;
use App\Services\RemediationService;

/**
 * «امروز چه کنم؟» — حداکثر سه کار، هر کدام با یک دکمه‌ی مستقیم.
 *
 * همین فهرست هم در خانه‌ی بچه و هم در بخشِ والدین دیده می‌شود تا هر دو از یک چیز حرف بزنند.
 * ترتیب: اول تکلیفِ نزدیک به موعد، بعد مأموریت، املا/روخوانی و یادآوری.
 */
class Today
{
    public const MAX = 3;

    /** محتوایی که این دانش‌آموز حقِ دیدنش را دارد (معلمِ کلاسش، همان کلاس، منتشرشده). */
    public static function contentFor(User $user)
    {
        $rooms = $user->classrooms()->get(['classrooms.id', 'classrooms.teacher_id']);
        $teacher = $rooms->first()?->teacher_id;

        return ClassContent::query()->live()
            ->when($teacher, fn ($q) => $q->where('teacher_id', $teacher))
            ->where(fn ($q) => $q->whereNull('classroom_id')->orWhereIn('classroom_id', $rooms->pluck('id')))
            ->latest();
    }

    /** @return array{items:array<int,array>,more:int,done:int} */
    public static function for(User $user): array
    {
        $all = [];
        foreach (['homework', 'missions', 'audio', 'review'] as $part) {
            // خطای یک بخش (جدولِ نبوده روی سرورِ قدیمی) کارتِ امروز را از بین نمی‌برد
            $all = array_merge($all, rescue(fn () => self::$part($user), [], false));
        }
        usort($all, fn ($a, $b) => $a['order'] <=> $b['order']);

        return [
            'items' => array_map(fn ($i) => array_diff_key($i, ['order' => 1]), array_slice($all, 0, self::MAX)),
            'more' => max(0, count($all) - self::MAX),
            'done' => (int) rescue(fn () => self::doneToday($user), 0, false),
        ];
    }

    private static function homework(User $user): array
    {
        $rows = self::contentFor($user)->where('type', 'homework')
            // تکلیفِ بی‌موعدِ خیلی قدیمی یا گذشته دیگر «کارِ امروز» نیست
            ->where(fn ($q) => $q->where('due_at', '>=', now()->startOfDay())
                ->orWhere(fn ($q) => $q->whereNull('due_at')->where('created_at', '>=', now()->subDays(7))))
            ->limit(30)->get();
        $done = ContentView::where('student_id', $user->id)->whereIn('class_content_id', $rows->pluck('id'))->whereNotNull('completed_at')->pluck('class_content_id')->all();

        return $rows->whereNotIn('id', $done)->map(function ($c) {
            $days = $c->due_at ? (int) now()->startOfDay()->diffInDays($c->due_at->copy()->startOfDay()) : null;

            return [
                'kind' => 'homework', 'icon' => '📝', 'title' => $c->title,
                'hint' => $days === null ? 'تکلیف' : 'تکلیف · ' . match (true) {
                    $days === 0 => 'مهلت تا امروز',
                    $days === 1 => 'مهلت تا فردا',
                    default => 'مهلت تا ' . Jalali::format($c->due_at),
                },
                'href' => '/class-content?tab=homework', 'cta' => 'انجام می‌دهم',
                'order' => $days === null ? 25 : ($days <= 1 ? $days : 20 + min(4, $days / 10)),
            ];
        })->values()->all();
    }

    private static function missions(User $user): array
    {
        return MissionAccess::pendingToday($user)->values()->map(fn ($m, $i) => [
            'kind' => 'mission', 'icon' => $m->badge_icon ?: '🎯', 'title' => $m->title,
            'hint' => 'مأموریت · ' . Jalali::fa((string) (int) XpRules::apply($user, 'mission', (int) $m->xp_reward)) . ' امتیاز',
            'href' => match ($m->type ?? 'quiz') { 'quiz' => "/missions/{$m->id}/play", 'lab' => "/lab/{$m->tool}?mission={$m->id}", default => '/missions' }, 'cta' => 'شروع',
            'order' => 10 + $i * 13,
        ])->all();
    }

    private static function audio(User $user): array
    {
        if (! AudioTask::ready()) {
            return [];
        }
        $tasks = AudioTask::whereIn('classroom_id', $user->classrooms()->pluck('classrooms.id'))->where('is_published', true)
            ->where(fn ($q) => $q->where('due_at', '>=', now())->orWhere(fn ($q) => $q->whereNull('due_at')->where('published_at', '>=', now()->subDays(7))))
            ->latest('published_at')->limit(10)->get();
        $sent = AudioSubmission::where('student_id', $user->id)->whereIn('audio_task_id', $tasks->pluck('id'))->whereNotNull('file_path')->pluck('audio_task_id')->all();

        return $tasks->whereNotIn('id', $sent)->values()->map(fn ($t) => [
            'kind' => 'audio', 'icon' => '🎧', 'title' => $t->title,
            'hint' => $t->kind === 'dictation' ? 'املا' : 'روخوانی',
            'href' => '/listen', 'cta' => 'شروع', 'order' => 12,
        ])->all();
    }

    private static function review(User $user): array
    {
        if (! RemediationService::ready()) {
            return [];
        }
        $n = \App\Models\Remediation::where('student_id', $user->id)->where('status', 'open')->whereDate('due_on', '<=', now()->toDateString())->count();

        return $n ? [[
            'kind' => 'review', 'icon' => '🔁', 'title' => 'مرورِ اشتباه‌های من',
            'hint' => Jalali::fa((string) $n) . ' سؤالِ کوتاه', 'href' => '/review', 'cta' => 'شروع', 'order' => 15,
        ]] : [];
    }

    private static function doneToday(User $user): int
    {
        $day = now()->startOfDay();

        return MissionCompletion::where('student_id', $user->id)->whereDate('play_date', $day->toDateString())->count()
            + ContentView::where('student_id', $user->id)->where('completed_at', '>=', $day)
                ->whereIn('class_content_id', ClassContent::withoutGlobalScopes()->where('type', 'homework')->select('id'))->count()
            + (AudioTask::ready() ? AudioSubmission::where('student_id', $user->id)->where('submitted_at', '>=', $day)->count() : 0);
    }
}
