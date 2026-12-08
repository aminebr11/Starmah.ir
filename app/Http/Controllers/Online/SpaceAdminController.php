<?php

namespace App\Http\Controllers\Online;

use App\Http\Controllers\Controller;
use App\Models\OnlineParticipant;
use App\Models\OnlineRoom;
use App\Models\OnlineSpace;
use App\Models\Setting;
use App\Models\User;
use App\Services\OnlineClassService;
use App\Services\SmsService;
use App\Support\Jalali;
use App\Support\OnlineSpaces;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * ادمینِ کل: درخواست‌های «کلاسِ آنلاینِ مستقل» — تأیید (ساختِ لینک و حسابِ برگزارکننده)، رد،
 * فعال/غیرفعال، تمدید، ظرفیت، رمزِ تازه و حذف.
 */
class SpaceAdminController extends Controller
{
    public function index(): Response
    {
        $ready = OnlineSpace::ready();
        $spaces = $ready ? OnlineSpace::latest('id')->limit(500)->get() : collect();
        $liveIds = $spaces->pluck('room_id')->filter()->all();
        $live = $liveIds ? OnlineRoom::whereIn('id', $liveIds)->where('status', 'live')->pluck('id')->flip() : collect();
        $present = $liveIds ? OnlineParticipant::whereIn('room_id', $liveIds)->where('role', 'student')->whereNull('left_at')
            ->where('last_seen_at', '>=', now()->subSeconds(OnlineParticipant::ONLINE_SEC))
            ->selectRaw('room_id, count(*) n')->groupBy('room_id')->pluck('n', 'room_id') : collect();
        $sessions = $ready ? OnlineRoom::whereIn('space_id', $spaces->pluck('id'))->whereNotNull('started_at')
            ->selectRaw('space_id, count(*) n')->groupBy('space_id')->pluck('n', 'space_id') : collect();

        // آخرین پیامکِ هر درخواست (موفق/ناموفق + علت) تا اگر نرسید، ادمین ببیند چرا
        $smsLast = $ready ? \App\Models\SmsMessage::where('kind', 'like', 'space_%')->whereIn('phone', $spaces->pluck('phone')->unique()->values())
            ->latest('id')->limit(1000)->get(['phone', 'kind', 'status', 'error', 'created_at'])->groupBy('phone')->map->first() : collect();
        $kinds = ['space_request' => 'ثبتِ درخواست', 'space_credentials' => 'نام کاربری و رمز', 'space_reject' => 'رد'];

        // «بانکِ سؤالات برای آزمونِ کلاسی»: مدرسه‌هایی که بانکِ سؤال دارند (بیشترین سؤال اول)
        $examReady = $ready && OnlineSpace::examReady();
        $bank = $examReady ? rescue(fn () => \App\Models\SmartQuestionBank::withoutGlobalScopes()->whereNotNull('school_id')
            ->selectRaw('school_id, count(*) n')->groupBy('school_id')->pluck('n', 'school_id'), collect(), false) : collect();
        $schools = $examReady ? \App\Models\School::whereIn('id', $bank->keys()->merge($spaces->pluck('exam_school_id')->filter())->unique()->values())
            ->get(['id', 'name'])->map(fn ($x) => ['id' => $x->id, 'name' => $x->name, 'n' => (int) ($bank[$x->id] ?? 0)])
            ->sortByDesc('n')->values() : collect();
        $schoolName = $schools->pluck('name', 'id');

        return Inertia::render('Admin/OnlineSpaces', [
            'examSchools' => $examReady ? $schools : null,
            'smsInfo' => [
                'enabled' => app(SmsService::class)->enabled(),
                'alert' => (bool) (\App\Support\AdminAlert::settings()['online_space'] ?? true),
                'adminPhones' => User::whereHas('roles', fn ($q) => $q->where('name', \App\Support\Roles::SUPER_ADMIN))
                    ->whereNotNull('phone')->where('phone', '!=', '')->count(),
            ],
            'ready' => $ready,
            // نام کاربری و رمزِ تازه فقط همین یک بار (پس از تأیید یا «رمزِ تازه») نشان داده می‌شود
            'cred' => session('space_cred'),
            'maxCapacity' => SpaceController::maxCapacity(),
            'sms' => app(SmsService::class)->enabled(),
            'durations' => OnlineSpace::DURATIONS,
            'spaces' => $spaces->map(fn (OnlineSpace $s) => [
                'id' => $s->id, 'code' => $s->code, 'track' => $s->track, 'title' => $s->title, 'name' => $s->name, 'phone' => $s->phone,
                'email' => $s->email, 'org' => $s->org, 'note' => $s->note, 'state' => $s->state(),
                'capacity_req' => (int) $s->capacity_req, 'capacity' => (int) $s->capacity, 'days_req' => (int) $s->days_req,
                'starts_on' => $s->starts_on?->format('Y-m-d'), 'starts' => $s->starts_on ? Jalali::format($s->starts_on) : null,
                'expires' => $s->expires_at ? Jalali::format($s->expires_at) : null,
                'left_days' => $s->expires_at && ! $s->expired() ? (int) ceil(now()->diffInHours($s->expires_at, true) / 24) : 0,
                'link' => $s->link(), 'admin_note' => $s->admin_note,
                'live' => $s->room_id && isset($live[$s->room_id]) ? (int) $s->room_id : null,
                'present' => (int) ($present[$s->room_id] ?? 0), 'sessions' => (int) ($sessions[$s->id] ?? 0),
                'exam_school_id' => $s->exam_school_id ? (int) $s->exam_school_id : null,
                'exam_school' => $s->exam_school_id ? ($schoolName[$s->exam_school_id] ?? ('#' . $s->exam_school_id)) : null,
                'sms_last' => ($m = $smsLast[$s->phone] ?? null) ? ['ok' => $m->status === 'sent', 'kind' => $kinds[$m->kind] ?? $m->kind,
                    'error' => $m->error, 'at' => Jalali::format($m->created_at) . ' ' . Jalali::fa($m->created_at->format('H:i'))] : null,
                'at' => $s->created_at ? Jalali::format($s->created_at) . ' ' . Jalali::fa($s->created_at->format('H:i')) : '',
            ])->values(),
        ]);
    }

    public function approve(Request $request, OnlineSpace $space): RedirectResponse
    {
        abort_unless(in_array($space->status, ['pending', 'rejected'], true), 422, 'این درخواست قبلاً تأیید شده است.');
        $d = $request->validate([
            'capacity' => 'required|integer|min:1|max:500', 'days' => 'required|integer|min:1|max:730',
            'starts_on' => 'nullable|date', 'admin_note' => 'nullable|string|max:500',
        ], [], ['capacity' => 'ظرفیت', 'days' => 'مدت', 'starts_on' => 'تاریخِ شروع']);
        $start = ! empty($d['starts_on']) ? \Illuminate\Support\Carbon::parse($d['starts_on'])->startOfDay() : now()->startOfDay();
        $space->forceFill([
            'code' => $space->code ?: OnlineSpaces::newCode('code', 8), 'status' => 'active', 'capacity' => (int) $d['capacity'],
            'starts_on' => $start->toDateString(), 'expires_at' => $start->copy()->addDays((int) $d['days'] - 1)->endOfDay(),
            'reviewed_by' => $request->user()->id, 'admin_note' => $d['admin_note'] ?? $space->admin_note,
        ])->save();
        [, $pass] = OnlineSpaces::issueHost($space);

        return $this->withCredentials($space, $pass, '✅ کلاسِ «' . $space->title . '» فعال شد.');
    }

    public function reject(Request $request, OnlineSpace $space): RedirectResponse
    {
        $d = $request->validate(['admin_note' => 'nullable|string|max:500', 'sms' => 'nullable|boolean']);
        abort_unless($space->status === 'pending', 422);
        $space->forceFill(['status' => 'rejected', 'reviewed_by' => $request->user()->id, 'admin_note' => $d['admin_note'] ?? null])->save();
        $msg = 'درخواست رد شد.';
        if ($request->boolean('sms')) {
            $r = OnlineSpaces::sms($space, "{$space->name} عزیز، درخواستِ کلاسِ آنلاینِ «{$space->title}» فعلاً پذیرفته نشد."
                . (! empty($d['admin_note']) ? "\n" . $d['admin_note'] : ''), 'reject');
            $msg .= $r['ok'] ? ' پیامک فرستاده شد.' : ' پیامک فرستاده نشد: ' . $r['message'];
        }

        return back()->with('toast', $msg);
    }

    /** فعال ⇄ غیرفعال. غیرفعال شدن کلاسِ زنده را می‌بندد. */
    public function toggle(OnlineSpace $space): RedirectResponse
    {
        abort_unless(in_array($space->status, ['active', 'disabled'], true), 422);
        $space->forceFill(['status' => $space->status === 'active' ? 'disabled' : 'active'])->save();
        if ($space->status === 'disabled' && ($room = $space->room_id ? OnlineRoom::find($space->room_id) : null)) {
            OnlineSpaces::enforce($room);
        }

        return back()->with('toast', $space->status === 'active' ? '🟢 کلاس فعال است.' : '🔒 کلاس غیرفعال است.');
    }

    public function extend(Request $request, OnlineSpace $space): RedirectResponse
    {
        $days = (int) $request->validate(['days' => 'required|integer|min:1|max:365'])['days'];
        $from = $space->expires_at && $space->expires_at->isFuture() ? $space->expires_at : now()->endOfDay();
        $space->forceFill(['expires_at' => $from->copy()->addDays($days)])->save();

        return back()->with('toast', '⏳ اعتبار تا ' . Jalali::format($space->expires_at) . ' تمدید شد.');
    }

    public function capacity(Request $request, OnlineSpace $space): RedirectResponse
    {
        $c = (int) $request->validate(['capacity' => 'required|integer|min:1|max:500'])['capacity'];
        $space->forceFill(['capacity' => $c])->save();

        return back()->with('toast', '👥 ظرفیت: ' . Jalali::fa($c) . ' نفر');
    }

    /** «📝 آزمونِ کلاسی با بانکِ سؤالات»: باز کردن (با انتخابِ بانکِ یک مدرسه) یا بستن برای این کلاس. */
    public function exam(Request $request, OnlineSpace $space): RedirectResponse
    {
        abort_unless(OnlineSpace::examReady(), 503, 'ستونِ بانکِ سؤالات هنوز ساخته نشده است (php artisan migrate).');
        $d = $request->validate(['school_id' => 'nullable|integer|exists:schools,id']);
        $sid = ($d['school_id'] ?? null) ? (int) $d['school_id'] : null;
        $space->forceFill(['exam_school_id' => $sid])->save();
        if ($space->room_id) {
            OnlineRoom::whereKey($space->room_id)->first()?->bump();   // دکمه‌ی آزمون در کلاسِ باز هم به‌روز شود
        }

        return back()->with('toast', $sid
            ? '📝 آزمونِ کلاسی با بانکِ سؤالاتِ «' . \App\Models\School::whereKey($sid)->value('name') . '» برای این کلاس باز شد.'
            : '📝 آزمونِ کلاسی برای این کلاس بسته شد.');
    }

    /** رمزِ تازه برای برگزارکننده (رمزِ قبلی دیگر کار نمی‌کند). */
    public function password(OnlineSpace $space): RedirectResponse
    {
        abort_unless($space->code && in_array($space->status, ['active', 'disabled'], true), 422);
        [, $pass] = OnlineSpaces::issueHost($space);

        return $this->withCredentials($space, $pass, '🔑 رمزِ تازه ساخته شد.');
    }

    /** حذفِ کامل: جلسه‌ها، حضور، گفت‌وگو و حساب‌های برگزارکننده و مهمان‌ها. */
    public function destroy(OnlineSpace $space): RedirectResponse
    {
        DB::transaction(function () use ($space) {
            $rooms = OnlineRoom::where('space_id', $space->id)->get();
            foreach ($rooms as $r) {
                if ($r->live()) {
                    app(OnlineClassService::class)->end($r, null);
                }
            }
            $ids = $rooms->pluck('id')->all();
            $users = DB::table('online_participants')->whereIn('room_id', $ids ?: [0])->pluck('user_id')->push($space->host_id)
                ->merge(User::whereNull('school_id')->where('settings->space', $space->id)->pluck('id'))->filter()->unique()->all();
            if ($ids) {
                $polls = DB::table('online_polls')->whereIn('room_id', $ids)->pluck('id')->all();
                DB::table('online_poll_answers')->whereIn('poll_id', $polls ?: [0])->delete();
                foreach (['online_polls', 'online_messages', 'online_participants', 'online_signals', 'online_board_pages'] as $t) {
                    rescue(fn () => DB::table($t)->whereIn('room_id', $ids)->delete(), null, false);
                }
                OnlineRoom::whereIn('id', $ids)->delete();
            }
            // فقط حساب‌هایی که واقعاً مالِ همین فضا هستند
            User::whereIn('id', $users ?: [0])->whereNull('school_id')->get()
                ->filter(fn (User $u) => OnlineSpaces::of($u) === $space->id)->each(fn (User $u) => $u->delete());
            $space->delete();
        });

        return back()->with('toast', '🗑️ کلاس و همه‌ی داده‌هایش حذف شد.');
    }

    /**
     * ادمینِ کل: «▶ ورود به‌عنوانِ معلم» — اگر جلسه‌ای زنده است، آن را در دست می‌گیرد؛ وگرنه خودش جلسه‌ی تازه شروع می‌کند.
     * (برای وقتی که معلم نیامده، یا ادمین می‌خواهد کلاس را خودش برگزار کند.)
     */
    public function start(Request $request, OnlineSpace $space): RedirectResponse
    {
        abort_unless($space->usable(), 422, 'این کلاس الان فعال نیست (منقضی، غیرفعال یا هنوز شروع نشده).');
        $user = $request->user();
        $room = DB::transaction(function () use ($space, $user) {
            $s = OnlineSpace::whereKey($space->id)->lockForUpdate()->first();
            $cur = $s->room_id ? OnlineRoom::find($s->room_id) : null;
            if ($cur && ! $cur->ended()) {
                if ((int) $cur->teacher_id !== (int) $user->id) {
                    $cur->forceFill(['teacher_id' => $user->id])->save();
                    $cur->increment('version');
                    \App\Models\OnlineMessage::create(['room_id' => $cur->id, 'user_id' => $user->id, 'kind' => 'system', 'body' => '👩‍🏫 ادمینِ سایت کلاس را در دست گرفت.']);
                }

                return $cur;
            }
            $room = OnlineRoom::create(['school_id' => 0, 'space_id' => $s->id, 'teacher_id' => $user->id, 'classroom_id' => null,
                'title' => $s->title, 'status' => 'scheduled', 'settings' => ['chat' => true, 'page' => 0, 'stage' => 'board']]);
            $s->forceFill(['room_id' => $room->id])->save();

            return $room;
        });
        rescue(fn () => OnlineClassService::cache()?->forget('oc:role:' . $room->id . ':' . $user->id), null, false);

        return redirect()->route('online.room', $room);
    }

    /** گزارشِ کلِ یک کلاس (همان صفحه‌ی برگزارکننده). */
    public function report(OnlineSpace $space): Response
    {
        return Inertia::render('Online/SpaceReport', ['r' => OnlineSpaces::report($space), 'back' => route('admin.spaces')]);
    }

    /** سقفِ ظرفیتِ فرمِ عمومی. */
    public function settings(Request $request): RedirectResponse
    {
        $max = (int) $request->validate(['max' => 'required|integer|min:5|max:500'])['max'];
        Setting::put('online_space_max', $max);

        return back()->with('toast', 'سقفِ ظرفیتِ درخواست: ' . Jalali::fa($max) . ' نفر');
    }

    /** پیامکِ مشخصاتِ ورود + نمایشِ یک‌باره برای ادمین. */
    private function withCredentials(OnlineSpace $space, string $pass, string $msg): RedirectResponse
    {
        $text = OnlineSpaces::credentialsText($space, $pass);
        // همیشه تلاش می‌شود (حتی اگر سامانه خاموش باشد، علتش در گزارشِ پیامک و همین‌جا دیده می‌شود)
        $sms = OnlineSpaces::sms($space, $text, 'credentials');

        return back()->with('toast', $msg)->with('space_cred', [
            'id' => $space->id, 'text' => $text, 'username' => OnlineSpaces::username($space), 'password' => $pass, 'link' => $space->link(),
            'sms' => $sms['ok'], 'sms_error' => $sms['ok'] ? null : $sms['message'],
        ]);
    }
}
