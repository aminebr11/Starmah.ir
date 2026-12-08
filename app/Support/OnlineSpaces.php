<?php

namespace App\Support;

use App\Models\OnlineRoom;
use App\Models\OnlineSpace;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * «کلاسِ آنلاینِ مستقل»: حساب‌های برگزارکننده و مهمان و نقششان در کلاس.
 *
 * برگزارکننده و مهمان‌ها کاربرانِ بی‌مدرسه، بی‌نقش، بی‌شماره و بی‌ایمیل‌اند؛ برچسبشان در users.settings:
 * {"space": id, "space_role": "host"|"guest"}. پس از صفحه‌ی ورودِ اصلیِ سایت نمی‌شود با آن‌ها وارد شد
 * و میان‌افزارِ SpaceSandbox جز کلاسِ خودشان جایی را نشانشان نمی‌دهد.
 */
class OnlineSpaces
{
    /** شناسه‌ی فضای این کاربر (اگر حسابِ کلاسِ مستقل باشد). */
    public static function of(?User $user): ?int
    {
        $id = $user?->settings['space'] ?? null;

        return $id ? (int) $id : null;
    }

    /**
     * بانکِ سؤالاتی که ادمین برای آزمونِ کلاسیِ این کلاسِ مستقل باز کرده (شناسه‌ی مدرسه)، یا null.
     * فقط تا وقتی کلاس معتبر است (فعال و در مهلت).
     */
    public static function examSchool(OnlineRoom $room): ?int
    {
        if (! $room->space_id || ! OnlineSpace::examReady()) {
            return null;
        }
        $space = OnlineSpace::find($room->space_id);

        return $space && $space->usable() && $space->exam_school_id ? (int) $space->exam_school_id : null;
    }

    /** همان، برای کاربرِ برگزارکننده‌ی یک فضا (برای بانکِ سؤالات). */
    public static function examSchoolOf(User $user): ?int
    {
        $id = self::of($user);
        if (! $id || ! OnlineSpace::examReady()) {
            return null;
        }
        $space = OnlineSpace::find($id);

        return $space && $space->usable() && (int) $space->host_id === (int) $user->id && $space->exam_school_id ? (int) $space->exam_school_id : null;
    }

    public static function isHost(?User $user): bool
    {
        return self::of($user) !== null && ($user->settings['space_role'] ?? '') === 'host';
    }

    /**
     * نقش در کلاسی که به یک فضا تعلق دارد: host (برگزارکننده)، observer (ادمینِ کل)، student (مهمانِ همین فضا) یا null.
     * فقط برای اتاق‌هایی صدا زده می‌شود که space_id دارند.
     */
    public static function roleIn(User $user, OnlineRoom $room): ?string
    {
        if ((int) $room->teacher_id === (int) $user->id) {
            return 'host';
        }
        if ($user->hasRole(Roles::SUPER_ADMIN)) {
            return 'observer';
        }
        if (self::of($user) !== (int) $room->space_id) {
            return null;
        }
        $space = OnlineSpace::find($room->space_id);
        if (! $space || ! $space->usable()) {
            return null;
        }
        // معلمِ خودِ کلاس وقتی ادمینِ کل کلاس را «در دست گرفته»: کنترل‌های ناظر را دارد، نه دانش‌آموز
        if ((int) $space->host_id === (int) $user->id) {
            return 'observer';
        }

        return 'student';
    }

    /** نام و نام خانوادگیِ تمیز (یک فاصله بینِ بخش‌ها، ی/ک فارسی)؛ null اگر نام خانوادگی ندارد. */
    public static function cleanName(string $name): ?string
    {
        // نیم‌فاصله درونِ نام می‌ماند (محمد‌حسین)؛ نام و نام خانوادگی با فاصله جدا می‌شوند
        $n = preg_replace('/^[\s\x{200c}]+|[\s\x{200c}]+$/u', '', preg_replace('/\s+/u', ' ', str_replace(['ي', 'ك'], ['ی', 'ک'], strip_tags($name))));
        $parts = array_values(array_filter(explode(' ', $n), fn ($w) => mb_strlen(preg_replace('/\x{200c}/u', '', $w)) >= 2));
        if (count($parts) < 2 || mb_strlen($n) < 5 || mb_strlen($n) > 60) {
            return null;
        }

        return $n;
    }

    /**
     * حسابِ مهمانِ این نام در این فضا. مهمانی با همین نام که الان در کلاس نیست، همان حساب را می‌گیرد
     * (فهرستِ نفرات دو «علی رضایی» نمی‌شود و بیرون‌گذاشته همچنان بیرون می‌ماند).
     */
    public static function guestFor(OnlineSpace $space, string $name): User
    {
        $online = $space->room_id
            ? DB::table('online_participants')->where('room_id', $space->room_id)->whereNull('left_at')
                ->where('last_seen_at', '>=', now()->subSeconds(\App\Models\OnlineParticipant::ONLINE_SEC))->pluck('user_id')->all()
            : [];
        $same = User::where('name', $name)->whereNull('school_id')->whereNull('phone')->whereNull('email')
            ->where('settings', 'like', '%"space":' . $space->id . ',%')->whereNotIn('id', $online ?: [0])->first();
        if ($same && self::of($same) === $space->id && ($same->settings['space_role'] ?? '') === 'guest') {
            return $same;
        }

        return User::create(['name' => $name, 'school_id' => null, 'phone' => null, 'email' => null, 'password' => null,
            'is_active' => true, 'settings' => ['space' => $space->id, 'space_role' => 'guest']]);
    }

    /** برگزارکننده‌ی فضا (ساخت یا رمزِ تازه). خروجی: [user, رمزِ خام] */
    public static function issueHost(OnlineSpace $space): array
    {
        $pass = (string) random_int(10000000, 99999999);
        $host = $space->host_id ? User::find($space->host_id) : null;
        if (! $host) {
            $host = User::create(['name' => $space->name, 'school_id' => null, 'phone' => null, 'email' => null, 'password' => $pass,
                'is_active' => true, 'settings' => ['space' => $space->id, 'space_role' => 'host']]);
            $space->forceFill(['host_id' => $host->id])->save();
        } else {
            $host->forceFill(['password' => $pass, 'name' => $space->name])->save();
        }

        return [$host, $pass];
    }

    /** نام کاربریِ برگزارکننده: همان شماره‌ی همراهِ درخواست. */
    public static function username(OnlineSpace $space): string
    {
        return (string) $space->phone;
    }

    /** متنِ پیامک/کپیِ مشخصاتِ ورود. */
    public static function credentialsText(OnlineSpace $space, string $pass): string
    {
        return "کلاسِ آنلاینِ «{$space->title}» فعال شد.\n"
            . 'لینکِ کلاس: ' . $space->link() . "\n"
            . 'نام کاربری: ' . self::username($space) . "\n"
            . "رمز: {$pass}\n"
            . 'اعتبار تا: ' . ($space->expires_at ? Jalali::format($space->expires_at) : '—') . "\n"
            . 'دانش‌آموزان با همین لینک و فقط با نوشتنِ نام و نام خانوادگی وارد می‌شوند.';
    }

    /**
     * پیامک به درخواست‌دهنده/برگزارکننده از همان مسیرِ اصلیِ پیامکِ سایت (SmsGateway)، تا هر ارسال —
     * موفق یا ناموفق، با علتِ خطا — در «سامانه‌ی پیامک ← گزارش» ثبت شود. شکلک‌ها حذف می‌شوند
     * (بعضی سامانه‌ها پیامِ شکلک‌دار را رد می‌کنند). خروجی: ['ok' => bool, 'message' => string]
     */
    public static function sms(OnlineSpace $space, string $text, string $kind): array
    {
        $body = self::plain($text) . "\nستاره ماه";
        $res = rescue(fn () => SmsGateway::sendMany(null, null, [['user' => null, 'phone' => $space->phone]], $body, 'space_' . $kind),
            ['ok' => false, 'message' => 'ارسالِ پیامک با خطا روبه‌رو شد.'], true);

        return ['ok' => (bool) ($res['ok'] ?? false), 'message' => (string) ($res['message'] ?? '')];
    }

    /**
     * گزارشِ کلِ یک کلاسِ مستقل (همه‌ی جلسه‌ها): فهرستِ جلسه‌ها و جمع‌بندیِ هر دانش‌آموز —
     * چند جلسه آمد، چند بار وارد شد، چند دقیقه ماند، صحبت/دوربین/دستِ بالا/پیام.
     * مهمان‌ها با «نام» یکی می‌شوند (کسی که دوباره با همان نام بیاید همان نفر است).
     */
    public static function report(OnlineSpace $space): array
    {
        $rooms = OnlineRoom::where('space_id', $space->id)->whereNotNull('started_at')->orderBy('started_at')->get();
        $ids = $rooms->pluck('id')->all();
        $parts = $ids ? DB::table('online_participants as p')->join('users as u', 'u.id', '=', 'p.user_id')
            ->whereIn('p.room_id', $ids)->where('p.role', 'student')
            ->get(['p.room_id', 'p.user_id', 'u.name', 'p.seconds', 'p.joins', 'p.talk_seconds', 'p.cam_seconds', 'p.hands', 'p.stars', 'p.joined_at', 'p.last_seen_at']) : collect();
        $msgs = $ids ? DB::table('online_messages')->whereIn('room_id', $ids)->where('kind', 'chat')
            ->selectRaw('room_id, user_id, count(*) n')->groupBy('room_id', 'user_id')->get() : collect();
        $msgBy = $msgs->groupBy('user_id')->map(fn ($g) => (int) $g->sum('n'));
        $msgRoom = $msgs->groupBy('room_id')->map(fn ($g) => (int) $g->sum('n'));
        $byRoom = $parts->groupBy('room_id');

        $sessions = $rooms->map(fn (OnlineRoom $r) => [
            'id' => $r->id, 'live' => $r->live(),
            'date' => Jalali::format($r->started_at), 'time' => Jalali::fa($r->started_at->format('H:i')) . ($r->ended_at ? ' تا ' . Jalali::fa($r->ended_at->format('H:i')) : ''),
            'minutes' => (int) round(($r->ended_at ?? now())->diffInSeconds($r->started_at, true) / 60),
            'present' => (int) ($byRoom[$r->id] ?? collect())->count(), 'msgs' => (int) ($msgRoom[$r->id] ?? 0),
            'print' => route('online.print', $r),
        ])->values();

        $students = $parts->groupBy(fn ($p) => trim((string) $p->name))->map(function ($g, $name) use ($msgBy, $rooms) {
            $first = $g->min('joined_at');
            $last = $g->max('last_seen_at');

            return [
                'name' => $name ?: '—',
                'sessions' => $g->pluck('room_id')->unique()->count(), 'of' => $rooms->count(),
                'joins' => (int) $g->sum('joins'), 'minutes' => intdiv((int) $g->sum('seconds'), 60),
                'talk' => round((int) $g->sum('talk_seconds') / 60, 1), 'cam' => intdiv((int) $g->sum('cam_seconds'), 60),
                'hands' => (int) $g->sum('hands'), 'stars' => (int) $g->sum('stars'),
                'msgs' => (int) $g->pluck('user_id')->unique()->sum(fn ($id) => $msgBy[$id] ?? 0),
                'first' => $first ? Jalali::format(\Illuminate\Support\Carbon::parse($first)) : null,
                'last' => $last ? Jalali::format(\Illuminate\Support\Carbon::parse($last)) : null,
            ];
        })->sortBy([['sessions', 'desc'], ['minutes', 'desc']])->values();

        return [
            'title' => $space->title, 'host' => $space->name, 'org' => $space->org, 'phone' => $space->phone,
            'capacity' => (int) $space->capacity, 'state' => $space->state(),
            'starts' => $space->starts_on ? Jalali::format($space->starts_on) : null,
            'expires' => $space->expires_at ? Jalali::format($space->expires_at) : null,
            'now' => Jalali::format(now()) . ' ساعت ' . Jalali::fa(now()->format('H:i')),
            'totals' => [
                'sessions' => $rooms->count(), 'minutes' => (int) $sessions->sum('minutes'), 'students' => $students->count(),
                'joins' => (int) $students->sum('joins'), 'msgs' => (int) $msgs->sum('n'),
                'avg' => $rooms->count() ? round($sessions->avg('present'), 1) : 0,
            ],
            'sessions' => $sessions->reverse()->values(), 'students' => $students,
        ];
    }

    /** متنِ بی‌شکلک برای پیامک. */
    public static function plain(string $text): string
    {
        $t = preg_replace('/[\x{1F000}-\x{1FAFF}\x{2600}-\x{27BF}\x{2B00}-\x{2BFF}\x{FE0F}\x{200D}\x{20E3}]/u', '', $text);

        return trim(preg_replace('/[ \t]{2,}/u', ' ', preg_replace('/^[ \t]+/mu', '', $t)));
    }

    /** کدِ تصادفیِ یکتا (بدونِ حروفِ گیج‌کننده). */
    public static function newCode(string $col, int $len): string
    {
        do {
            $c = Str::lower(substr(str_replace(['0', 'o', '1', 'l', 'i'], '', Str::random($len * 2)), 0, $len));
        } while (strlen($c) < $len || OnlineSpace::where($col, $c)->exists());

        return $c;
    }

    /** پایانِ کلاسِ زنده‌ی فضایی که دیگر معتبر نیست (منقضی/غیرفعال). */
    public static function enforce(OnlineRoom $room): void
    {
        if (! $room->space_id || ! $room->live()) {
            return;
        }
        $space = OnlineSpace::find($room->space_id);
        if (! $space || ! $space->usable()) {
            app(\App\Services\OnlineClassService::class)->end($room, null);
        }
    }
}
