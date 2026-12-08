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

        return $space && $space->usable() ? 'student' : null;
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
        return "🎥 کلاسِ آنلاینِ «{$space->title}» فعال شد.\n"
            . 'لینکِ کلاس: ' . $space->link() . "\n"
            . 'نام کاربری: ' . self::username($space) . "\n"
            . "رمز: {$pass}\n"
            . 'اعتبار تا: ' . ($space->expires_at ? Jalali::format($space->expires_at) : '—') . "\n"
            . 'دانش‌آموزان با همین لینک و فقط با نوشتنِ نام و نام خانوادگی وارد می‌شوند.';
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
