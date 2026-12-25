<?php

namespace App\Models;

use App\Services\GamificationService;
use App\Support\DbSchema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * «🏆 مسابقه‌ی زنده»: سؤال روی تخته/ویدئوپروژکتور، پاسخ با گوشی یا تبلت.
 * مرحله‌ها: draft → lobby → (question ↔ reveal)… → end.
 * حالتِ «خودکار»: سرِ ساعت شروع می‌شود و هر مرحله با زمان جلو می‌رود؛
 * حالتِ «دستی»: معلم از روی تخته جلو می‌برد (تمام‌شدنِ زمانِ سؤال همیشه جواب را نشان می‌دهد).
 */
class LiveContest extends Model
{
    protected $fillable = ['school_id', 'teacher_id', 'classroom_id', 'title', 'code', 'mode', 'starts_at', 'phase', 'current', 'phase_at', 'seconds', 'questions', 'rewarded', 'music_track_id', 'ends_at', 'duration_min', 'started_at', 'round', 'style'];

    protected $casts = ['questions' => 'array', 'starts_at' => 'datetime', 'ends_at' => 'datetime', 'started_at' => 'datetime', 'duration_min' => 'integer', 'round' => 'integer', 'rewarded' => 'boolean', 'current' => 'integer', 'phase_at' => 'integer', 'seconds' => 'integer'];

    public const REVEAL_MS = 7000;   // نمایشِ جواب در حالتِ خودکار
    public const REVEAL_CALM_MS = 15000; // «آرام»: وقت برای خواندنِ توضیحِ جواب
    public const GRACE_MS = 1500;    // تأخیرِ شبکه‌ی گوشیِ بچه‌ها
    public const LEAD_MS = 3500;     // «۳، ۲، ۱» پیش از هر سؤال: بچه‌ها سؤال را می‌خوانند، بعد گزینه‌ها باز می‌شوند
    public const HOST_IDLE_S = 12;   // اگر تخته‌ی معلم این‌قدر باز نبود، مسابقه خودش جلو می‌رود
    public const STALE_MIN = 30;     // مسابقه‌ی نیمه‌کاره بعد از این مدت خودش تمام می‌شود (و امتیازها ثبت می‌شود)
    public const SCHEDULE_WINDOW_H = 3; // شروعِ خودکار فقط تا این چند ساعت بعد از زمانِ تعیین‌شده
    public const SHAPES = ['▲', '◆', '●', '■'];

    public static function ready(): bool
    {
        return DbSchema::hasTable('live_contests') && DbSchema::hasTable('live_contest_answers');
    }

    public static function nowMs(): int
    {
        return (int) now()->getTimestampMs(); // از ساعتِ لاراول (در تست‌ها قابلِ جابه‌جایی)
    }

    public function players(): HasMany { return $this->hasMany(LiveContestPlayer::class); }

    public function answers(): HasMany { return $this->hasMany(LiveContestAnswer::class); }

    public function total(): int { return count($this->questions ?? []); }

    public function live(): bool { return in_array($this->phase, ['question', 'reveal'], true); }

    public function elapsed(): int { return $this->phase_at ? max(0, self::nowMs() - $this->phase_at) : 0; }

    /** میلی‌ثانیه‌ی باقی‌مانده تا باز شدنِ گزینه‌ها (شمارشِ «۳، ۲، ۱»). */
    public function lead(): int
    {
        return $this->phase === 'question' && $this->phase_at ? max(0, $this->phase_at - self::nowMs()) : 0;
    }

    /** «آرام»: تیمی، بدونِ امتیازِ سرعت و زنجیره و رتبه‌ی فردی، با توضیحِ جواب. */
    public function calm(): bool
    {
        return $this->getAttribute('style') === 'calm';
    }

    public static function calmReady(): bool
    {
        return DbSchema::hasColumn('live_contests', 'style');
    }

    /**
     * سهمِ هر تیم در حالتِ آرام: میانگینِ درصدِ درستِ اعضا تا همین سؤال؛
     * تیمِ کم‌نفر و پرنفر برابر سنجیده می‌شوند. بازیکنِ سایه حساب نمی‌شود.
     */
    public function teams(?int $forStudent = null): array
    {
        $players = $this->players()->with('student:id,theme_id', 'student.theme:id,name,emoji')->get();
        if (\App\Services\ShadowService::ready('live_contest_players')) {
            $players = $players->reject(fn ($p) => $p->shadow && (int) $p->student_id !== (int) $forStudent);
        }
        // سؤالِ جاری تا نمایشِ جواب شمرده نمی‌شود
        $asked = max(0, $this->phase === 'question' ? $this->current : $this->current + 1);
        $late = $this->phase === 'question' ? $this->answers()->where('q_index', $this->current)->where('correct', true)->pluck('student_id')->flip() : collect();

        return $players->groupBy(fn ($p) => (int) $p->student?->theme_id)->map(function ($g, $id) use ($asked, $late, $forStudent) {
            $t = $g->first()->student?->theme;
            $right = $g->sum(fn ($p) => $p->correct - ($late->has($p->student_id) ? 1 : 0));

            return ['id' => (int) $id, 'name' => $t?->name ?? 'گروهِ کلاس', 'emoji' => $t?->emoji ?? '🌟', 'members' => $g->count(),
                'percent' => $asked ? (int) round(100 * $right / ($asked * $g->count())) : 0,
                'mine' => $forStudent !== null && $g->contains(fn ($p) => (int) $p->student_id === (int) $forStudent)];
        })->sortBy('name')->values()->all();
    }

    /** سؤالِ طلایی: آخرین سؤال (از سه سؤال به بالا) امتیازِ دوبرابر دارد. */
    public function golden(int $q): bool
    {
        return ! $this->calm() && $this->total() >= 3 && $q === $this->total() - 1;
    }

    /** تخته‌ی معلم همین الان باز است؟ (هر بار که تخته وضعیت می‌گیرد، علامت می‌خورد) */
    public function hostOnline(): bool
    {
        $at = \Illuminate\Support\Facades\Cache::get('live-host:' . $this->id);

        return $at && now()->timestamp - (int) $at <= self::HOST_IDLE_S;
    }

    public function markHost(): void
    {
        \Illuminate\Support\Facades\Cache::put('live-host:' . $this->id, now()->timestamp, 120);
    }

    /** مسابقه خودش جلو برود؟ حالتِ خودکار، یا حالتِ دستی وقتی تخته‌ی معلم بسته است. */
    public function selfDriving(): bool
    {
        return $this->mode === 'auto' || ! $this->hostOnline();
    }

    /** زمانِ پایان: تاریخ و ساعتِ دقیق، یا «چند دقیقه بعد از شروع». null = بدونِ پایانِ زمانی. */
    public function endsAt(): ?\Illuminate\Support\Carbon
    {
        if ($this->ends_at) {
            return $this->ends_at;
        }
        if ($this->duration_min) {
            $from = $this->started_at ?? $this->starts_at;

            return $from?->copy()->addMinutes($this->duration_min);
        }

        return null;
    }

    /** ثانیه‌های باقی‌مانده تا پایان (null = پایانِ زمانی ندارد). */
    public function endsIn(): ?int
    {
        $end = $this->endsAt();

        return $end && $this->phase !== 'end' ? max(0, (int) now()->diffInSeconds($end, false)) : null;
    }

    /** زمانِ تعیین‌شده رسیده و هنوز شروع نشده (در هر دو حالت). */
    public function due(): bool
    {
        return $this->phase === 'lobby' && $this->starts_at && $this->starts_at->lte(now())
            && $this->starts_at->gt(now()->subHours(self::SCHEDULE_WINDOW_H)) && $this->total() > 0;
    }

    /** میلی‌ثانیه‌ی باقی‌مانده‌ی سؤالِ جاری. */
    public function remaining(): int
    {
        return $this->phase === 'question' ? max(0, $this->seconds * 1000 - $this->elapsed()) : 0;
    }

    /** کلاس‌هایی که این مسابقه را می‌بینند (یک کلاس یا همه‌ی کلاس‌های معلم). */
    public function classroomIds(): array
    {
        return $this->classroom_id ? [$this->classroom_id] : Classroom::where('teacher_id', $this->teacher_id)->pluck('id')->all();
    }

    public function audienceIds(): array
    {
        return DB::table('classroom_student')->whereIn('classroom_id', $this->classroomIds())->distinct()->pluck('student_id')->map(fn ($v) => (int) $v)->all();
    }

    public static function forStudent(User $student)
    {
        $rooms = DB::table('classroom_student')->where('student_id', $student->id)->pluck('classroom_id');
        $teachers = Classroom::whereIn('id', $rooms)->pluck('teacher_id')->filter();

        return static::where('phase', '!=', 'draft')->where(fn ($q) => $q->whereIn('classroom_id', $rooms)
            ->orWhere(fn ($q) => $q->whereNull('classroom_id')->whereIn('teacher_id', $teachers)));
    }

    /** جابه‌جاییِ اتمی (اگر کسِ دیگری زودتر جلو برده باشد، کاری نمی‌کند). */
    public function moveTo(string $phase, ?int $current = null): bool
    {
        $current ??= $this->current;
        // سؤالِ تازه با چند ثانیه «آماده باش» شروع می‌شود (phase_at در آینده)
        $at = self::nowMs() + ($phase === 'question' ? self::LEAD_MS : 0);
        $set = ['phase' => $phase, 'current' => $current, 'phase_at' => $at, 'updated_at' => now()];
        if ($phase === 'question' && in_array($this->phase, ['lobby', 'draft'], true) && \App\Support\DbSchema::hasColumn('live_contests', 'started_at')) {
            $set['started_at'] = now(); // «۵ دقیقه بعد از شروع» از همین لحظه حساب می‌شود
        }
        $n = static::whereKey($this->id)->where('phase', $this->phase)->where('current', $this->current)->update($set);
        $this->refresh();
        if ($n && $phase === 'end') {
            $this->reward();
            $this->recordResults();
        }

        return (bool) $n;
    }

    /** مرحله‌ی بعد از جواب: سؤالِ بعد یا پایان. */
    public function next(): bool
    {
        return $this->current + 1 < $this->total() ? $this->moveTo('question', $this->current + 1) : $this->moveTo('end');
    }

    /** پیش‌رفتِ زمانی؛ در هر بار پرسیدنِ وضعیت (تخته، گوشیِ بچه‌ها، فهرست‌ها) صدا زده می‌شود. */
    public function tick(): void
    {
        for ($guard = 0; $guard < 4; $guard++) {
            // زمانِ پایان رسید → همین حالا تمام (رتبه‌ها نهایی و امتیازها ثبت می‌شود)
            if ($this->phase !== 'end' && ($end = $this->endsAt()) && $end->lte(now()) && ($this->live() || $this->ends_at || $this->started_at)) {
                if (! $this->moveTo('end')) return;
                continue;
            }
            // سرِ ساعتِ تعیین‌شده خودش شروع می‌شود (چه دستی، چه خودکار)
            if ($this->due()) {
                if (! $this->moveTo('question', 0)) return;
                continue;
            }
            // نیمه‌کاره رها شده → پایان، تا امتیازِ بچه‌ها حتماً ثبت شود
            if ($this->live() && $this->updated_at && $this->updated_at->lt(now()->subMinutes(self::STALE_MIN))) {
                if (! $this->moveTo('end')) return;
                continue;
            }
            if ($this->phase === 'question' && $this->elapsed() >= $this->seconds * 1000 + 600) {
                if (! $this->moveTo('reveal')) return;
                continue;
            }
            // بدونِ تخته: وقتی همه‌ی حاضرها جواب دادند، زودتر جواب را نشان بده
            if ($this->phase === 'question' && $this->lead() === 0 && $this->selfDriving() && $this->allAnswered()) {
                if (! $this->moveTo('reveal')) return;
                continue;
            }
            if ($this->phase === 'reveal' && $this->elapsed() >= ($this->calm() ? self::REVEAL_CALM_MS : self::REVEAL_MS) && $this->selfDriving()) {
                if (! $this->next()) return;
                continue;
            }

            return;
        }
    }

    /** همه‌ی بچه‌هایی که الان در مسابقه‌اند به سؤالِ جاری جواب داده‌اند؟ */
    public function allAnswered(): bool
    {
        $online = $this->players()->where('last_seen_at', '>=', now()->subSeconds(20))->count();

        return $online > 0 && $this->answers()->where('q_index', $this->current)->count() >= $online;
    }

    /** امتیازِ یک پاسخِ درست: ۵۰۰ پایه + تا ۵۰۰ برای سرعت + جایزه‌ی زنجیره. */
    public function points(int $ms, int $streakBefore): int
    {
        if ($this->calm()) {
            return 100;
        }
        $t = max(1, $this->seconds * 1000);
        $base = 500 + (int) round(500 * (1 - min($ms, $t) / $t)) + min(300, 100 * $streakBefore);

        return $this->golden($this->current) ? $base * 2 : $base;
    }

    /** پاسخِ دانش‌آموز. */
    public function answer(User $student, int $q, int $choice): array
    {
        $this->tick();
        if ($this->phase !== 'question' || $this->current !== $q) {
            return ['ok' => false, 'message' => 'زمانِ این سؤال تمام شده است.'];
        }
        if ($this->lead() > 300) {
            return ['ok' => false, 'message' => 'صبر کن تا گزینه‌ها باز شوند!'];
        }
        $ms = $this->elapsed();
        if ($ms > $this->seconds * 1000 + self::GRACE_MS) {
            return ['ok' => false, 'message' => 'زمانِ این سؤال تمام شده است.'];
        }
        $question = $this->questions[$q] ?? null;
        if (! $question || $choice < 0 || $choice >= count($question['choices'] ?? [])) {
            return ['ok' => false, 'message' => 'گزینه نامعتبر است.'];
        }

        return DB::transaction(function () use ($student, $q, $choice, $ms, $question) {
            $player = LiveContestPlayer::firstOrCreate(['live_contest_id' => $this->id, 'student_id' => $student->id]);
            if (LiveContestAnswer::where('live_contest_id', $this->id)->where('student_id', $student->id)->where('q_index', $q)->exists()) {
                return ['ok' => true, 'already' => true];
            }
            $correct = (int) ($question['answer'] ?? -1) === $choice;
            $points = $correct ? $this->points($ms, (int) $player->streak) : 0;
            LiveContestAnswer::create([
                'live_contest_id' => $this->id, 'student_id' => $student->id, 'q_index' => $q, 'choice' => $choice,
                'correct' => $correct, 'points' => $points, 'ms' => min($ms, 65000), 'created_at' => now(),
            ]);
            $player->update([
                'score' => $player->score + $points, 'correct' => $player->correct + ($correct ? 1 : 0),
                'streak' => $correct ? $player->streak + 1 : 0, 'last_seen_at' => now(),
            ]);

            return ['ok' => true];
        });
    }

    /**
     * رتبه‌بندی (امتیاز، بعد درست‌ها) با جابه‌جاییِ رتبه نسبت به پیش از سؤالِ جاری (▲/▼).
     *
     * «👻 ثبت نشود»: بازیکنِ سایه در رتبه‌بندیِ عمومی (تخته، سکو، امتیاز) نیست؛
     * فقط در رتبه‌بندیِ خودش ($forStudent) طوری می‌آید که انگار شمرده شده. $all برای گزارشِ معلم.
     */
    public function ranking(?int $forStudent = null, bool $all = false): Collection
    {
        $players = $this->players()->with('student:id,name,avatar')->orderByDesc('score')->orderByDesc('correct')->orderBy('id')->get();
        $sh = \App\Services\ShadowService::ready('live_contest_players');
        if ($sh && ! $all) {
            $players = $players->reject(fn ($p) => $p->shadow && (int) $p->student_id !== (int) $forStudent);
        }
        $players = $players->values();
        $gained = in_array($this->phase, ['reveal', 'end'], true) && $this->current >= 0
            ? $this->answers()->where('q_index', $this->current)->pluck('points', 'student_id') : collect();
        $before = $players->sortBy([fn ($a, $b) => (($b->score - ($gained[$b->student_id] ?? 0)) <=> ($a->score - ($gained[$a->student_id] ?? 0))), fn ($a, $b) => $a->id <=> $b->id])
            ->values()->pluck('student_id')->flip();

        return $players->map(fn ($p, $i) => [
            'rank' => $i + 1, 'id' => $p->student_id, 'name' => $p->student?->name ?? '—', 'score' => (int) $p->score,
            'correct' => (int) $p->correct, 'streak' => (int) $p->streak,
            'gained' => (int) ($gained[$p->student_id] ?? 0),
            'delta' => $gained->isEmpty() ? 0 : ($before[$p->student_id] ?? $i) - $i,
        ] + ($all ? ['shadow' => $sh && (bool) $p->shadow] : []));
    }

    /** خلاصه‌ی شخصی برای پایان: دقت، میانگینِ سرعت، بهترین زنجیره و امتیازِ کارنامه. */
    public function summaryFor(int $studentId, int $rank): array
    {
        $rows = $this->answers()->where('student_id', $studentId)->orderBy('q_index')->get(['correct', 'ms']);
        $best = 0; $run = 0;
        foreach ($rows as $r) {
            $run = $r->correct ? $run + 1 : 0;
            $best = max($best, $run);
        }
        $correct = $rows->where('correct', true)->count();

        return [
            'answered' => $rows->count(), 'correct' => $correct,
            'accuracy' => $this->total() ? (int) round(100 * $correct / $this->total()) : 0,
            'avg_s' => $rows->where('correct', true)->count() ? round($rows->where('correct', true)->avg('ms') / 1000, 1) : null,
            'best_streak' => $best, 'xp' => \App\Support\XpRules::forSchool($this->school_id, 'live_contest', $this->xp($correct, $rank)),
        ];
    }

    /** سابقه‌ی ماندگارِ این دور برای هر شرکت‌کننده (با «اجرای دوباره» پاک نمی‌شود). */
    public function recordResults(): void
    {
        if (! LiveContestResult::ready()) {
            return;
        }
        rescue(function () {
            $ranking = $this->ranking();
            $players = $ranking->count();
            foreach ($ranking as $r) {
                $sum = $this->summaryFor($r['id'], $r['rank']);
                LiveContestResult::updateOrCreate(
                    ['live_contest_id' => $this->id, 'round' => (int) ($this->round ?: 1), 'student_id' => $r['id']],
                    ['rank' => $this->calm() ? 0 : $r['rank'], 'players' => $players, 'score' => $r['score'], 'correct' => $r['correct'], 'answered' => $sum['answered'],
                        'total' => $this->total(), 'accuracy' => $sum['accuracy'], 'best_streak' => $sum['best_streak'],
                        'avg_ms' => $sum['avg_s'] !== null ? (int) round($sum['avg_s'] * 1000) : null, 'xp' => $this->rewarded_now ? $sum['xp'] : 0,
                        'finished_at' => now()],
                );
            }
        }, null, true);
    }

    /** آیا XPِ همین پایان داده شد؟ (دورهای بعدی XPِ دوباره نمی‌دهند) */
    public bool $rewarded_now = false;

    /** امتیازِ کارنامه‌ی همین مسابقه؛ «آرام» سکو ندارد. */
    public function xp(int $correct, int $rank): int
    {
        return self::xpFor($correct, $this->calm() ? 0 : $rank);
    }

    /** امتیازِ کارنامه (XP): شرکت ۲، هر پاسخِ درست ۳، سکو ۱۵/۱۰/۵. */
    public static function xpFor(int $correct, int $rank): int
    {
        return 2 + 3 * $correct + ([1 => 15, 2 => 10, 3 => 5][$rank] ?? 0);
    }

    /**
     * «👻 ثبت نشود» برای یک بازیکن. تا مسابقه تمام نشده روشن/خاموش می‌شود؛
     * بعد از پایان فقط «باطل» می‌شود: امتیازش پس گرفته و سابقه‌اش حذف، و رتبه‌ی بقیه در سابقه درست می‌شود.
     *
     * @return array{on: bool, voided?: int}
     */
    public function shadowPlayer(int $studentId, bool $on): array
    {
        abort_unless(\App\Services\ShadowService::ready('live_contest_players'), 422, 'اول به‌روزرسانیِ پایگاه‌داده (migrate) را اجرا کنید.');
        $p = LiveContestPlayer::where('live_contest_id', $this->id)->where('student_id', $studentId)->firstOrFail();
        if ($this->phase !== 'end') {
            $p->forceFill(['shadow' => $on])->save();

            return ['on' => $on];
        }
        if (! $on) {
            return ['on' => false, 'restored' => $p->shadow ? $this->restorePlayer($p) : 0];
        }
        if ($p->shadow) {
            return ['on' => true, 'voided' => 0];
        }

        return DB::transaction(function () use ($p, $studentId) {
            $xp = DB::table('xp_ledger')->where('source_type', 'live_contest')->where('source_id', $this->id)->where('student_id', $studentId);
            $undo = $xp->get()->map(fn ($r) => (array) $r)->all();
            $removed = (int) array_sum(array_column($undo, 'amount'));
            $xp->delete();
            $p->forceFill(['shadow' => true] + (\App\Services\ShadowService::undoReady('live_contest_players') ? ['shadow_undo' => json_encode(['xp_ledger' => $undo], JSON_UNESCAPED_UNICODE)] : []))->save();
            if (LiveContestResult::ready()) {
                $round = (int) ($this->round ?: 1);
                LiveContestResult::where('live_contest_id', $this->id)->where('round', $round)->where('student_id', $studentId)->delete();
                $rest = LiveContestResult::where('live_contest_id', $this->id)->where('round', $round)->orderBy('rank')->get();
                foreach ($rest->values() as $i => $r) {
                    $r->forceFill(['rank' => $this->calm() ? 0 : $i + 1, 'players' => $rest->count()])->save();
                }
            }

            return ['on' => true, 'voided' => $removed];
        });
    }

    /** «↩️ برگردان» پس از پایان: امتیاز، سابقه و جایش در رتبه‌بندی برمی‌گردد. @return int امتیازِ برگشته */
    private function restorePlayer(LiveContestPlayer $p): int
    {
        return (int) GamificationService::oneAtATime((int) $p->student_id, function () use ($p) {
            $p->refresh();
            $rows = (json_decode((string) $p->getAttribute('shadow_undo'), true) ?: [])['xp_ledger'] ?? null;
            $p->forceFill(['shadow' => false] + (\App\Services\ShadowService::undoReady('live_contest_players') ? ['shadow_undo' => null] : []))->save();
            $ranking = $this->ranking();
            $me = $ranking->firstWhere('id', $p->student_id);
            $has = DB::table('xp_ledger')->where('source_type', 'live_contest')->where('source_id', $this->id)->where('student_id', $p->student_id)->exists();
            $xp = 0;
            if (! $has && $rows !== null) {
                DB::table('xp_ledger')->insertOrIgnore($rows);
                $xp = (int) array_sum(array_column($rows, 'amount'));
            } elseif (! $has && $this->rewarded && (int) ($this->round ?: 1) === 1 && ($student = User::find($p->student_id))) {
                // از اول ثبت نشده بود: امتیازِ همین نتیجه حالا داده می‌شود
                $xp = \App\Support\XpRules::apply($student, 'live_contest', $this->xp($me['correct'], $me['rank']));
                if ($xp > 0) {
                    app(GamificationService::class)->award($student, $xp, '🏆 مسابقه‌ی زنده: ' . $this->title . ($this->calm() ? '' : ' (رتبه‌ی ' . $me['rank'] . ')'), User::find($this->teacher_id), 'live_contest', $this->id);
                }
            }
            if (LiveContestResult::ready()) {
                $round = (int) ($this->round ?: 1);
                $sum = $this->summaryFor((int) $p->student_id, $me['rank']);
                LiveContestResult::updateOrCreate(['live_contest_id' => $this->id, 'round' => $round, 'student_id' => $p->student_id],
                    ['rank' => $this->calm() ? 0 : $me['rank'], 'players' => $ranking->count(), 'score' => $me['score'], 'correct' => $me['correct'], 'answered' => $sum['answered'],
                        'total' => $this->total(), 'accuracy' => $sum['accuracy'], 'best_streak' => $sum['best_streak'],
                        'avg_ms' => $sum['avg_s'] !== null ? (int) round($sum['avg_s'] * 1000) : null, 'xp' => $xp, 'finished_at' => now()]);
                foreach ($ranking as $r) {
                    LiveContestResult::where('live_contest_id', $this->id)->where('round', $round)->where('student_id', $r['id'])
                        ->update(['rank' => $this->calm() ? 0 : $r['rank'], 'players' => $ranking->count()]);
                }
            }

            return $xp;
        });
    }

    /** پخشِ پاسخ‌ها روی گزینه‌های یک سؤال (برای نمودار). */
    public function distribution(int $q): array
    {
        $n = count($this->questions[$q]['choices'] ?? []);
        $rows = LiveContestAnswer::where('live_contest_id', $this->id)->where('q_index', $q)
            ->selectRaw('choice, count(*) as c')->groupBy('choice')->pluck('c', 'choice');

        return collect(range(0, max(0, $n - 1)))->map(fn ($i) => (int) ($rows[$i] ?? 0))->all();
    }

    /** پایان: امتیاز (XP) یک بار — هر پاسخِ درست ۳، سکو ۱۵/۱۰/۵، شرکت ۲. */
    public function reward(): void
    {
        if (! static::whereKey($this->id)->where('rewarded', false)->update(['rewarded' => true])) {
            return;
        }
        $this->rewarded_now = true;
        rescue(function () {
            $game = app(GamificationService::class);
            $teacher = User::find($this->teacher_id);
            foreach ($this->ranking() as $r) {
                $student = User::find($r['id']);
                // قاعده‌ی امتیازِ مدرسه (ضریب یا خاموش)
                $xp = \App\Support\XpRules::apply($student, 'live_contest', $this->xp($r['correct'], $r['rank']));
                if ($student && $xp > 0) {
                    $game->award($student, $xp, '🏆 مسابقه‌ی زنده: ' . $this->title . ($this->calm() ? '' : ' (رتبه‌ی ' . $r['rank'] . ')'), $teacher, 'live_contest', $this->id);
                }
            }
        }, null, true);
    }

    /** سؤال‌ها را به شکلِ یکسان درمی‌آورد: {prompt, choices[str], answer:int, why?}. */
    public static function normalize(array $qs): array
    {
        return collect($qs)->map(function ($q) {
            $choices = collect($q['choices'] ?? [])->map(fn ($c) => is_array($c) ? trim((string) ($c['value'] ?? $c['text'] ?? '')) : trim((string) $c))
                ->values();
            $answer = isset($q['answer']) && is_numeric($q['answer']) ? (int) $q['answer']
                : collect($q['choices'] ?? [])->search(fn ($c) => is_array($c) && ! empty($c['correct']));
            // گزینه‌های خالی حذف (با جابه‌جاییِ اندیسِ جواب)
            $keep = $choices->keys()->filter(fn ($k) => $choices[$k] !== '')->values();
            $answer = $answer === false ? -1 : $keep->search($answer);

            $why = mb_substr(trim((string) ($q['why'] ?? $q['explanation'] ?? '')), 0, 600);

            return [
                'prompt' => trim((string) ($q['prompt'] ?? '')),
                'choices' => $keep->map(fn ($k) => mb_substr($choices[$k], 0, 120))->take(4)->values()->all(),
                'answer' => $answer === false || $answer > 3 ? -1 : (int) $answer,
            ] + ($why !== '' ? ['why' => $why] : []);
        })->filter(fn ($q) => $q['prompt'] !== '' && count($q['choices']) >= 2 && $q['answer'] >= 0)->values()->all();
    }

    public static function newCode(): string
    {
        do {
            $code = (string) random_int(100000, 999999);
        } while (static::where('code', $code)->exists());

        return $code;
    }
}
