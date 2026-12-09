<?php

namespace App\Services;

use App\Models\Announcement;
use App\Models\OnlineBoardPage;
use App\Models\OnlineMessage;
use App\Models\OnlineParticipant;
use App\Models\OnlinePoll;
use App\Models\OnlineRoom;
use App\Models\User;
use App\Support\Jalali;
use App\Support\OnlineAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * منطقِ «کلاسِ آنلاین»: ورود، همگام‌سازیِ سبک، پیام‌های اتصال، پایانِ کلاس با حضور و امتیاز.
 *
 * همگام‌سازی عمداً سبک است تا روی هاستِ اشتراکی با ۴۰+ نفر هم روان بماند:
 * در حالتِ عادی فقط سه پرس‌وجو (کلاس + حضورِ من + پیام‌های اتصالِ من)؛
 * داده‌ی کامل (فهرستِ نفرات، گفت‌وگو، نظرسنجی، تخته) فقط وقتی «version» عوض شده باشد.
 */
class OnlineClassService
{
    /** امتیازِ پیش‌فرض: حضور در کلاس، هر ستاره‌ی معلم. */
    public const ATTEND_XP = 10;
    public const STAR_XP = 5;

    public function __construct(private GamificationService $game) {}

    // ── ورود و همگام‌سازی ────────────────────────────────────────────────

    /** ورود یا ورودِ دوباره. خروجی: [participant, error|null] */
    public function join(OnlineRoom $room, User $user, string $role): array
    {
        $p = OnlineParticipant::firstOrNew(['room_id' => $room->id, 'user_id' => $user->id]);
        if ($p->kicked) {
            // «در زدن»: برای دانش‌آموزِ بیرون‌گذاشته، hand_at زمانِ آخرین تلاشِ برگشت است (معلم در «👥 نفرات» می‌بیند)
            if (! $p->hand_at || $p->hand_at->lt(now()->subSeconds(15))) {
                $p->forceFill(['hand_at' => now()])->save();
                $room->bump();
            }

            return [$p, 'معلم تو را از این کلاس بیرون گذاشته است. به معلم خبر دادیم که می‌خواهی برگردی؛ اگر اجازه بدهد، خودکار وارد می‌شوی.'];
        }
        if ($role === 'student') {
            if (! $p->exists && $room->opt('locked')) {
                return [$p, 'کلاس بسته است؛ از معلم بخواه بازش کند.'];
            }
            $online = OnlineParticipant::where('room_id', $room->id)->where('role', 'student')->where('user_id', '!=', $user->id)
                ->whereNull('left_at')->where('last_seen_at', '>=', now()->subSeconds(OnlineParticipant::ONLINE_SEC))->count();
            if ($online >= OnlineAccess::roomMax($room)) {
                return [$p, 'ظرفیتِ کلاس پر است. کمی بعد دوباره امتحان کن.'];
            }
        }

        $fresh = ! $p->exists || $p->left_at || ! $p->last_seen_at || $p->last_seen_at->lt(now()->subSeconds(OnlineParticipant::ONLINE_SEC));
        $p->role = $role;
        $p->joined_at ??= now();
        $p->last_seen_at = now();
        $p->left_at = null;
        if ($fresh) {
            $p->joins = (int) $p->joins + 1;
        }
        if ($role !== 'student') {
            $p->can_speak = $p->can_video = $p->can_draw = true;
        } elseif (! $p->exists) {
            $p->can_speak = (bool) $room->opt('open_mics', false);
        }
        $p->save();

        if ($role === 'host') {
            $room->forceFill(['host_seen_at' => now()])->save();
        }
        if ($fresh) {
            $room->bump();
        }

        return [$p, null];
    }

    /** خروج (دکمه‌ی خروج یا بستنِ صفحه). */
    public function leave(OnlineRoom $room, OnlineParticipant $p): void
    {
        $this->touch($p, true);
        $p->forceFill(['left_at' => now(), 'hand_at' => null])->save();
        DB::table('online_signals')->where('room_id', $room->id)->where(fn ($q) => $q->where('to_id', $p->user_id)->orWhere('from_id', $p->user_id))->delete();
        $room->bump();
    }

    /** «هنوز این‌جاست» + جمع‌کردنِ زمانِ حضور. هر ۸ ثانیه یک‌بار در پایگاه‌داده نوشته می‌شود. */
    public function touch(OnlineParticipant $p, bool $force = false): void
    {
        $now = now();
        $last = $p->last_seen_at;
        if (! $force && $last && $last->gt($now->copy()->subSeconds(8))) {
            return;
        }
        $add = ($last && ! $p->left_at) ? min(30, max(0, $now->diffInSeconds($last, true))) : 0;
        $wasAway = ! $last || $last->lt($now->copy()->subSeconds(OnlineParticipant::ONLINE_SEC)) || $p->left_at;
        $fill = ['last_seen_at' => $now, 'seconds' => (int) $p->seconds + (int) $add, 'left_at' => null];
        // «📊 فعالیت»: همین بازه با میکروفون/دوربینِ روشن (فقط وقتی اجازه دارد، یعنی دیگران واقعاً می‌شنوند/می‌بینند)
        if ($add > 0 && $p->media_state) {
            $staff = $p->role !== 'student';
            if (str_contains($p->media_state, '+mic') && ($staff || $p->can_speak)) {
                $fill['mic_seconds'] = (int) $p->mic_seconds + (int) $add;
            }
            if (str_contains($p->media_state, '+cam') && ($staff || $p->can_video)) {
                $fill['cam_seconds'] = (int) $p->cam_seconds + (int) $add;
            }
        }
        $p->forceFill($fill)->save();
        if ($wasAway) {
            OnlineRoom::whereKey($p->room_id)->increment('version');
        }
    }

    /**
     * یک دورِ همگام‌سازی.
     *
     * @param  array{v?:int,msg?:int,ms?:string}  $in
     */
    public function sync(OnlineRoom $room, OnlineParticipant $p, array $in): array
    {
        // کاربرِ همین درخواست (برای آزمون) دوباره از پایگاه‌داده خوانده نشود
        if (! $p->relationLoaded('user') && auth()->id() === (int) $p->user_id) {
            $p->setRelation('user', auth()->user());
        }
        $this->touch($p);
        if ($p->role === 'host') {
            if (! $room->host_seen_at || $room->host_seen_at->lt(now()->subSeconds(15))) {
                OnlineRoom::whereKey($room->id)->update(['host_seen_at' => now()]);
            }
        } else {
            $room->closeIfAbandoned();
        }
        // زمانِ صحبتِ واقعیِ هر نفر را صفحه‌ی معلم می‌شمارد ({uid: ثانیه}) — فقط از معلم، محدود
        if ($p->role === 'host' && ! empty($in['tk']) && is_array($in['tk'])) {
            $this->addTalk($room, $in['tk']);
        }
        if (isset($in['ms']) && $in['ms'] !== $p->media_state) {
            $p->forceFill(['media_state' => mb_substr((string) $in['ms'], 0, 40)])->save();
            $room->bump();
        }
        // «🔌 اتصال»: آخرین وضعیتِ اتصالِ این نفر و رویدادهای قطع/وصلش (هر ۱۵ ثانیه، همراهِ همین درخواست)
        if (! empty($in['net']) || ! empty($in['ev'])) {
            rescue(fn () => $this->recordNet($room, $p, (array) ($in['net'] ?? []), (array) ($in['ev'] ?? [])), null, true);
        }

        // پیام‌های اتصالِ WebRTC برای من — تحویل و پاک
        // پیام‌های اتصالِ مستقیم فقط در حالتِ داخلی (mesh)؛ با LiveKit این جدول خالی است
        $sig = $room->media === 'livekit' ? collect()
            : DB::table('online_signals')->where('room_id', $room->id)->where('to_id', $p->user_id)->orderBy('id')->limit(60)->get();
        if ($sig->isNotEmpty()) {
            DB::table('online_signals')->whereIn('id', $sig->pluck('id'))->delete();
        }

        $out = [
            'v' => (int) $room->version,
            'status' => $room->status,
            'signals' => $sig->map(fn ($s) => ['from' => (int) $s->from_id, 'kind' => $s->kind, 'payload' => $s->payload])->values(),
            'me' => $this->me($p),
            'now' => now()->getTimestampMs(),
            // آزمونِ کلاسی: در هر دور (زمان‌بندیِ سؤال‌ها به زمان بستگی دارد، نه به نسخه‌ی کلاس)
            'exam' => $room->opt('exam') ? rescue(fn () => app(OnlineExamService::class)->payload($room, $p), null, true) : null,
        ];
        // معلم/ناظر: نشانِ اتصالِ هر نفر در فهرستِ نفرات (حداکثر هر ۱۰ ثانیه یک بار از پایگاه‌داده)
        if (in_array($p->role, ['host', 'observer'], true)) {
            $out['nets'] = rescue(fn () => $this->nets($room), null, false);
        }
        $cv = (int) ($in['v'] ?? 0);
        if ($cv !== (int) $room->version) {
            // f: همگام‌سازیِ فوری بعد از کارِ خودِ کاربر — همان لحظه آخرین وضعیت را می‌خواهد
            [$ver, $shared] = $this->sharedFor($room, in_array($p->role, ['host', 'observer'], true), $cv, ! empty($in['f']));
            $out['v'] = $ver;
            if ($shared !== null) {
                $out['state'] = $this->personal($shared, $p, (int) ($in['msg'] ?? 0));
            }
        }

        return $out;
    }

    /**
     * بخشِ مشترکِ وضعیتِ کلاس، یک بار برای همه (نه یک بار برای هر نفر).
     *
     * در کلاسِ ۵۰ نفره هر دست بالا/پیام/پاسخ نسخه‌ی کلاس را عوض می‌کند و قبلاً هر نفر در همگام‌سازیِ
     * بعدی کلِ وضعیت را خودش از پایگاه‌داده می‌ساخت (۵۰ × ۷ کوئری). حالا:
     * - همان نسخه‌ای که ساخته شده به همه داده می‌شود؛
     * - اگر نسخه پشتِ سرِ هم عوض می‌شود، کسی که عقب‌تر است تا cache.online_reuse ثانیه همان آخرین ساخته‌شده را
     *   (که از داده‌ی خودش تازه‌تر است) می‌گیرد و در دورِ بعد به آخرین نسخه می‌رسد.
     *
     * @return array{0:int,1:?array}  [نسخه‌ای که به کاربر گفته می‌شود، وضعیت (یا null یعنی فعلاً چیزِ تازه‌تری نیست)]
     */
    private function sharedFor(OnlineRoom $room, bool $mod, int $clientV, bool $fresh = false): array
    {
        $cur = (int) $room->version;
        $key = 'oc:st:' . $room->id . ':' . ($mod ? 'm' : 'k');
        $store = self::cache();
        $c = $store ? rescue(fn () => $store->get($key), null, false) : null;
        if (is_array($c) && isset($c['v'], $c['s'], $c['at'])) {
            if ((int) $c['v'] >= $cur) {
                return [(int) $c['v'], $c['s']];
            }
            if (! $fresh && (int) $c['v'] > $clientV && microtime(true) - (float) $c['at'] < (float) config('cache.online_reuse', 0.8)) {
                return [(int) $c['v'], $c['s']];
            }
        }
        $shared = $this->sharedState($room, $mod);
        if ($store) {
            rescue(function () use ($store, $key, $cur, $shared) {
                $now = $store->get($key);
                if (! is_array($now) || (int) ($now['v'] ?? 0) <= $cur) {
                    $store->put($key, ['v' => $cur, 'at' => microtime(true), 's' => $shared], 120);
                }
            }, null, false);
        }

        return [$cur, $shared];
    }

    /** کشِ سبکِ کلاسِ آنلاین (فایل، یا همان کشِ اصلی اگر redis/array است). */
    public static function cache(): ?\Illuminate\Contracts\Cache\Repository
    {
        return rescue(fn () => \Illuminate\Support\Facades\Cache::store(config('cache.online') ?: null), null, false);
    }

    /** وضعیتِ مشترک + آنچه فقط مالِ همین نفر است (پیام‌های تازه برای او، پاسخِ خودش به سؤال). */
    private function personal(array $s, OnlineParticipant $me, int $sinceMsg): array
    {
        if ($sinceMsg > 0) {
            $s['messages'] = array_values(array_filter($s['messages'], fn ($m) => $m['id'] > $sinceMsg));
        }
        if (! empty($s['poll'])) {
            $c = DB::table('online_poll_answers')->where('poll_id', $s['poll']['id'])->where('user_id', $me->user_id)->value('choice');
            $s['poll']['mine'] = $c === null ? null : (int) $c;
        }

        return $s;
    }

    public function me(OnlineParticipant $p): array
    {
        return ['id' => (int) $p->user_id, 'role' => $p->role, 'can_speak' => (bool) $p->can_speak, 'can_video' => (bool) $p->can_video,
            'can_draw' => (bool) $p->can_draw, 'hand' => (bool) $p->hand_at, 'kicked' => (bool) $p->kicked, 'stars' => (int) $p->stars,
            // پیامِ دیده‌نشده‌ی معلم (بی‌کوئریِ اضافه: روی همان ردیف است)
            'nudge' => $p->nudge ? json_decode($p->nudge, true) : null];
    }

    /** ثانیه‌های صحبت که صفحه‌ی معلم شمرده است. */
    private function addTalk(OnlineRoom $room, array $tk): void
    {
        $n = 0;
        foreach ($tk as $uid => $sec) {
            if (++$n > 60) {
                break;
            }
            $sec = min(30, max(0, (int) $sec));
            if ($sec > 0 && (int) $uid > 0) {
                OnlineParticipant::where('room_id', $room->id)->where('user_id', (int) $uid)->increment('talk_seconds', $sec);
            }
        }
    }

    // ── 📊 گزارشِ فعالیت ─────────────────────────────────────────────────

    /** وزنِ هر بخش در «امتیازِ فعالیت» (جمع = ۱۰۰). */
    public const ACTIVITY_WEIGHTS = ['minutes' => 20, 'talk' => 25, 'msgs' => 15, 'polls' => 15, 'cam' => 10, 'hands' => 10, 'stars' => 5];

    /**
     * فعالیتِ همه‌ی دانش‌آموزانِ کلاس (حاضر و غایب) — با چند کوئریِ ثابت، نه یکی برای هر نفر.
     *
     * @return array<int, array<string, mixed>>
     */
    public function activity(OnlineRoom $room): array
    {
        $rows = OnlineParticipant::with('user:id,name')->where('room_id', $room->id)->where('role', 'student')->get()->keyBy('user_id');
        $audience = collect($room->audienceIds())->merge($rows->keys())->map(fn ($id) => (int) $id)->unique()->values();
        $names = User::whereIn('id', $audience)->pluck('name', 'id');
        $msgs = OnlineMessage::where('room_id', $room->id)->where('kind', 'chat')->selectRaw('user_id, count(*) as n')->groupBy('user_id')->pluck('n', 'user_id');
        $pollIds = OnlinePoll::where('room_id', $room->id)->pluck('id');
        $polls = $pollIds->isEmpty() ? collect() : DB::table('online_poll_answers')->whereIn('poll_id', $pollIds)
            ->selectRaw('user_id, count(*) as n')->groupBy('user_id')->pluck('n', 'user_id');

        $list = $audience->map(function ($id) use ($rows, $names, $msgs, $polls) {
            $p = $rows[$id] ?? null;
            $online = $p && ! $p->kicked && $p->online();

            return [
                'id' => $id, 'name' => $names[$id] ?? ($p?->user?->name ?? '—'),
                'present' => (bool) $p, 'online' => $online, 'kicked' => (bool) ($p?->kicked),
                'minutes' => $p ? intdiv((int) $p->seconds, 60) : 0,
                'joins' => (int) ($p->joins ?? 0), 'exits' => $p ? max(0, (int) $p->joins - ($online ? 1 : 0)) : 0,
                'msgs' => (int) ($msgs[$id] ?? 0), 'polls' => (int) ($polls[$id] ?? 0),
                'mic' => $p ? intdiv((int) $p->mic_seconds, 60) : 0, 'cam' => $p ? intdiv((int) $p->cam_seconds, 60) : 0,
                'talk_sec' => (int) ($p->talk_seconds ?? 0), 'talk' => $p ? round((int) $p->talk_seconds / 60, 1) : 0,
                'hands' => (int) ($p->hands ?? 0), 'stars' => (int) ($p->stars ?? 0), 'nudges' => (int) ($p->nudges ?? 0),
                'can_speak' => (bool) ($p?->can_speak), 'can_video' => (bool) ($p?->can_video),
                '_sec' => (int) ($p->seconds ?? 0), '_cam' => (int) ($p->cam_seconds ?? 0),
            ];
        });

        // هر بخش نسبت به بیشترینِ همین کلاس (۰ تا ۱)، بعد میانگینِ وزن‌دار
        $max = fn (string $k) => max(1, (int) $list->max($k));
        $top = ['minutes' => $max('_sec'), 'talk' => $max('talk_sec'), 'msgs' => $max('msgs'), 'polls' => $max('polls'),
            'cam' => $max('_cam'), 'hands' => $max('hands'), 'stars' => $max('stars')];
        $val = ['minutes' => '_sec', 'talk' => 'talk_sec', 'msgs' => 'msgs', 'polls' => 'polls', 'cam' => '_cam', 'hands' => 'hands', 'stars' => 'stars'];
        $list = $list->map(function ($r) use ($top, $val) {
            $s = 0.0;
            foreach (self::ACTIVITY_WEIGHTS as $k => $w) {
                $s += $w * min(1, $r[$val[$k]] / $top[$k]);
            }
            $r['score'] = $r['present'] ? (int) round($s) : 0;

            return $r;
        });

        // سطح: یک‌سومِ بالا فعال، یک‌سومِ پایین کم‌فعالیت (میانِ آمده‌ها)؛ نیامده‌ها جدا
        $came = $list->where('present', true)->sortByDesc('score')->values();
        $n = $came->count();
        $rank = $came->pluck('id')->flip();
        $list = $list->map(function ($r) use ($rank, $n) {
            if (! $r['present']) {
                $r['level'] = 'absent';
            } elseif ($n < 3) {
                $r['level'] = $r['score'] >= 60 ? 'high' : ($r['score'] >= 30 ? 'mid' : 'low');
            } else {
                $i = $rank[$r['id']];
                $r['level'] = $i < ceil($n / 3) ? 'high' : ($i >= $n - floor($n / 3) ? 'low' : 'mid');
            }
            $r['summary'] = self::activitySummary($r);
            unset($r['_sec'], $r['_cam']);

            return $r;
        });

        return $list->sortBy([['score', 'desc'], ['name', 'asc']])->values()->all();
    }

    /** جمع‌بندیِ یک‌خطیِ فارسی. */
    public static function activitySummary(array $r): string
    {
        $fa = fn ($x) => Jalali::fa((string) $x);
        if (! $r['present']) {
            return 'به کلاس نیامده است.';
        }
        $parts = [$fa($r['minutes']) . ' دقیقه حاضر'];
        if ($r['exits'] > 0) {
            $parts[] = $fa($r['exits']) . ' بار بیرون رفته';
        }
        $parts[] = $r['msgs'] ? $fa($r['msgs']) . ' پیام' : 'بی‌پیام';
        $parts[] = $r['talk'] >= 0.1 ? $fa($r['talk']) . ' دقیقه صحبت' : ($r['mic'] ? 'میکروفون روشن ولی صحبت نکرده' : 'صحبت نکرده');
        $parts[] = $r['cam'] ? 'دوربین ' . $fa($r['cam']) . ' دقیقه' : 'دوربین خاموش';
        if ($r['polls']) {
            $parts[] = $fa($r['polls']) . ' جوابِ سؤال';
        }
        if ($r['hands']) {
            $parts[] = $fa($r['hands']) . ' بار دست بالا';
        }
        $head = ['high' => '🟢 فعال', 'mid' => '🟡 متوسط', 'low' => '🔴 کم‌فعالیت'][$r['level']] ?? '';

        return $head . ': ' . implode(' · ', $parts) . ($r['online'] ? '' : ' (الان بیرون است)');
    }

    /**
     * پیامِ معلم به یک دانش‌آموز، اگر بخواهد همراه با نمره‌ی منفی (قاعده‌ی «online_low» مدرسه).
     *
     * @return int امتیازی که واقعاً کم شد (مثبت)
     */
    public function nudge(OnlineRoom $room, OnlineParticipant $p, string $body, int $xp, ?User $by): int
    {
        $cut = 0;
        if ($xp > 0 && $p->user && ! $room->space_id) {   // کلاسِ مستقل: مهمان امتیاز ندارد
            $amount = self::xp($p->user, 'online_low', -$xp);
            if ($amount < 0) {
                rescue(fn () => $this->game->award($p->user, $amount, '📉 فعالیتِ کم در کلاسِ آنلاین — ' . $room->title, $by, OnlineRoom::class, $room->id, true), null, true);
                $cut = -$amount;
                $p->xp = (int) $p->xp - $cut;
            }
        }
        $p->forceFill([
            'nudges' => (int) $p->nudges + 1,
            'nudge' => json_encode(['id' => now()->getTimestampMs(), 'body' => $body, 'xp' => $cut, 'by' => $by?->name], JSON_UNESCAPED_UNICODE),
        ])->save();

        return $cut;
    }

    /** وضعیتِ کاملِ کلاس برای یک نفر. */
    public function state(OnlineRoom $room, OnlineParticipant $me, int $sinceMsg = 0): array
    {
        return $this->personal($this->sharedState($room, in_array($me->role, ['host', 'observer'], true)), $me, $sinceMsg);
    }

    /** وضعیتِ کلاس بدونِ بخش‌های شخصی (برای همه‌ی دانش‌آموزان یکی؛ برای معلم/ناظر یکی). */
    public function sharedState(OnlineRoom $room, bool $host): array
    {
        [$removed, $people] = OnlineParticipant::with('user:id,name')->where('room_id', $room->id)->get()->partition(fn ($x) => $x->kicked);

        $msgs = OnlineMessage::with('user:id,name')->where('room_id', $room->id)->where('hidden', false)
            ->orderByDesc('id')->limit(80)->get()->reverse()->values();
        $hidden = OnlineMessage::where('room_id', $room->id)->where('hidden', true)->orderByDesc('id')->limit(100)->pluck('id');

        // سؤالی که معلم «پاک» کرده (و قبلی‌هایش) دیگر نشان داده نمی‌شود
        $poll = OnlinePoll::where('room_id', $room->id)->where('id', '>', (int) $room->opt('poll_after', 0))->latest('id')->first();
        $pages = OnlineBoardPage::where('room_id', $room->id)->orderBy('page')->get(['page', 'bg', 'version']);

        return [
            'title' => $room->title,
            'status' => $room->status,
            'media' => $room->media,
            'started_at' => $room->started_at?->getTimestampMs(),
            'settings' => [
                'chat' => (bool) $room->opt('chat', true),
                'locked' => (bool) $room->opt('locked', false),
                'open_mics' => (bool) $room->opt('open_mics', false),
                'page' => (int) $room->opt('page', 0),
                'stage' => (string) $room->opt('stage', 'board'),
                'kid_view' => (string) $room->opt('kid_view', 'normal'),
                'timer_end' => $room->opt('timer_end'),
                'spotlight' => $room->opt('spotlight'),
                'announce' => $room->opt('announce'),
                'recording' => (bool) $room->opt('recording', false),
                'book' => $room->opt('book'),
                'reactions' => (bool) $room->opt('reactions', true),
                'hands' => $room->opt('hands', true) !== false,
                'playing' => $room->opt('playing'),
                'view' => $room->opt('view'),
            ],
            'people' => $people->map(fn ($x) => [
                'id' => (int) $x->user_id, 'name' => $x->user?->name ?? '—', 'role' => $x->role, 'online' => $x->online(),
                'hand' => $x->hand_at?->getTimestampMs(), 'can_speak' => (bool) $x->can_speak, 'can_video' => (bool) $x->can_video,
                'can_draw' => (bool) $x->can_draw, 'stars' => (int) $x->stars, 'ms' => $x->media_state,
                'joined' => $x->joined_at?->getTimestampMs(),
            ])->sortBy([['online', 'desc'], ['role', 'asc'], ['name', 'asc']])->values()->all(),
            'messages' => $msgs->map(fn ($m) => ['id' => (int) $m->id, 'uid' => (int) $m->user_id, 'name' => $m->user?->name ?? '—',
                'kind' => $m->kind, 'body' => $m->body, 'at' => $m->created_at?->getTimestampMs()])->all(),
            'hidden' => $hidden->all(),
            // بیرون‌گذاشته‌ها (فقط برای معلم/ناظر): knock = آخرین تلاشِ برگشت
            'removed' => $host ? $removed->map(fn ($x) => ['id' => (int) $x->user_id, 'name' => $x->user?->name ?? '—',
                'knock' => $x->hand_at?->getTimestampMs()])->sortByDesc('knock')->values()->all() : [],
            'poll' => $poll ? $this->pollData($poll, null, $host) : null,
            'pages' => $pages->map(fn ($pg) => ['page' => (int) $pg->page, 'bg' => $pg->bg, 'version' => (int) $pg->version])
                ->concat($this->bookPages($room))->values()->all(),
        ];
    }

    /** کتابِ باز: صفحه‌ی فعلی و دو صفحه‌ی بعد (نسخه برای همگام‌سازی، تصویر برای پیش‌بارگذاری). */
    private function bookPages(OnlineRoom $room): array
    {
        $cur = (int) $room->opt('page', 0);
        if (! \App\Support\OnlineBoard::isBook($cur) || ! $room->opt('book') || ! \App\Models\OnlineBook::ready()) {
            return [];
        }
        $n = \App\Support\OnlineBoard::bookPageNo($cur);
        $rows = \App\Models\OnlineBookPage::where('book_id', (int) $room->opt('book')['id'])->whereBetween('page', [$n, $n + 2])->get(['book_id', 'page', 'bg', 'version'])->keyBy('page');

        return collect(range($n, $n + 2))->map(function ($i) use ($rows, $room) {
            $idx = \App\Support\OnlineBoard::boardIndex($i);
            $row = $rows[$i] ?? null;

            return ['page' => $idx, 'bg' => \App\Support\OnlineBoard::bg($room, $idx, $row), 'version' => (int) ($row->version ?? 0)];
        })->all();
    }

    public function pollData(OnlinePoll $poll, ?OnlineParticipant $me, bool $host): array
    {
        $reveal = $host || $poll->status === 'shown';

        return ['id' => $poll->id, 'question' => $poll->question, 'options' => $poll->options, 'status' => $poll->status,
            'xp' => (int) $poll->xp, 'mine' => $me ? $poll->choiceOf((int) $me->user_id) : null,
            'counts' => $reveal ? $poll->counts() : null,
            'correct' => $reveal ? ($poll->correct === null ? null : (int) $poll->correct) : null,
            'answered' => (int) DB::table('online_poll_answers')->where('poll_id', $poll->id)->count(),
            // معلم/ناظر بعد از پایان: چه کسی درست و چه کسی نادرست زد (و چه کسی پاسخ نداد)
            'who' => $host && $poll->status !== 'open' ? $this->pollWho($poll) : null];
    }

    private function pollWho(OnlinePoll $poll): array
    {
        $answers = DB::table('online_poll_answers')->where('poll_id', $poll->id)->get(['user_id', 'choice'])->keyBy('user_id');
        $students = OnlineParticipant::with('user:id,name')->where('room_id', $poll->room_id)->where('role', 'student')->get();
        $rows = $students->map(function ($p) use ($answers, $poll) {
            $a = $answers[$p->user_id] ?? null;
            $choice = $a ? (int) $a->choice : null;

            return ['id' => (int) $p->user_id, 'name' => $p->user?->name ?? '—', 'choice' => $choice,
                'ok' => $choice === null || $poll->correct === null ? null : $choice === (int) $poll->correct];
        });

        // درست‌ها، بعد نادرست‌ها، بعد بی‌پاسخ‌ها
        return $rows->sortBy(fn ($r) => ($r['ok'] === true ? '0' : ($r['ok'] === false ? '1' : ($r['choice'] !== null ? '2' : '3'))) . $r['name'])->values()->all();
    }

    // ── «🔌 اتصال و قطعی‌ها» ─────────────────────────────────────────────

    private static ?bool $netCol = null;

    public static function netReady(): bool
    {
        return self::$netCol ??= \Illuminate\Support\Facades\Schema::hasColumn('online_participants', 'net')
            && \App\Models\OnlineNetEvent::ready();
    }

    /**
     * خلاصه‌ی اتصالِ یک نفر (از مرورگرش) و رویدادهای تازه‌اش.
     *
     * @param  array<string,mixed>  $net  {q, srt, srv, mrt, loss, up, rc, fl}
     * @param  array<int,array{k?:string,t?:int,d?:string}>  $ev
     */
    public function recordNet(OnlineRoom $room, OnlineParticipant $p, array $net, array $ev): void
    {
        if (! self::netReady()) {
            return;
        }
        if ($net) {
            $q = (string) ($net['q'] ?? '');
            $clean = array_filter([
                'q' => in_array($q, ['excellent', 'good', 'poor', 'lost', 'unknown'], true) ? $q : null,
                'srt' => self::num($net['srt'] ?? null, 60000),   // رفت‌وبرگشتِ سرورِ سایت (میلی‌ثانیه، میانه)
                'srv' => self::num($net['srv'] ?? null, 60000),   // زمانِ پردازشِ خودِ سرور
                'mrt' => self::num($net['mrt'] ?? null, 60000),   // رفت‌وبرگشتِ سرورِ رسانه
                'loss' => isset($net['loss']) && is_numeric($net['loss']) ? round(max(0, min(100, (float) $net['loss'])), 1) : null,
                'up' => self::num($net['up'] ?? null, 100000),    // نرخِ ارسال (کیلوبیت بر ثانیه)
                'rc' => self::num($net['rc'] ?? null, 10000),     // چند بار رسانه قطع شد
                'fl' => self::num($net['fl'] ?? null, 10000),     // چند همگام‌سازی نرسید
            ], fn ($v) => $v !== null);
            $clean['at'] = now()->getTimestamp();
            $p->forceFill(['net' => json_encode($clean)])->save();
        }
        $rows = [];
        $now = now();
        foreach (array_slice($ev, 0, 10) as $e) {
            $k = is_array($e) ? (string) ($e['k'] ?? '') : '';
            if (! in_array($k, \App\Models\OnlineNetEvent::KINDS, true) || $k === 'srv_slow') {
                continue;
            }
            $t = isset($e['t']) && is_numeric($e['t']) ? \Illuminate\Support\Carbon::createFromTimestampMs((int) $e['t'])->setTimezone($now->getTimezone()) : $now;
            if ($t->lt($now->copy()->subMinutes(15)) || $t->gt($now->copy()->addMinute())) {
                $t = $now;   // ساعتِ دستگاه درست نیست
            }
            $rows[] = ['room_id' => $room->id, 'user_id' => $p->user_id, 'at' => $t, 'kind' => $k,
                'detail' => isset($e['d']) ? mb_substr(strip_tags((string) $e['d']), 0, 200) : null];
        }
        if ($rows && $this->netBudget($room, (int) $p->user_id, count($rows))) {
            \App\Models\OnlineNetEvent::insert($rows);
        }
        if (random_int(1, 300) === 1) {
            \App\Models\OnlineNetEvent::where('at', '<', now()->subDays(60))->limit(5000)->delete();
        }
    }

    /** رویدادی که خودِ سرور می‌بیند (مثلاً «سرور کند بود») — برای هر نفر حداکثر یک بار در دقیقه. */
    public function serverNetEvent(OnlineRoom $room, int $userId, string $kind, string $detail): void
    {
        if (! self::netReady()) {
            return;
        }
        $store = self::cache();
        if ($store && ! rescue(fn () => $store->add("oc:nsv:{$room->id}:{$userId}:{$kind}", 1, 60), true, false)) {
            return;
        }
        if ($this->netBudget($room, $userId, 1)) {
            \App\Models\OnlineNetEvent::create(['room_id' => $room->id, 'user_id' => $userId, 'at' => now(), 'kind' => $kind, 'detail' => $detail]);
        }
    }

    /** سقفِ رویداد برای هر نفر در هر کلاس (۶۰۰) تا مرورگرِ خراب پایگاه‌داده را پر نکند. */
    private function netBudget(OnlineRoom $room, int $userId, int $n): bool
    {
        $store = self::cache();
        if (! $store) {
            return true;
        }
        $key = "oc:nev:{$room->id}:{$userId}";
        $used = (int) rescue(fn () => $store->get($key, 0), 0, false);
        if ($used + $n > 600) {
            return false;
        }
        rescue(fn () => $store->put($key, $used + $n, now()->addHours(12)), null, false);

        return true;
    }

    private static function num(mixed $v, int $max): ?int
    {
        return is_numeric($v) ? (int) max(0, min($max, round((float) $v))) : null;
    }

    /** {uid: {q, srt, mrt, loss, fl, rc, at}} برای نشانِ 🟢🟡🔴 کنارِ هر نفر (کش ۱۰ ثانیه‌ای). */
    public function nets(OnlineRoom $room): ?array
    {
        if (! self::netReady()) {
            return null;
        }
        $read = fn () => OnlineParticipant::where('room_id', $room->id)->whereNotNull('net')->pluck('net', 'user_id')
            ->map(fn ($j) => json_decode((string) $j, true))->filter(fn ($x) => is_array($x) && ($x['at'] ?? 0) > now()->getTimestamp() - 90)->all();
        $store = self::cache();

        return $store ? rescue(fn () => $store->remember('oc:nets:' . $room->id, 10, $read), $read, false) : $read();
    }

    /**
     * «🔌 اتصال و قطعی‌ها» در گزارشِ جلسه: برای هر نفر چند بار و چقدر قطع شد، و تشخیصِ این‌که
     * قطعی‌ها هم‌زمان برای همه بود (سرور) یا فقط برای یک نفر (اینترنتِ خودش).
     */
    public function netReport(OnlineRoom $room): ?array
    {
        if (! self::netReady()) {
            return null;
        }
        // فقط همین جلسه (کلاس‌های تکراری هر بار از صفر شروع می‌شوند)
        $ev = \App\Models\OnlineNetEvent::where('room_id', $room->id)
            ->when($room->started_at, fn ($q) => $q->where('at', '>=', $room->started_at->copy()->subMinutes(2)))
            ->orderBy('at')->limit(20000)->get(['user_id', 'at', 'kind', 'detail']);
        $parts = OnlineParticipant::with('user:id,name')->where('room_id', $room->id)->get()->keyBy('user_id');
        $bad = ['sync_fail', 'media_reconnecting', 'media_lost', 'media_fail', 'offline'];
        $people = $parts->map(function ($p) use ($ev) {
            $mine = $ev->where('user_id', $p->user_id);
            $net = json_decode((string) ($p->net ?? ''), true) ?: [];
            $sf = $mine->where('kind', 'sync_fail');

            return [
                'id' => (int) $p->user_id, 'name' => $p->user?->name ?? '—', 'role' => $p->role,
                'media_drops' => $mine->whereIn('kind', ['media_reconnecting', 'media_lost', 'media_fail'])->count(),
                'media_down' => (int) $mine->where('kind', 'media_reconnected')->sum(fn ($e) => (int) $e->detail),
                'sync_fails' => $sf->count(),
                'codes' => $sf->pluck('detail')->filter()->countBy()->sortDesc()->take(3)->all(),
                'offline' => $mine->where('kind', 'offline')->count(),
                'slow' => $mine->where('kind', 'srv_slow')->count(),
                'poor' => $mine->where('kind', 'quality')->whereIn('detail', ['poor', 'lost'])->count(),
                'rec' => $mine->whereIn('kind', ['rec_error', 'rec_lag'])->count(),
                'uploads' => $mine->where('kind', 'upload_fail')->count(),
                'srt' => $net['srt'] ?? null, 'mrt' => $net['mrt'] ?? null, 'loss' => $net['loss'] ?? null, 'q' => $net['q'] ?? null,
            ];
        })->sortByDesc(fn ($r) => $r['media_drops'] + $r['sync_fails'] + $r['offline'])->values();

        // دقیقه‌هایی که بیشترِ نفرات با هم مشکل داشتند
        $n = max(1, $parts->count());
        $byMin = $ev->whereIn('kind', $bad)->groupBy(fn ($e) => $e->at->format('Y-m-d H:i'));
        $shared = $byMin->map(fn ($g, $m) => [
            'at' => \App\Support\Jalali::fa(substr($m, 11)),
            'users' => $g->pluck('user_id')->unique()->count(),
            'media' => $g->whereIn('kind', ['media_reconnecting', 'media_lost', 'media_fail'])->pluck('user_id')->unique()->count(),
            'site' => $g->where('kind', 'sync_fail')->pluck('user_id')->unique()->count(),
        ])->filter(fn ($x) => $x['users'] >= max(2, (int) ceil($n * 0.5)))->values();

        $codes = $ev->where('kind', 'sync_fail')->pluck('detail')->filter()->countBy();
        $limit = (int) (($codes['508'] ?? 0) + ($codes['503'] ?? 0) + ($codes['429'] ?? 0));
        $slow = $ev->where('kind', 'srv_slow')->count();
        $alone = $people->filter(fn ($r) => ($r['media_drops'] + $r['sync_fails'] + $r['offline']) >= 2)->count();

        $verdict = [];
        if ($limit > 0 || $slow >= 3) {
            $verdict[] = ['level' => 'bad', 'text' => 'هاستِ سایت (cPanel) زیرِ بار کم آورد'
                . ($limit ? ' — ' . \App\Support\Jalali::fa((string) $limit) . ' بار خطای ۵۰۳/۵۰۸ (سقفِ منابعِ هاست)' : '')
                . ($slow ? ' — ' . \App\Support\Jalali::fa((string) $slow) . ' بار کندیِ پردازشِ سرور' : '')
                . '. در cPanel ← Resource Usage بخشِ Faults را ببینید یا منابعِ هاست را بیشتر کنید.'];
        }
        foreach ($shared->take(5) as $x) {
            $verdict[] = ['level' => 'bad', 'text' => 'ساعتِ ' . $x['at'] . ': ' . \App\Support\Jalali::fa((string) $x['users']) . ' نفر با هم قطع شدند → مشکل از '
                . ($x['media'] >= $x['site'] ? 'سرورِ رسانه یا مسیرِ اینترنت تا آن' : 'سرورِ سایت') . ' بود، نه اینترنتِ تک‌تکِ افراد.'];
        }
        if ($shared->isEmpty() && $alone) {
            $verdict[] = ['level' => 'warn', 'text' => 'قطعی‌ها هم‌زمان نبود؛ ' . \App\Support\Jalali::fa((string) $alone) . ' نفر جدا جدا قطع و وصل شدند → اینترنتِ خودِ همان افراد ضعیف بوده است.'];
        }
        if (! $verdict) {
            $verdict[] = ['level' => 'ok', 'text' => $ev->isEmpty() ? 'رویدادِ اتصالی ثبت نشد.' : 'اتصالِ کلاس پایدار بود.'];
        }

        return ['verdict' => $verdict, 'people' => $people->all(), 'shared' => $shared->all(), 'events' => $ev->count()];
    }

    /** ثبتِ یک پیامِ اتصال برای نفرِ دیگر. */
    public function signal(OnlineRoom $room, int $from, int $to, string $kind, ?string $payload): void
    {
        DB::table('online_signals')->insert(['room_id' => $room->id, 'from_id' => $from, 'to_id' => $to, 'kind' => $kind,
            'payload' => $payload, 'created_at' => now()]);
        if (random_int(1, 40) === 1) {
            DB::table('online_signals')->where('created_at', '<', now()->subMinutes(3))->delete();
        }
    }

    // ── شروع و پایان ────────────────────────────────────────────────────

    public function start(OnlineRoom $room): void
    {
        if ($room->live()) {
            return;
        }
        $room->forceFill(['status' => 'live', 'started_at' => now(), 'ended_at' => null, 'host_seen_at' => now(),
            'media' => OnlineAccess::media(), 'xp_done' => false])->save();
        // هر جلسه از صفر: اجازه‌های جلسه‌ی قبل (میکروفون/دوربین/تخته، دستِ بالا، «میکِ همه باز») نماند
        // و حضور/ستاره/اخراجِ جلسه‌ی قبل هم پاک می‌شود تا گزارش و امتیازِ حضورِ این جلسه درست باشد
        OnlineParticipant::where('room_id', $room->id)->where('role', 'student')
            ->update(['can_speak' => false, 'can_video' => false, 'can_draw' => false, 'hand_at' => null]);
        OnlineParticipant::where('room_id', $room->id)
            ->update(['seconds' => 0, 'joins' => 0, 'stars' => 0, 'xp' => 0, 'kicked' => false, 'left_at' => now(),
                'mic_seconds' => 0, 'cam_seconds' => 0, 'talk_seconds' => 0, 'hands' => 0, 'nudges' => 0, 'nudge' => null]);
        if (self::netReady()) {
            OnlineParticipant::where('room_id', $room->id)->update(['net' => null]);
        }
        $room->setOpts(['open_mics' => false, 'playing' => null, 'spotlight' => null, 'view' => null, 'recording' => false,
            'timer_end' => null, 'announce' => null]);
        $room->bump();
        $this->announce($room);
    }

    /** پایانِ کلاس: ثبتِ زمانِ حضور و امتیازِ حضور. */
    public function end(OnlineRoom $room, ?User $by): void
    {
        if ($room->ended()) {
            return;
        }
        // فقط یک درخواست کلاس را می‌بندد (چند همگام‌سازیِ هم‌زمان قبلاً امتیازِ حضور را چند بار می‌داد)
        $at = now();
        if (! OnlineRoom::whereKey($room->id)->where('status', '!=', 'ended')->update(['status' => 'ended', 'ended_at' => $at])) {
            $room->refresh();

            return;
        }
        $room->forceFill(['status' => 'ended', 'ended_at' => $at])->syncOriginalAttributes(['status', 'ended_at']);
        foreach (OnlineParticipant::where('room_id', $room->id)->whereNull('left_at')->get() as $p) {
            if ($p->online()) {
                $this->touch($p, true);
            }
            $p->forceFill(['left_at' => now(), 'hand_at' => null])->save();
        }
        $room->setOpts(['timer_end' => null, 'recording' => false, 'announce' => null, 'playing' => null, 'spotlight' => null, 'view' => null]);
        DB::table('online_signals')->where('room_id', $room->id)->delete();
        $this->rewardAttendance($room);
    }

    /** امتیازِ حضور: کسی که دستِ‌کم نیمی از کلاس (حداکثر ۱۰ دقیقه) حاضر بوده. */
    public function rewardAttendance(OnlineRoom $room): void
    {
        if ($room->xp_done || ! $room->started_at || $room->space_id) {   // کلاسِ مستقل: بدونِ امتیاز
            return;
        }
        // یک بار و فقط یک بار (حتی با دو درخواستِ هم‌زمان)
        if (! OnlineRoom::whereKey($room->id)->where('xp_done', false)->update(['xp_done' => true])) {
            return;
        }
        $room->forceFill(['xp_done' => true])->syncOriginalAttributes(['xp_done']);
        $length = max(60, ($room->ended_at ?? now())->diffInSeconds($room->started_at, true));
        $need = (int) min(600, $length / 2);
        $teacher = $room->teacher;
        foreach (OnlineParticipant::with('user')->where('room_id', $room->id)->where('role', 'student')->where('seconds', '>=', $need)->get() as $p) {
            if (! $p->user) {
                continue;
            }
            $xp = self::xp($p->user, 'online_attend', self::ATTEND_XP);
            if ($xp > 0) {
                rescue(fn () => $this->game->award($p->user, $xp, '🎥 حضور در کلاسِ آنلاین — ' . $room->title, $teacher, OnlineRoom::class, $room->id), null, true);
                $p->increment('xp', $xp);
            }
        }
    }

    /** ستاره‌ی معلم به یک دانش‌آموز. */
    public function star(OnlineRoom $room, OnlineParticipant $p, ?User $by): int
    {
        $p->increment('stars');
        $xp = $p->user && ! $room->space_id ? self::xp($p->user, 'online_star', self::STAR_XP) : 0;
        if ($xp > 0) {
            rescue(fn () => $this->game->award($p->user, $xp, '⭐ ستاره‌ی کلاسِ آنلاین — ' . $room->title, $by, OnlineRoom::class, $room->id), null, true);
            $p->increment('xp', $xp);
        }
        $room->bump();

        return $xp;
    }

    /** بستنِ نظرسنجی: امتیازِ پاسخِ درست. */
    public function closePoll(OnlineRoom $room, OnlinePoll $poll, ?User $by): void
    {
        // دو بار زدنِ «پایان» یا ساختنِ سؤالِ تازه هم‌زمان: امتیاز فقط یک بار
        $first = $poll->status === 'open' && OnlinePoll::whereKey($poll->id)->where('status', 'open')->update(['status' => 'shown']) > 0;
        if ($first && $poll->correct !== null && $poll->xp > 0 && ! $room->space_id) {
            $ids = DB::table('online_poll_answers')->where('poll_id', $poll->id)->where('choice', $poll->correct)->pluck('user_id');
            foreach (User::whereIn('id', $ids)->get() as $u) {
                $xp = self::xp($u, 'online_poll', (int) $poll->xp);
                if ($xp > 0) {
                    rescue(fn () => $this->game->award($u, $xp, '📊 پاسخِ درست در کلاسِ آنلاین — ' . $room->title, $by, OnlinePoll::class, $poll->id), null, true);
                    OnlineParticipant::where('room_id', $room->id)->where('user_id', $u->id)->increment('xp', $xp);
                }
            }
        }
        $poll->forceFill(['status' => 'shown'])->save();
        $room->bump();
    }

    /** قاعده‌ی امتیازِ مدرسه (صفحه‌ی «مدیریتِ امتیازها»)، اگر نصب باشد. */
    public static function xp(User $student, string $key, int $amount): int
    {
        if (class_exists(\App\Support\XpRules::class) && method_exists(\App\Support\XpRules::class, 'apply')) {
            try {
                return (int) \App\Support\XpRules::apply($student, $key, $amount);
            } catch (\Throwable $e) {
                Log::warning('online xp rule: ' . $e->getMessage());
            }
        }

        return $amount;
    }

    /** اعلان به بچه‌ها: «کلاس شروع شد». */
    public function announce(OnlineRoom $room): void
    {
        rescue(function () use ($room) {
            $ids = $room->space_id ? [] : $room->audienceIds();
            if (! $ids) {
                return;
            }
            $ann = Announcement::create([
                'school_id' => $room->school_id, 'sender_id' => $room->teacher_id, 'audience' => 'personal',
                'title' => '🎥 کلاسِ آنلاین شروع شد — ' . $room->title,
                'body' => 'معلم منتظرِ توست! روی این پیام بزن و وارد کلاس شو. 🌟',
                'link' => route('online.room', $room->id, false),
            ]);
            $ann->recipients()->sync($ids);
        }, null, true);
    }

    /** اعلانِ کلاسِ برنامه‌ریزی‌شده. */
    public function notifyScheduled(OnlineRoom $room): void
    {
        rescue(function () use ($room) {
            $ids = $room->space_id ? [] : $room->audienceIds();
            if (! $ids || ! $room->starts_at) {
                return;
            }
            $ann = Announcement::create([
                'school_id' => $room->school_id, 'sender_id' => $room->teacher_id, 'audience' => 'personal',
                'title' => '🗓️ کلاسِ آنلاین — ' . $room->title,
                'body' => 'زمان: ' . \App\Support\Jalali::format($room->starts_at) . ' ساعت ' . \App\Support\Jalali::fa($room->starts_at->format('H:i'))
                    . '. سرِ وقت از «کلاسِ آنلاین» وارد شو. 🎧',
                'link' => route('online.list', [], false),
            ]);
            $ann->recipients()->sync($ids);
        }, null, true);
    }

    // ── LiveKit ──────────────────────────────────────────────────────────

    /** توکنِ ورود به سرورِ LiveKit (JWT با HS256). */
    public function livekitToken(OnlineRoom $room, User $user, string $role): ?array
    {
        return $this->livekitTokenFor(self::livekitRoom($room), $user, $role);
    }

    /** توکن برای یک اتاقِ دلخواه (کلاس، یا اتاقِ آزمایشِ اتصال). */
    public function livekitTokenFor(string $roomName, User $user, string $role, int $ttl = 6 * 3600): ?array
    {
        $lk = OnlineAccess::livekit();
        if (! $lk) {
            return null;
        }
        $now = time();
        $claims = [
            'iss' => $lk['key'], 'sub' => (string) $user->id, 'name' => $user->name, 'nbf' => $now - 300, 'exp' => $now + $ttl,
            'metadata' => json_encode(['role' => $role], JSON_UNESCAPED_UNICODE),
            'video' => ['room' => $roomName, 'roomJoin' => true, 'canSubscribe' => true, 'canPublish' => true,
                'canPublishData' => true, 'roomAdmin' => $role !== 'student'],
        ];
        // دانش‌آموز فقط میکروفون و دوربین (اشتراکِ صفحه و پخشِ صدا فقط برای معلم)
        if ($role === 'student') {
            $claims['video']['canPublishSources'] = ['microphone', 'camera'];
        }
        $b64 = fn (string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $head = $b64(json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $body = $b64(json_encode($claims, JSON_UNESCAPED_UNICODE));
        $sig = $b64(hash_hmac('sha256', "$head.$body", $lk['secret'], true));

        return ['url' => $lk['url'], 'token' => "$head.$body.$sig"];
    }

    public static function livekitRoom(OnlineRoom $room): string
    {
        return 'starmah-' . $room->school_id . '-' . $room->id;
    }
}
