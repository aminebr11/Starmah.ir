<?php

namespace App\Http\Controllers\Online;

use App\Http\Controllers\Controller;
use App\Models\OnlineRoom;
use App\Models\OnlineSpace;
use App\Models\User;
use App\Models\Setting;
use App\Support\AdminAlert;
use App\Support\Jalali;
use App\Support\OnlineSpaces;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «🎥 کلاسِ آنلاینِ مستقل» — برای کسانی که عضوِ هیچ مدرسه‌ای نیستند (شبیهِ اسکای‌روم):
 * فرمِ درخواست در صفحه‌ی عمومی → تأییدِ ادمینِ کل → لینکِ ثابتِ /c/{code}.
 * روی لینک: «معلمِ کلاسم» با نام کاربری و رمز، «دانش‌آموزم» فقط با نام و نام خانوادگی.
 * خودِ کلاس همان کلاسِ آنلاینِ سایت است (online_rooms با space_id)، بدونِ ضبط و امتیاز.
 */
class SpaceController extends Controller
{
    public static function maxCapacity(): int
    {
        return max(5, min(500, (int) Setting::get('online_space_max', 100)));
    }

    // ── صفحه‌ی عمومی و فرمِ درخواست ─────────────────────────────────────

    public function landing(Request $request): Response
    {
        $track = (string) $request->query('t', '');
        $done = $track !== '' && OnlineSpace::ready() ? OnlineSpace::where('track', $track)->first() : null;

        return Inertia::render('Public/OnlineClass', [
            'durations' => collect(OnlineSpace::DURATIONS)->map(fn ($l, $d) => ['days' => $d, 'label' => $l])->values(),
            'maxCapacity' => self::maxCapacity(),
            'ready' => OnlineSpace::ready(),
            'done' => $done ? ['track' => $done->track, 'title' => $done->title, 'state' => $done->state()] : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        abort_unless(OnlineSpace::ready(), 503, 'این بخش هنوز آماده نیست.');
        // فیلدِ تله: ربات‌ها پرش می‌کنند، آدم‌ها نمی‌بینندش
        if (trim((string) $request->input('website', '')) !== '') {
            return redirect()->route('space.landing');
        }
        $phone = $this->digits((string) $request->input('phone'));
        $request->merge(['phone' => $phone]);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:3', 'max:100'],
            'phone' => ['required', 'regex:/^09\d{9}$/'],
            'email' => ['nullable', 'email', 'max:150'],
            'title' => ['required', 'string', 'min:2', 'max:150'],
            'org' => ['nullable', 'string', 'max:150'],
            'capacity' => ['required', 'integer', 'min:2', 'max:' . self::maxCapacity()],
            'days' => ['required', 'integer', 'in:' . implode(',', array_keys(OnlineSpace::DURATIONS))],
            'starts_on' => ['nullable', 'date', 'after_or_equal:today'],
            'note' => ['nullable', 'string', 'max:1000'],
        ], ['phone.regex' => 'شماره‌ی همراه را مثلِ ۰۹۱۲۳۴۵۶۷۸۹ بنویسید.'], [
            'name' => 'نام و نام خانوادگی', 'phone' => 'شماره‌ی همراه', 'email' => 'ایمیل', 'title' => 'عنوانِ کلاس',
            'org' => 'آموزشگاه', 'capacity' => 'ظرفیت', 'days' => 'مدت', 'starts_on' => 'تاریخِ شروع', 'note' => 'توضیح',
        ]);
        // جلوی سیلِ درخواستِ تکراری از یک شماره
        $pending = OnlineSpace::where('phone', $phone)->where('status', 'pending')->count();
        if ($pending >= 3) {
            return back()->withErrors(['phone' => 'چند درخواستِ شما هنوز در حالِ بررسی است؛ کمی صبر کنید.'])->withInput();
        }
        // حداکثر ۵ درخواست در ساعت از هر IP (با پیامِ روشن روی همان فرم، نه صفحه‌ی خطا)
        $key = 'space-request:' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return back()->withErrors(['name' => 'درخواست‌های زیادی فرستاده شده؛ حدودِ ' . Jalali::fa((string) ceil(RateLimiter::availableIn($key) / 60)) . ' دقیقه‌ی دیگر دوباره امتحان کنید.'])->withInput();
        }
        RateLimiter::hit($key, 3600);

        $space = OnlineSpace::create([
            'track' => OnlineSpaces::newCode('track', 6), 'title' => trim($data['title']), 'name' => trim($data['name']), 'phone' => $phone,
            'email' => $data['email'] ?? null, 'org' => $data['org'] ?? null, 'note' => $data['note'] ?? null,
            'capacity_req' => (int) $data['capacity'], 'capacity' => (int) $data['capacity'], 'days_req' => (int) $data['days'],
            'starts_on' => $data['starts_on'] ?? null, 'status' => 'pending', 'ip' => $request->ip(),
        ]);
        // ۱) پیامک به ادمینِ کل  ۲) زنگوله‌ی ادمین (از روی همین ردیف ساخته می‌شود)  ۳) پیامکِ «ثبت شد» به درخواست‌دهنده
        AdminAlert::send('online_space', "درخواستِ تازه‌ی کلاسِ آنلاینِ مستقل:\n«{$space->title}»\n{$space->name} - {$space->phone}\n"
            . 'ظرفیت ' . Jalali::fa((string) $space->capacity_req) . ' نفر، ' . (OnlineSpace::DURATIONS[$space->days_req] ?? $space->days_req . ' روز')
            . "\nبررسی: " . url('/admin/online/spaces'));
        rescue(fn () => User::whereHas('roles', fn ($q) => $q->where('name', \App\Support\Roles::SUPER_ADMIN))->get()
            ->each(fn ($u) => \App\Support\Notifications::forget($u)), null, false);
        OnlineSpaces::sms($space, "{$space->name} عزیز، درخواستِ کلاسِ آنلاینِ «{$space->title}» ارسال شد.\n"
            . "نتیجه‌ی بررسی از طریقِ پیامکِ کوتاه به شما اعلام خواهد شد.\nکدِ پیگیری: {$space->track}", 'request');

        return redirect()->route('space.landing', ['t' => $space->track]);
    }

    // ── صفحه‌ی لینکِ کلاس ────────────────────────────────────────────────

    public function show(Request $request, string $code): Response
    {
        $space = $this->space($code);
        $user = $request->user();
        $mine = OnlineSpaces::of($user) === $space->id;
        $isHost = $mine && (int) $user->id === (int) $space->host_id;
        $live = $space->usable() ? $space->liveRoom() : null;

        return Inertia::render('Online/Space', [
            'space' => [
                'code' => $space->code, 'title' => $space->title, 'host' => $space->name, 'org' => $space->org,
                'state' => $space->state(), 'capacity' => (int) $space->capacity,
                'starts' => $space->starts_on ? Jalali::format($space->starts_on) : null,
                'expires' => $space->expires_at ? Jalali::format($space->expires_at) : null,
                'live' => $live ? $live->id : null, 'link' => $space->link(),
            ],
            'me' => $user ? ['kind' => $isHost ? 'host' : ($mine ? 'guest' : 'other'), 'name' => $user->name] : null,
            'sessions' => $isHost ? $this->sessions($space) : [],
            'username' => $isHost ? OnlineSpaces::username($space) : null,
        ]);
    }

    /** «🎒 دانش‌آموزم»: ورود فقط با نام و نام خانوادگی. */
    public function guest(Request $request, string $code): RedirectResponse
    {
        $space = $this->space($code);
        abort_unless($space->usable(), 403, $this->closedText($space));
        $name = OnlineSpaces::cleanName((string) $request->input('name'));
        if (! $name) {
            return back()->withErrors(['name' => 'نام و نام خانوادگیِ کامل را بنویس (مثلاً: علی رضایی).']);
        }
        $user = $request->user();
        if (! $user || OnlineSpaces::of($user) !== $space->id || (int) $user->id === (int) $space->host_id) {
            $user = OnlineSpaces::guestFor($space, $name);
            Auth::login($user, true);
            $request->session()->regenerate();
        } elseif ($user->name !== $name) {
            $user->forceFill(['name' => $name])->save();
        }
        $live = $space->liveRoom();

        return $live ? redirect()->route('online.room', $live) : redirect()->route('space.show', $space->code);
    }

    /** «👩‍🏫 معلمِ کلاسم»: نام کاربری (شماره‌ی همراه) و رمز، فقط برای برگزارکننده‌ی همین کلاس. */
    public function host(Request $request, string $code): RedirectResponse
    {
        $space = $this->space($code);
        $key = 'space-host:' . $space->id . ':' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return back()->withErrors(['password' => 'چند بار اشتباه زدید؛ ' . RateLimiter::availableIn($key) . ' ثانیه‌ی دیگر دوباره امتحان کنید.']);
        }
        $host = $space->host_id ? \App\Models\User::find($space->host_id) : null;
        $ok = $host && $this->digits((string) $request->input('username')) === $space->phone
            && $host->password && Hash::check((string) $request->input('password'), $host->password);
        if (! $ok) {
            RateLimiter::hit($key, 300);

            return back()->withErrors(['password' => 'نام کاربری یا رمز درست نیست.']);
        }
        RateLimiter::clear($key);
        Auth::login($host, true);
        $request->session()->regenerate();

        return redirect()->route('space.show', $space->code);
    }

    /** برگزارکننده: «📊 گزارشِ کلاس» (همه‌ی جلسه‌ها، قابلِ چاپ). */
    public function report(Request $request, string $code): Response
    {
        $space = $this->space($code);
        abort_unless((int) $request->user()->id === (int) $space->host_id, 403);

        return Inertia::render('Online/SpaceReport', ['r' => OnlineSpaces::report($space), 'back' => route('space.show', $space->code)]);
    }

    /** برگزارکننده: «▶ شروعِ کلاس» (یا ادامه‌ی کلاسِ زنده). */
    public function start(Request $request, string $code): RedirectResponse
    {
        $space = $this->space($code);
        abort_unless((int) $request->user()->id === (int) $space->host_id, 403);
        abort_unless($space->usable(), 403, $this->closedText($space));
        $room = DB::transaction(function () use ($space) {
            $s = OnlineSpace::whereKey($space->id)->lockForUpdate()->first();
            $cur = $s->room_id ? OnlineRoom::find($s->room_id) : null;
            if ($cur && ! $cur->ended()) {
                return $cur;   // زنده یا هنوز شروع‌نشده: همان
            }
            $room = OnlineRoom::create(['school_id' => 0, 'space_id' => $s->id, 'teacher_id' => $s->host_id, 'classroom_id' => null,
                'title' => $s->title, 'status' => 'scheduled', 'settings' => ['chat' => true, 'page' => 0, 'stage' => 'board']]);
            $s->forceFill(['room_id' => $room->id])->save();

            return $room;
        });

        return redirect()->route('online.room', $room);
    }

    /** «منتظرِ معلم»: صفحه‌ی لینک هر چند ثانیه می‌پرسد کلاس شروع شده یا نه. */
    public function status(string $code): JsonResponse
    {
        $space = $this->space($code);
        $live = $space->usable() ? $space->liveRoom() : null;

        return response()->json(['state' => $space->state(), 'live' => $live?->id, 'url' => $live ? route('online.room', $live) : null]);
    }

    /** برگزارکننده: تغییرِ رمز. */
    public function password(Request $request, string $code): RedirectResponse
    {
        $space = $this->space($code);
        $user = $request->user();
        abort_unless((int) $user->id === (int) $space->host_id, 403);
        $request->validate(['current' => 'required|string', 'password' => 'required|string|min:6|max:64|confirmed'], [],
            ['current' => 'رمزِ فعلی', 'password' => 'رمزِ تازه']);
        if (! Hash::check((string) $request->input('current'), (string) $user->password)) {
            return back()->withErrors(['current' => 'رمزِ فعلی درست نیست.']);
        }
        $user->forceFill(['password' => (string) $request->input('password')])->save();

        return back()->with('toast', '🔑 رمز عوض شد.');
    }

    /** خروج از حسابِ کلاس (مثلاً ورود با نامِ دیگر روی همین دستگاه). */
    public function leave(Request $request, string $code): RedirectResponse
    {
        if (OnlineSpaces::of($request->user()) !== null) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return redirect()->route('space.show', $code);
    }

    // ── کمکی ────────────────────────────────────────────────────────────

    private function space(string $code): OnlineSpace
    {
        abort_unless(OnlineSpace::ready(), 404);

        return OnlineSpace::where('code', strtolower($code))->whereIn('status', ['active', 'disabled'])->firstOrFail();
    }

    private function closedText(OnlineSpace $s): string
    {
        return match ($s->state()) {
            'expired' => 'مهلتِ این کلاس تمام شده است.',
            'soon' => 'این کلاس از ' . Jalali::format($s->starts_on) . ' شروع می‌شود.',
            default => 'این کلاس فعلاً غیرفعال است.',
        };
    }

    private function digits(string $v): string
    {
        $v = strtr($v, ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        $v = preg_replace('/\D+/', '', $v);
        if (str_starts_with($v, '98') && strlen($v) === 12) {
            $v = '0' . substr($v, 2);
        }
        if (strlen($v) === 10 && str_starts_with($v, '9')) {
            $v = '0' . $v;
        }

        return $v;
    }

    /** جلسه‌های گذشته‌ی این فضا (برای داشبوردِ برگزارکننده). */
    private function sessions(OnlineSpace $space): array
    {
        $rooms = OnlineRoom::where('space_id', $space->id)->whereNotNull('started_at')->latest('started_at')->limit(30)->get();
        $counts = DB::table('online_participants')->whereIn('room_id', $rooms->pluck('id'))->where('role', 'student')
            ->selectRaw('room_id, count(*) n')->groupBy('room_id')->pluck('n', 'room_id');

        return $rooms->map(fn ($r) => [
            'id' => $r->id, 'live' => $r->live(), 'url' => route('online.room', $r), 'print' => route('online.print', $r),
            'date' => Jalali::format($r->started_at) . ' ساعت ' . Jalali::fa($r->started_at->format('H:i')),
            'minutes' => (int) round(($r->ended_at ?? now())->diffInSeconds($r->started_at, true) / 60),
            'count' => (int) ($counts[$r->id] ?? 0),
        ])->all();
    }
}
