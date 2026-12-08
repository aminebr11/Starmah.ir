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

        return Inertia::render('Admin/OnlineSpaces', [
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
        if ($request->boolean('sms') && app(SmsService::class)->enabled()) {
            rescue(fn () => app(SmsService::class)->send($space->phone, "درخواستِ کلاسِ آنلاینِ «{$space->title}» فعلاً پذیرفته نشد."
                . (! empty($d['admin_note']) ? "\n" . $d['admin_note'] : '') . "\nستاره ماه"), null, true);
        }

        return back()->with('toast', 'درخواست رد شد.');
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
        $sms = null;
        if (app(SmsService::class)->enabled()) {
            $sms = rescue(fn () => app(SmsService::class)->send($space->phone, $text . "\nستاره ماه"), ['ok' => false], true);
        }

        return back()->with('toast', $msg)->with('space_cred', [
            'id' => $space->id, 'text' => $text, 'username' => OnlineSpaces::username($space), 'password' => $pass, 'link' => $space->link(),
            'sms' => $sms === null ? null : (bool) ($sms['ok'] ?? false),
        ]);
    }
}
