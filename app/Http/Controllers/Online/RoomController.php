<?php

namespace App\Http\Controllers\Online;

use App\Http\Controllers\Controller;
use App\Models\OnlineBoardPage;
use App\Models\OnlineMessage;
use App\Models\OnlineParticipant;
use App\Models\OnlinePoll;
use App\Models\OnlineRoom;
use App\Services\ClassQuestionSources;
use App\Services\OnlineClassService;
use App\Services\OnlineExamService;
use App\Support\Jalali;
use App\Support\OnlineAccess;
use App\Support\OnlineSpaces;
use App\Support\OnlineBoard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * اتاقِ «کلاسِ آنلاین» — یک صفحه برای معلم (host)، دانش‌آموز (student) و ناظر (observer).
 * نقش را سرور تعیین می‌کند (OnlineAccess::roleIn)، نه مرورگر.
 */
class RoomController extends Controller
{
    use \App\Http\Controllers\Concerns\BuildsAiQuestions;

    public function __construct(private OnlineClassService $svc) {}

    /** @return array{0:string,1:?OnlineParticipant} */
    private function ctx(Request $request, OnlineRoom $room, bool $needJoin = true): array
    {
        abort_unless(OnlineAccess::ready(), 503, 'جدول‌های کلاسِ آنلاین هنوز ساخته نشده‌اند.');
        $role = $this->roleOf($request->user(), $room);
        abort_unless($role, 403, 'این کلاس برای حسابِ شما نیست.');
        $p = OnlineParticipant::where('room_id', $room->id)->where('user_id', $request->user()->id)->first();
        if ($needJoin) {
            abort_unless($p && ! $p->kicked, 409, 'اول وارد کلاس شوید.');
        }

        return [$role, $p];
    }

    /**
     * نقشِ کاربر در کلاس. در کلاسِ بزرگ هر نفر هر ۲ ثانیه همگام می‌شود و این بررسی هر بار سه کوئری
     * (نقش، دسترسیِ مدرسه، عضویت در کلاس) داشت؛ ۳۰ ثانیه نگه داشته می‌شود. بیرون گذاشتن از کلاس
     * جداگانه (kicked) و فوری بررسی می‌شود.
     */
    private function roleOf(\App\Models\User $user, OnlineRoom $room): ?string
    {
        if ((int) $room->teacher_id === (int) $user->id) {
            return 'host';
        }
        $store = (float) config('cache.online_reuse', 0.8) > 0 ? OnlineClassService::cache() : null;
        if (! $store) {
            return OnlineAccess::roleIn($user, $room);
        }
        $role = rescue(fn () => $store->remember('oc:role:' . $room->id . ':' . $user->id, 30, fn () => OnlineAccess::roleIn($user, $room) ?? ''), null, false);

        return $role === null ? OnlineAccess::roleIn($user, $room) : ($role ?: null);
    }

    private function moderator(string $role): bool
    {
        return in_array($role, ['host', 'observer'], true);
    }

    public function show(Request $request, OnlineRoom $room): Response
    {
        [$role] = $this->ctx($request, $room, false);
        $room->closeIfAbandoned();
        $user = $request->user();

        return Inertia::render('Online/Room', [
            'room' => ['id' => $room->id, 'title' => $room->title, 'status' => $room->status, 'media' => $room->live() ? $room->media : OnlineAccess::media(),
                'teacher' => $room->teacher?->name, 'teacher_id' => (int) $room->teacher_id, 'classroom' => $room->classroom?->name,
                'starts_at' => $room->starts_at ? Jalali::format($room->starts_at) . ' ساعت ' . Jalali::fa($room->starts_at->format('H:i')) : null,
                'starts_ms' => $room->starts_at?->getTimestampMs(), 'duration' => $room->duration_min,
                'cover' => ManageController::coverUrl($room), 'welcome' => $room->opt('welcome')],
            'me' => ['id' => $user->id, 'name' => $user->name, 'role' => $role],
            'config' => [
                // ادمینِ کل در کلاسِ مستقل: «در دست گرفتن» / «بازگرداندن به معلم»
                'takeover' => $room->space_id && $user->hasRole(\App\Support\Roles::SUPER_ADMIN) && OnlineSpaces::of($user) === null
                    ? ['host' => (int) \App\Models\OnlineSpace::whereKey($room->space_id)->value('host_id')] : null,
                'ice' => OnlineAccess::iceServers(), 'budget' => OnlineAccess::budgetKbps(), 'recording' => OnlineAccess::recordingAllowed() && ! $room->space_id,
                'max' => OnlineAccess::roomMax($room), 'space' => (bool) $room->space_id, 'exam' => $this->examOk($room), 'livekit' => (bool) OnlineAccess::livekit(),
                // برای «پیش‌اتصال» به سرورِ رسانه در لابی (فقط نشانیِ عمومی؛ کلید و رمز هرگز به مرورگر نمی‌رود)
                'lk_origin' => ($lk = OnlineAccess::livekit()) ? preg_replace('#^ws#i', 'http', rtrim((string) ($lk['url'] ?? ''), '/')) ?: null : null,
                // آزمونِ کلاسی: پیوند به گزارشِ کاملِ آزمونِ هوشمند فقط وقتی آزمایشگاه برای معلم روشن است
                'smartlab' => $role === 'host' && \App\Support\SmartLab::enabledFor($user),
                'exam_ready' => \App\Models\OnlineExam::ready()],
            'back' => $room->space_id ? route('space.show', \App\Models\OnlineSpace::whereKey($room->space_id)->value('code') ?? '-') : match ($role) {
                'host' => route('teacher.online'),
                'student' => route('online.list'),
                // ناظر (حسابِ معلم) به صفحه‌ی نظارتِ خودش برمی‌گردد؛ قبلاً به صفحه‌ی مدیرِ مدرسه می‌رفت و «اجازه ندارید» می‌دید
                default => match (true) {
                    $user->hasRole(\App\Support\Roles::SUPER_ADMIN) => route('admin.online'),
                    $user->hasRole(\App\Support\Roles::SCHOOL_ADMIN) => route('school.online'),
                    default => route('teacher.supervise'),
                },
            },
        ]);
    }

    /** ورود به کلاس. */
    public function join(Request $request, OnlineRoom $room): JsonResponse
    {
        [$role] = $this->ctx($request, $room, false);
        if ($role === 'host' && ! $room->live()) {
            if ($room->space_id) {
                abort_unless(\App\Models\OnlineSpace::find($room->space_id)?->usable(), 403, 'مهلتِ این کلاس تمام شده یا غیرفعال است.');
            } else {
                abort_unless(OnlineAccess::canHost($request->user()), 403, 'مدیرِ مدرسه هنوز اجازه‌ی برگزاریِ کلاسِ آنلاین را به شما نداده است.');
            }
            $this->svc->start($room);
        }
        if (! $room->live()) {
            return response()->json(['waiting' => true, 'status' => $room->status, 'starts_ms' => $room->starts_at?->getTimestampMs()]);
        }
        [$p, $error] = $this->svc->join($room, $request->user(), $role);
        if ($error) {
            return response()->json(['error' => $error] + ($p->kicked ? ['kicked' => true] : []), 423);
        }

        return response()->json($this->svc->sync($room->fresh(), $p, []));
    }

    public function sync(Request $request, OnlineRoom $room): JsonResponse
    {
        [$role, $p] = $this->ctx($request, $room, false);
        if ($room->space_id && $role === 'host') {
            OnlineSpaces::enforce($room);   // مهلتِ کلاسِ مستقل تمام شد/غیرفعال شد → کلاس بسته شود
        }
        if (! $room->live()) {
            return response()->json(['status' => $room->status, 'v' => (int) $room->version, 'signals' => [],
                'starts_ms' => $room->starts_at?->getTimestampMs()]);
        }
        if (! $p) {
            return response()->json(['rejoin' => true, 'status' => $room->status]);
        }
        if ($p->kicked) {
            return response()->json(['kicked' => true, 'status' => 'ended']);
        }
        $in = $request->validate(['v' => 'nullable|integer', 'msg' => 'nullable|integer', 'ms' => 'nullable|string|max:40', 'f' => 'nullable|boolean',
            'tk' => 'nullable|array|max:60', 'tk.*' => 'integer|min:0|max:30',
            // «🔌 اتصال»: خلاصه‌ی وضعیت و رویدادهای قطع/وصلِ این نفر
            'net' => 'nullable|array', 'ev' => 'nullable|array|max:10', 'ev.*' => 'array']);

        $out = $this->svc->sync($room, $p, $in);
        // زمانِ پردازشِ همین درخواست در سرورِ سایت: مرورگر آن را از زمانِ کلِ رفت‌وبرگشت جدا می‌کند
        // (کندیِ هاست ≠ کندیِ اینترنت)
        $srv = (int) round((microtime(true) - (defined('LARAVEL_START') ? LARAVEL_START : $request->server('REQUEST_TIME_FLOAT', microtime(true)))) * 1000);
        $out['srv'] = $srv;
        if ($srv > 1500) {
            rescue(fn () => $this->svc->serverNetEvent($room, (int) $p->user_id, 'srv_slow', (string) $srv), null, false);
        }
        if ($room->space_id) {
            $out['tid'] = (int) $room->teacher_id;   // معلمِ کلاس عوض شد (ادمین در دست گرفت/برگرداند) → همه یک بار تازه‌سازی می‌کنند
            if ($role === 'host') {
                $out['exok'] = $this->examOk($room);   // ادمین آزمونِ کلاسی را باز/بسته کرد
            }
        }

        return response()->json($out);
    }

    /**
     * ادمینِ کل در کلاسِ مستقل: «👩‍🏫 در دست گرفتنِ کلاس» (خودش معلم می‌شود: تخته، فایل، صدا و همه‌ی تنظیمات)
     * یا «↩️ بازگرداندن به معلم». معلمِ اصلی در این مدت با کنترل‌های ناظر در کلاس می‌ماند.
     */
    public function takeover(Request $request, OnlineRoom $room): JsonResponse
    {
        $user = $request->user();
        abort_unless($room->space_id && $user->hasRole(\App\Support\Roles::SUPER_ADMIN) && OnlineSpaces::of($user) === null, 403);
        abort_if($room->ended(), 422, 'این جلسه تمام شده است.');
        $host = (int) \App\Models\OnlineSpace::whereKey($room->space_id)->value('host_id');
        $to = $request->boolean('back') ? $host : (int) $user->id;
        abort_unless($to > 0, 422);
        $from = (int) $room->teacher_id;
        if ($from !== $to) {
            $room->forceFill(['teacher_id' => $to])->save();
            $room->increment('version');
            $store = OnlineClassService::cache();
            foreach ([$from, $to] as $uid) {
                rescue(fn () => $store?->forget('oc:role:' . $room->id . ':' . $uid), null, false);
            }
            OnlineAccess::forget();
            OnlineMessage::create(['room_id' => $room->id, 'user_id' => $user->id, 'kind' => 'system',
                'body' => $to === $host ? '↩️ کلاس به معلم برگردانده شد.' : '👩‍🏫 ادمینِ سایت کلاس را در دست گرفت.']);
        }

        return response()->json(['ok' => true, 'tid' => $to]);
    }

    public function leave(Request $request, OnlineRoom $room): JsonResponse
    {
        [, $p] = $this->ctx($request, $room, false);
        if ($p && ! $p->left_at) {
            $this->svc->leave($room, $p);
        }

        return response()->json(['ok' => true]);
    }

    /** پیامِ اتصالِ WebRTC (offer/answer/hello/bye) برای یک نفر. */
    public function signal(Request $request, OnlineRoom $room): JsonResponse
    {
        [$role, $p] = $this->ctx($request, $room);
        $data = $request->validate(['to' => 'required|integer', 'kind' => 'required|in:offer,answer,hello,bye,ice',
            'payload' => 'nullable|string|max:60000']);
        // ستاره‌ای: معلم با همه، بقیه فقط با معلم
        if ($role !== 'host') {
            abort_unless((int) $data['to'] === (int) $room->teacher_id, 403);
        } else {
            abort_unless(OnlineParticipant::where('room_id', $room->id)->where('user_id', $data['to'])->exists(), 404);
        }
        $this->svc->signal($room, (int) $p->user_id, (int) $data['to'], $data['kind'], $data['payload'] ?? null);

        return response()->json(['ok' => true]);
    }

    // ── گفت‌وگو و دست ───────────────────────────────────────────────────

    public function chat(Request $request, OnlineRoom $room): JsonResponse
    {
        [$role, $p] = $this->ctx($request, $room);
        abort_unless($this->moderator($role) || $room->opt('chat', true), 423, 'معلم گفت‌وگو را فعلاً بسته است.');
        $data = $request->validate(['body' => 'required|string|max:500']);
        $body = trim(preg_replace('/\s+/u', ' ', $data['body']));
        abort_if($body === '', 422);
        // جلوگیری از رگبارِ پیام
        $recent = OnlineMessage::where('room_id', $room->id)->where('user_id', $p->user_id)->where('created_at', '>=', now()->subSeconds(10))->count();
        abort_if(! $this->moderator($role) && $recent >= 4, 429, 'کمی آرام‌تر 🙂');
        $m = OnlineMessage::create(['room_id' => $room->id, 'user_id' => $p->user_id, 'body' => $body]);
        $room->bump();

        // پیامِ خودِ فرستنده بی‌درنگ در صفحه‌اش (منتظرِ همگام‌سازیِ بعدی نمی‌ماند)
        return response()->json(['id' => $m->id, 'message' => ['id' => (int) $m->id, 'uid' => (int) $p->user_id, 'name' => $request->user()->name,
            'kind' => $m->kind, 'body' => $m->body, 'at' => $m->created_at?->getTimestampMs()]]);
    }

    public function hideMessage(Request $request, OnlineRoom $room, OnlineMessage $message): JsonResponse
    {
        [$role, $p] = $this->ctx($request, $room);
        abort_unless((int) $message->room_id === (int) $room->id, 404);
        abort_unless($this->moderator($role) || (int) $message->user_id === (int) $p->user_id, 403);
        $message->forceFill(['hidden' => true])->save();
        $room->bump();

        return response()->json(['ok' => true]);
    }

    public function hand(Request $request, OnlineRoom $room): JsonResponse
    {
        [$role, $p] = $this->ctx($request, $room);
        $up = $request->boolean('up');
        // معلم «دست بالا» را بسته: بالا بردن نه، ولی پایین آوردن همیشه آزاد است
        abort_if($up && $role === 'student' && $room->opt('hands', true) === false, 423, '✋ معلم فعلاً دست بالا بردن را بسته است.');
        $p->forceFill(['hand_at' => $up ? now() : null] + ($up && ! $p->hand_at ? ['hands' => (int) $p->hands + 1] : []))->save();
        $room->bump();

        return response()->json(['hand' => $up]);
    }

    /**
     * فرمان‌های معلم/ناظر: دسترسی‌ها، بی‌صدا کردنِ همه، قفل، گفت‌وگو، تایمر، ستاره، صحنه، پایان.
     */
    public function control(Request $request, OnlineRoom $room): JsonResponse
    {
        [$role, $me] = $this->ctx($request, $room);
        abort_unless($this->moderator($role), 403);
        $data = $request->validate([
            'action' => 'required|in:perm,mute_all,revoke_all,lower_hands,hands,chat,lock,timer,star,stage,page,kick,spotlight,announce,recording,open_mics,kidview,layout,book_close,reactions,playing,view,readmit,end',
            'user' => 'nullable|integer', 'perm' => 'nullable|in:can_speak,can_video,can_draw,all', 'value' => 'nullable', 'keep_hand' => 'nullable|boolean',
        ]);
        $target = isset($data['user']) ? OnlineParticipant::where('room_id', $room->id)->where('user_id', $data['user'])->first() : null;
        $value = $data['value'] ?? null;
        $out = ['ok' => true];

        switch ($data['action']) {
            case 'perm':
                abort_unless($target && $target->role === 'student' && isset($data['perm']), 422);
                $on = filter_var($value, FILTER_VALIDATE_BOOLEAN);
                // «all»: هر سه دسترسی با هم (برای «قطعِ همه‌ی دسترسی‌های این دانش‌آموز» با یک لمس)
                $set = $data['perm'] === 'all' ? ['can_speak' => $on, 'can_video' => $on, 'can_draw' => $on] : [$data['perm'] => $on];
                // اجازه‌ی صحبت دست را پایین می‌آورد؛ مگر معلم از روی کارتِ «دستِ بالا» چند دسترسی پشتِ هم بدهد
                if (($set['can_speak'] ?? false) && ! $request->boolean('keep_hand')) {
                    $set['hand_at'] = null;
                }
                $target->forceFill($set)->save();
                $room->bump();
                break;
            case 'revoke_all':
                // قطعِ همه‌ی دسترسی‌های همه‌ی دانش‌آموزان (صحبت، دوربین، تخته)
                OnlineParticipant::where('room_id', $room->id)->where('role', 'student')->update(['can_speak' => false, 'can_video' => false, 'can_draw' => false]);
                $room->setOpts(['open_mics' => false]);
                break;
            case 'mute_all':
                OnlineParticipant::where('room_id', $room->id)->where('role', 'student')->update(['can_speak' => false, 'can_video' => false]);
                $room->setOpts(['open_mics' => false]);
                break;
            case 'open_mics':
                $on = filter_var($value, FILTER_VALIDATE_BOOLEAN);
                OnlineParticipant::where('room_id', $room->id)->where('role', 'student')->update(['can_speak' => $on]);
                $room->setOpts(['open_mics' => $on]);
                break;
            case 'lower_hands':
                // همه، یا فقط یک نفر (دکمه‌ی ✓ روی کارتِ «دستِ بالا»)
                OnlineParticipant::where('room_id', $room->id)->where('kicked', false)->when($target, fn ($q) => $q->where('user_id', $target->user_id))->update(['hand_at' => null]);
                $room->bump();
                break;
            case 'hands':
                // قفل/بازِ «✋ دست بالا»؛ با قفل، دست‌های بالا هم پایین می‌آیند
                $on = filter_var($value, FILTER_VALIDATE_BOOLEAN);
                if (! $on) {
                    OnlineParticipant::where('room_id', $room->id)->where('kicked', false)->whereNotNull('hand_at')->update(['hand_at' => null]);
                }
                $room->setOpts(['hands' => $on]);
                break;
            case 'chat':
                $room->setOpts(['chat' => filter_var($value, FILTER_VALIDATE_BOOLEAN)]);
                break;
            case 'lock':
                $room->setOpts(['locked' => filter_var($value, FILTER_VALIDATE_BOOLEAN)]);
                break;
            case 'timer':
                $sec = (int) $value;
                $room->setOpts(['timer_end' => $sec > 0 ? now()->addSeconds(min($sec, 3 * 3600))->getTimestampMs() : null]);
                break;
            case 'star':
                abort_unless($target && $target->role === 'student', 422);
                $out['xp'] = $this->svc->star($room, $target, $request->user());
                break;
            case 'layout':
                // چیدمانِ صفحه برای همه: تخته+دوربین، فقط تخته/فایل، فقط دوربین، اشتراکِ صفحه
                $map = ['board_cam' => ['board', 'normal'], 'board' => ['board', 'board'], 'cam' => ['cam', 'normal'], 'gallery' => ['cam', 'gallery'], 'screen' => ['screen', 'normal']];
                abort_unless(is_string($value) && isset($map[$value]), 422);
                [$stage, $kid] = $map[$value];
                $room->setOpts(['stage' => $stage, 'kid_view' => $kid]);
                break;
            case 'kidview':
                // بچه‌ها فقط تخته را ببینند (کامل تمام‌صفحه) یا همه‌ی صحنه
                $room->setOpts(['kid_view' => $value === 'board' ? 'board' : 'normal']);
                break;
            case 'stage':
                abort_unless(in_array($value, ['board', 'screen', 'cam'], true), 422);
                $room->setOpts(['stage' => $value]);
                break;
            case 'page':
                $no = (int) $value;
                if (OnlineBoard::isBook($no)) {
                    abort_unless(OnlineBoard::valid($room, $no), 422, 'این صفحه در کتاب نیست.');
                    // «تا کجا درس داده‌ام» برای همین کلاس
                    OnlineBoard::book($room)?->remember($room->classroom_id, OnlineBoard::bookPageNo($no));
                    $room->setOpts(['page' => $no]);
                } else {
                    $room->setOpts(['page' => max(0, min(199, $no)), 'board_page' => max(0, min(199, $no))]);
                }
                break;
            case 'view':
                // بزرگ‌نماییِ تخته‌ی همین صفحه (برای کسی که تازه وارد می‌شود)
                $v = is_array($value) ? $value : [];
                $z = max(1, min(5, (float) ($v['z'] ?? 1)));
                $room->setOpts(['view' => $z <= 1.01 ? null : ['page' => (int) ($v['page'] ?? 0), 'z' => round($z, 3),
                    'x' => max(0, min(1600, (int) ($v['x'] ?? 0))), 'y' => max(0, min(900, (int) ($v['y'] ?? 0)))]]);
                break;
            case 'reactions':
                // شکلک‌های بچه‌ها (😀👏) روشن/خاموش — معلم و ناظر همیشه می‌توانند
                $room->setOpts(['reactions' => filter_var($value, FILTER_VALIDATE_BOOLEAN)]);
                break;
            case 'playing':
                // «در حالِ پخش»: فیلم یا آهنگی که معلم برای همه پخش می‌کند
                $room->setOpts(['playing' => is_array($value) && ! empty($value['name'])
                    ? ['name' => mb_substr(trim((string) $value['name']), 0, 100), 'kind' => ($value['kind'] ?? '') === 'audio' ? 'audio' : 'video']
                    : null]);
                break;
            case 'book_close':
                $room->setOpts(['book' => null, 'page' => (int) $room->opt('board_page', 0)]);
                break;
            case 'spotlight':
                $room->setOpts(['spotlight' => $target ? (int) $target->user_id : null]);
                break;
            case 'announce':
                $room->setOpts(['announce' => $value ? mb_substr(trim((string) $value), 0, 140) : null]);
                break;
            case 'recording':
                $room->setOpts(['recording' => filter_var($value, FILTER_VALIDATE_BOOLEAN)]);
                break;
            case 'kick':
                abort_unless($target && $target->role === 'student', 422);
                $target->forceFill(['kicked' => true, 'left_at' => now(), 'hand_at' => null])->save();
                $room->bump();
                break;
            case 'readmit':
                // اجازه‌ی برگشت: از فهرستِ بیرون‌گذاشته‌ها برداشته می‌شود (دسترسی‌ها بسته می‌مانند)
                abort_unless($target && $target->kicked, 422);
                $target->forceFill(['kicked' => false, 'hand_at' => null, 'can_speak' => false, 'can_video' => false, 'can_draw' => false])->save();
                $room->bump();
                break;
            case 'end':
                $this->svc->end($room, $request->user());
                break;
        }

        return response()->json($out);
    }

    // ── تخته ─────────────────────────────────────────────────────────────

    public function boardGet(Request $request, OnlineRoom $room): JsonResponse
    {
        $this->ctx($request, $room, false);
        $no = (int) $request->query('page', 0);
        $row = OnlineBoard::valid($room, $no) ? OnlineBoard::row($room, $no) : null;
        $page = $row?->exists ? $row : null;

        return response()->json(['page' => $no, 'bg' => OnlineBoard::bg($room, $no, $page),
            'ops' => $page?->ops ? json_decode($page->ops, true) : [], 'version' => (int) ($page?->version ?? 0),
            'book' => OnlineBoard::isBook($no)]);
    }

    /** ذخیره‌ی یک صفحه‌ی تخته — فقط معلم (منبعِ اصلیِ تخته). */
    public function boardSave(Request $request, OnlineRoom $room): JsonResponse
    {
        // نوشتن‌های هم‌زمان روی تخته‌ی یک کلاس پشتِ سرِ هم انجام شود (وگرنه خطِ یک نفر با ذخیره‌ی دیگری گم می‌شد)
        return DB::transaction(function () use ($request, $room) {
            OnlineRoom::whereKey($room->id)->lockForUpdate()->first();

            return $this->saveBoard($request, $room);
        });
    }

    private function saveBoard(Request $request, OnlineRoom $room): JsonResponse
    {
        [$role] = $this->ctx($request, $room);
        abort_unless($role === 'host', 403);
        $data = $request->validate(['page' => 'required|integer|min:0|max:3999', 'bg' => 'nullable|string|max:255',
            'ops' => 'nullable|string|max:3000000', 'remove' => 'nullable|boolean']);
        abort_unless(OnlineBoard::valid($room, (int) $data['page']), 422, 'این صفحه در دسترس نیست.');
        if (OnlineBoard::isBook((int) $data['page'])) {
            // صفحه‌ی کتاب: فقط نوشته‌ها ذخیره می‌شود؛ زمینه همان تصویرِ کتاب است
            abort_if($request->boolean('remove'), 422);
            $row = OnlineBoard::row($room, (int) $data['page']);
            $base = $request->input('base');
            if ($base !== null && $row->exists && (int) $base !== (int) $row->version) {
                return response()->json(['conflict' => true, 'version' => (int) $row->version], 409);
            }
            if (array_key_exists('ops', $data) && $data['ops'] !== null) {
                $row->ops = $data['ops'];
            }
            $row->version = (int) $row->version + 1;
            $row->save();
            $room->bump();

            return response()->json(['version' => $row->version]);
        }
        if ($request->boolean('remove')) {
            OnlineBoardPage::where('room_id', $room->id)->where('page', $data['page'])->delete();
            OnlineBoardPage::where('room_id', $room->id)->where('page', '>', $data['page'])->orderBy('page')->get()
                ->each(fn ($pg) => $pg->forceFill(['page' => $pg->page - 1])->save());
            $room->bump();

            return response()->json(['ok' => true]);
        }
        $page = OnlineBoardPage::firstOrNew(['room_id' => $room->id, 'page' => $data['page']]);
        // اگر دانش‌آموزی همین‌وقت چیزی نوشته، ذخیره‌ی معلم کارش را نمی‌پوشاند: اول باید نسخه‌ی تازه بگیرد
        $base = $request->input('base');
        if ($base !== null && $page->exists && (int) $base !== (int) $page->version) {
            return response()->json(['conflict' => true, 'version' => (int) $page->version], 409);
        }
        $page->bg = $data['bg'] ?? ($page->bg ?: 'blank');
        if (array_key_exists('ops', $data) && $data['ops'] !== null) {
            $page->ops = $data['ops'];
        }
        $page->version = (int) $page->version + 1;
        $page->save();
        $room->bump();

        return response()->json(['version' => $page->version]);
    }

    /** نوشته یا پاک‌کردنِ یک خط از دانش‌آموز، وقتی اتصالِ مستقیمش برقرار نیست. */
    public function boardOp(Request $request, OnlineRoom $room): JsonResponse
    {
        // نوشتن‌های هم‌زمان روی تخته‌ی یک کلاس پشتِ سرِ هم انجام شود (وگرنه خطِ یک نفر با ذخیره‌ی دیگری گم می‌شد)
        return DB::transaction(function () use ($request, $room) {
            OnlineRoom::whereKey($room->id)->lockForUpdate()->first();

            return $this->applyBoardOp($request, $room);
        });
    }

    private function applyBoardOp(Request $request, OnlineRoom $room): JsonResponse
    {
        [$role, $p] = $this->ctx($request, $room);
        abort_unless($room->live() && ($role === 'host' || $p->can_draw), 403, 'اجازه‌ی نوشتن روی تخته را ندارید.');
        $data = $request->validate([
            'page' => 'required|integer|min:0|max:3999', 'kind' => 'required|in:op,undo',
            'op' => 'nullable|array', 'id' => 'nullable|string|max:80',
        ]);
        abort_unless(OnlineBoard::valid($room, (int) $data['page']), 422, 'این صفحه در دسترس نیست.');
        $page = OnlineBoard::row($room, (int) $data['page']);
        if (! $page->exists && ! OnlineBoard::isBook((int) $data['page'])) {
            $page->bg = 'blank';
        }
        $ops = json_decode((string) $page->ops, true) ?: [];
        $before = count($ops);

        if ($data['kind'] === 'undo') {
            // دانش‌آموز فقط خط‌های خودش را برمی‌دارد؛ معلم هر خطی را
            $ops = array_values(array_filter($ops, fn ($o) => ($o['id'] ?? null) !== ($data['id'] ?? null)
                || ($role !== 'host' && (int) ($o['by'] ?? 0) !== (int) $p->user_id)));
        } else {
            $op = $data['op'] ?? [];
            $id = (string) ($op['id'] ?? '');
            abort_if($id === '' || strlen($id) > 80, 422);
            abort_unless(in_array($op['k'] ?? '', ['pen', 'hl', 'line', 'arrow', 'rect', 'ell', 'text', 'stamp', 'erase', 'clear'], true), 422);
            if (! collect($ops)->contains(fn ($o) => ($o['id'] ?? null) === $id)) {
                abort_if(count($ops) >= 4000, 413, 'این صفحه پر شده است؛ یک صفحه‌ی تازه بسازید.');
                $clean = array_intersect_key($op, array_flip(['id', 'k', 'c', 'w', 'p', 's', 'ids']));
                $ops[] = $clean + ['by' => (int) $p->user_id];
            }
        }

        // نسخه فقط وقتی بالا می‌رود که صفحه واقعاً عوض شده باشد (فرستادنِ دوباره‌ی یک خط نسخه را جابه‌جا نمی‌کند)
        if (count($ops) !== $before || ! $page->exists) {
            $page->ops = json_encode(array_values($ops), JSON_UNESCAPED_UNICODE);
            $page->version = (int) $page->version + 1;
            $page->save();
            $room->bump();
        }

        return response()->json(['version' => (int) $page->version]);
    }

    /**
     * پاورپوینت/ورد → PDF با سرویسِ تبدیلِ روی VPS؛ PDF برمی‌گردد و مرورگرِ معلم
     * صفحه‌هایش را مثلِ هر PDFِ دیگری به اسلایدِ تخته تبدیل می‌کند.
     */
    public function convert(Request $request, OnlineRoom $room)
    {
        [$role] = $this->ctx($request, $room);
        abort_unless($role === 'host', 403);
        $request->validate(['file' => 'required|file|max:51200']);
        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension());
        abort_unless(in_array($ext, ['ppt', 'pptx', 'pps', 'ppsx', 'odp', 'doc', 'docx', 'odt', 'rtf'], true), 422,
            'این نوع فایل پشتیبانی نمی‌شود؛ PDF، عکس، پاورپوینت یا ورد بفرستید.');
        $c = OnlineAccess::converter();
        $hint = 'در پاورپوینت از «File ← Save As ← PDF» فایل را PDF کنید و همان را بفرستید.';
        if (! $c) {
            return response()->json(['message' => 'تبدیلِ پاورپوینت هنوز راه‌اندازی نشده است. ' . $hint], 503);
        }
        try {
            $res = \Illuminate\Support\Facades\Http::timeout(170)->withHeaders(['X-Token' => $c['token']])
                ->withBody(file_get_contents($file->getRealPath()), 'application/octet-stream')
                ->post($c['url'] . '/convert?ext=' . $ext);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('online convert: ' . $e->getMessage());

            return response()->json(['message' => 'سرویسِ تبدیل در دسترس نیست. ' . $hint], 503);
        }
        if (! $res->successful() || ! str_starts_with((string) $res->header('Content-Type'), 'application/pdf')) {
            return response()->json(['message' => 'فایل تبدیل نشد (' . $res->status() . '). ' . $hint], 502);
        }

        return response($res->body(), 200, ['Content-Type' => 'application/pdf', 'Cache-Control' => 'no-store']);
    }

    /** بارگذاریِ تصویر برای تخته (اسلاید/صفحه‌ی PDF). */
    public function assetUpload(Request $request, OnlineRoom $room): JsonResponse
    {
        [$role] = $this->ctx($request, $room);
        abort_unless($role === 'host', 403);
        $request->validate(['file' => 'required|file|max:10240|mimes:jpg,jpeg,png,webp,gif']);
        $file = $request->file('file');
        $name = Str::random(24) . '.' . strtolower($file->getClientOriginalExtension() ?: 'jpg');
        Storage::disk('local')->putFileAs("online/{$room->id}", $file, $name);

        return response()->json(['url' => route('online.asset', [$room->id, $name], false)]);
    }

    public function asset(Request $request, OnlineRoom $room, string $name): BinaryFileResponse
    {
        $this->ctx($request, $room, false);
        abort_unless(preg_match('/^[A-Za-z0-9]{24}\.(jpe?g|png|webp|gif)$/', $name), 404);
        $path = "online/{$room->id}/{$name}";
        abort_unless(Storage::disk('local')->exists($path), 404);

        return response()->file(Storage::disk('local')->path($path), ['Cache-Control' => 'private, max-age=604800, immutable']);
    }

    // ── نظرسنجی ──────────────────────────────────────────────────────────

    public function pollCreate(Request $request, OnlineRoom $room): JsonResponse
    {
        [$role] = $this->ctx($request, $room);
        abort_unless($this->moderator($role), 403);
        $data = $request->validate(['question' => 'required|string|max:300', 'options' => 'required|array|min:2|max:6',
            'options.*' => 'required|string|max:120', 'correct' => 'nullable|integer|min:0|max:5', 'xp' => 'nullable|integer|min:0|max:50']);
        OnlinePoll::where('room_id', $room->id)->where('status', 'open')->get()->each(fn ($p) => $this->svc->closePoll($room, $p, $request->user()));
        $correct = isset($data['correct']) && $data['correct'] < count($data['options']) ? (int) $data['correct'] : null;
        $poll = OnlinePoll::create(['room_id' => $room->id, 'question' => trim($data['question']), 'options' => array_values(array_map('trim', $data['options'])),
            'correct' => $correct, 'xp' => $correct === null ? 0 : (int) ($data['xp'] ?? 5), 'status' => 'open']);
        $room->bump();

        return response()->json(['id' => $poll->id]);
    }

    public function pollAnswer(Request $request, OnlineRoom $room, OnlinePoll $poll): JsonResponse
    {
        [, $p] = $this->ctx($request, $room);
        abort_unless((int) $poll->room_id === (int) $room->id && $poll->status === 'open', 423, 'این نظرسنجی بسته شده است.');
        $choice = (int) $request->validate(['choice' => 'required|integer|min:0|max:5'])['choice'];
        abort_unless($choice < count($poll->options ?? []), 422);
        DB::table('online_poll_answers')->insertOrIgnore(['poll_id' => $poll->id, 'user_id' => $p->user_id, 'choice' => $choice,
            'created_at' => now(), 'updated_at' => now()]);
        $room->bump();

        return response()->json(['mine' => $poll->choiceOf((int) $p->user_id)]);
    }

    public function pollClose(Request $request, OnlineRoom $room, OnlinePoll $poll): JsonResponse
    {
        [$role] = $this->ctx($request, $room);
        abort_unless($this->moderator($role) && (int) $poll->room_id === (int) $room->id, 403);
        $this->svc->closePoll($room, $poll, $request->user());

        return response()->json(['ok' => true]);
    }

    /** پاک کردنِ سؤال (و پاسخ‌هایش) از کلاس — امتیازی که داده شده می‌ماند. */
    public function pollDelete(Request $request, OnlineRoom $room, OnlinePoll $poll): JsonResponse
    {
        [$role] = $this->ctx($request, $room);
        abort_unless($this->moderator($role) && (int) $poll->room_id === (int) $room->id, 403);
        DB::table('online_poll_answers')->where('poll_id', $poll->id)->delete();
        $poll->delete();
        $room->setOpts(['poll_after' => max((int) $room->opt('poll_after', 0), (int) $poll->id)]);

        return response()->json(['ok' => true]);
    }

    // ── آزمونِ کلاسی ─────────────────────────────────────────────────────

    /** منبع‌های سؤال: فهرست‌ها، سؤال‌های یک آزمون/بازی/مسابقه، یا اشتباه‌های پرتکرارِ کلاس. */
    public function examSources(Request $request, OnlineRoom $room, ClassQuestionSources $src): JsonResponse
    {
        [$role] = $this->ctx($request, $room, false);
        abort_unless($role === 'host' && $this->examOk($room), 403);
        $d = $request->validate(['kind' => 'required|in:lists,exam,game,contest,mistakes', 'id' => 'nullable|integer',
            'days' => 'nullable|integer|min:1|max:365', 'kinds' => 'nullable|array', 'kinds.*' => 'in:exam,game,contest,poll']);
        $teacher = $request->user();

        return response()->json(match ($d['kind']) {
            'lists' => $src->lists($teacher) + $this->examCtx($room, $teacher),
            'mistakes' => ['questions' => $src->mistakes($room, $teacher, (int) ($d['days'] ?? 30), $d['kinds'] ?? ['exam', 'game', 'contest', 'poll'])],
            default => ['questions' => $src->questions($teacher, $d['kind'], (int) ($d['id'] ?? 0))],
        });
    }

    /** کلاس‌های معلم و زمینه‌ی پیش‌فرض (کلاسِ همین کلاسِ آنلاین) برای فرمِ هوش مصنوعی و بانک. */
    /** آزمونِ کلاسی: کلاسِ مدرسه همیشه؛ کلاسِ مستقل فقط اگر ادمین بانکِ سؤالات را برایش باز کرده باشد. */
    private function examOk(OnlineRoom $room): bool
    {
        return ! $room->space_id || OnlineSpaces::examSchool($room) !== null;
    }

    private function examCtx(OnlineRoom $room, \App\Models\User $teacher): array
    {
        $classes = rescue(fn () => \App\Support\Curriculum::teacherClasses($teacher), [], false);
        $c = collect($classes)->firstWhere('id', $room->classroom_id) ?? (count($classes) === 1 ? $classes[0] : null);

        return ['classes' => $classes, 'ctx' => $c ? ['classroom_id' => $c['id'], 'grade' => $c['grade'], 'level' => $c['level']] : (object) []];
    }

    /** «💾 ذخیره در آزمون‌های کلاسی»: قالبِ آماده برای شروعِ سریع (بی‌نیاز از حضورِ بچه‌ها). */
    public function examSave(Request $request, OnlineRoom $room, OnlineExamService $exams): JsonResponse
    {
        [$role] = $this->ctx($request, $room, false);
        abort_unless($role === 'host' && $this->examOk($room), 403);
        abort_unless(\App\Models\OnlineExam::ready(), 503, 'جدولِ آزمونِ کلاسی هنوز ساخته نشده است (php artisan migrate).');
        $d = $request->validate([
            'exam_id' => 'nullable|integer', 'title' => 'nullable|string|max:150', 'questions' => 'required|array|min:1|max:60',
            'questions.*' => 'array', 'settings' => 'nullable|array', 'ctx' => 'nullable|array',
        ]);
        $exam = $exams->saveClassExam($room, $request->user(), $d['questions'], (string) ($d['title'] ?? ''), (array) ($d['settings'] ?? []),
            isset($d['exam_id']) ? (int) $d['exam_id'] : null, (array) ($d['ctx'] ?? []), true);

        return response()->json(['id' => $exam->id, 'title' => $exam->title, 'n' => $exam->questions->count()]);
    }

    /** بایگانیِ یک آزمونِ کلاسی (از فهرست برداشته می‌شود؛ نتیجه‌های قبلی می‌مانند). */
    public function examArchive(Request $request, OnlineRoom $room): JsonResponse
    {
        [$role] = $this->ctx($request, $room, false);
        abort_unless($role === 'host', 403);
        $d = $request->validate(['exam_id' => 'required|integer']);
        $exam = \App\Models\SmartExam::where('teacher_id', $request->user()->id)->where('kind', 'class')->findOrFail($d['exam_id']);
        $exam->update(['status' => 'archived']);

        return response()->json(['ok' => true]);
    }

    /** بانکِ سؤالِ معلم برای آزمونِ کلاسی (همان انتخابگرِ آزمونِ هوشمند، بی‌نیاز از روشن بودنِ آزمایشگاه). */
    public function examBank(Request $request, OnlineRoom $room): JsonResponse
    {
        [$role] = $this->ctx($request, $room, false);
        abort_unless($role === 'host' && $this->examOk($room), 403);
        $teacher = $request->user();
        $filters = $request->only('grade', 'subject', 'chapter_id', 'chapter', 'uncategorized', 'lesson_no', 'topic', 'difficulty', 'source', 'search', 'exclude');
        $filters['types'] = (array) ($request->types ?: ['mc', 'tf', 'blank', 'desc']);
        $rows = \App\Support\BankAccess::search($teacher, $filters)->with('teacher:id,name')->orderByDesc('used_count')->latest('id')->limit(200)->get();

        return response()->json([
            'questions' => $rows->map(fn ($b) => \App\Support\BankAccess::row($b, $teacher))->values(),
            'tree' => \App\Support\BankAccess::facetTree($teacher, $filters['types']),
            'facets' => \App\Support\BankAccess::pickerFacets($teacher),
        ]);
    }

    /** سؤال‌سازی با هوش مصنوعی برای آزمونِ کلاسی (از موضوع یا عکس/PDF). */
    public function examAi(Request $request, OnlineRoom $room, \App\Services\SmartExamAiService $ai): JsonResponse
    {
        [$role] = $this->ctx($request, $room, false);
        abort_unless($role === 'host' && $this->examOk($room), 403);
        if (! \App\Support\SmartLab::flag('smart_ai_enabled')) {
            return response()->json(['ok' => false, 'mode' => 'unavailable', 'questions' => [],
                'message' => 'طراحیِ سؤال با هوش مصنوعی توسطِ ادمینِ کل خاموش است.']);
        }

        return $this->aiRespond($request, $ai, 'exam', ['mc', 'tf', 'blank'], 20);
    }

    public function examStart(Request $request, OnlineRoom $room, OnlineExamService $exams): JsonResponse
    {
        [$role] = $this->ctx($request, $room);
        abort_unless($role === 'host' && $this->examOk($room) && $room->live(), 403);
        $d = $request->validate([
            'exam_id' => 'nullable|integer', 'questions' => 'nullable|array|max:60', 'questions.*' => 'array',
            'title' => 'nullable|string|max:150', 'mode' => 'required|in:sync,free', 'seconds' => 'nullable|integer|min:0|max:600',
            'total_min' => 'nullable|integer|min:0|max:180', 'reveal' => 'nullable|boolean', 'chat_off' => 'nullable|boolean',
            'shuffle' => 'nullable|boolean', 'ctx' => 'nullable|array',
        ]);
        abort_if(empty($d['exam_id']) && empty($d['questions']), 422, 'یک آزمون یا چند سؤال انتخاب کنید.');
        $oe = $exams->start($room, $request->user(), $d);

        return response()->json(['id' => $oe->id, 'exam_id' => $oe->smart_exam_id]);
    }

    public function examAnswer(Request $request, OnlineRoom $room, OnlineExamService $exams): JsonResponse
    {
        [$role] = $this->ctx($request, $room);
        abort_unless($role === 'student', 403);
        $d = $request->validate(['k' => 'nullable|integer|min:0|max:59', 'value' => 'nullable', 'skip' => 'nullable|boolean', 'away' => 'nullable|boolean']);
        $oe = $exams->active($room);
        abort_unless($oe, 404, 'آزمونی در جریان نیست.');
        if ($request->boolean('away')) {
            $exams->away($oe, $request->user());

            return response()->json(['ok' => true]);
        }
        abort_unless(isset($d['k']) && isset($oe->plan[(int) $d['k']]), 422);

        return response()->json($exams->answer($oe, $request->user(), (int) $d['k'], $d['value'] ?? null, $request->boolean('skip')));
    }

    public function examControl(Request $request, OnlineRoom $room, OnlineExamService $exams): JsonResponse
    {
        [$role] = $this->ctx($request, $room);
        abort_unless($role === 'host', 403);
        $d = $request->validate(['action' => 'required|in:pause,resume,next,extend,end,close,shadow',
            'user_id' => 'required_if:action,shadow|integer', 'on' => 'nullable|boolean']);
        $oe = $exams->active($room);
        if (! $oe && $d['action'] === 'close') {
            // بستنِ دوباره (مثلاً دو بار زدن یا پاسخِ دیررسیده) خطا نیست
            $room->setOpts(['exam' => null]);

            return response()->json(['ok' => true]);
        }
        abort_unless($oe, 404, 'آزمونی در جریان نیست.');
        if ($d['action'] === 'shadow') {
            // «👻 ثبت نشود»: فقط برای دانش‌آموزِ همین کلاس
            $uid = (int) $d['user_id'];
            abort_unless(\App\Models\OnlineParticipant::where('room_id', $room->id)->where('user_id', $uid)->where('role', 'student')->exists()
                || \App\Models\SmartExamAttempt::where('online_exam_id', $oe->id)->where('student_id', $uid)->exists(), 404);

            return response()->json(['ok' => true] + $exams->shadow($oe, $uid, (bool) ($d['on'] ?? true)));
        }
        $exams->control($oe, $d['action']);

        return response()->json(['ok' => true]);
    }

    // ── ضبط ──────────────────────────────────────────────────────────────

    /** یک تکه از فایلِ ضبط (هر ۱۰ ثانیه از مرورگرِ معلم). */
    public function recordChunk(Request $request, OnlineRoom $room): JsonResponse
    {
        [$role] = $this->ctx($request, $room);
        abort_unless($role === 'host' && OnlineAccess::recordingAllowed() && ! $room->space_id, 403);
        $request->validate(['seq' => 'required|integer|min:0', 'rec' => 'nullable|integer', 'key' => 'nullable|alpha_num|max:40',
            'chunk' => 'required|file|max:51200']);
        $seq = (int) $request->input('seq');
        $key = (string) $request->input('key', '');
        $dir = "online/{$room->id}";
        Storage::disk('local')->makeDirectory($dir);

        // هر ضبط یک فایلِ جدا: تکه‌ی اول (بدونِ شناسه) ضبطِ تازه می‌سازد، بقیه به همان اضافه می‌شوند
        $rec = null;
        if (\App\Models\OnlineRecording::ready()) {
            $rec = $request->filled('rec') ? \App\Models\OnlineRecording::where('room_id', $room->id)->find($request->integer('rec')) : null;
            // همان ضبط با شناسه‌ی مرورگر (وقتی پاسخِ تکه‌ی اول نرسیده بود)
            if (! $rec && $key !== '') {
                $rec = \App\Models\OnlineRecording::where('room_id', $room->id)->where('path', "$dir/rec-$key.webm")->first();
            }
            // تکه‌ی بعدی بدونِ شناسه (نسخه‌ی قبلیِ برنامه، یا وقتی پاسخِ تکه‌ی اول نرسید): ادامه‌ی ضبطِ در جریان
            if (! $rec && $seq > 0 && $key === '') {
                $rec = \App\Models\OnlineRecording::where('room_id', $room->id)->where('updated_at', '>=', now()->subMinutes(2))->latest('id')->first();
            }
            if (! $rec) {
                $rec = \App\Models\OnlineRecording::create(['room_id' => $room->id, 'school_id' => $room->school_id, 'teacher_id' => $room->teacher_id,
                    'path' => $key !== '' ? "$dir/rec-$key.webm" : "$dir/rec-" . now()->format('His') . '-' . Str::random(6) . '.webm', 'size' => 0]);
            }
            $rel = $rec->path;
        } else {
            $rel = "$dir/recording.webm";
            if ((int) $request->input('seq') === 0) {
                Storage::disk('local')->delete($rel);
            }
        }
        $path = Storage::disk('local')->path($rel);
        clearstatcache(true, $path);
        abort_if(is_file($path) && filesize($path) > 2 * 1024 ** 3, 413, 'فایلِ ضبط بیش از اندازه بزرگ شد.');
        // تکه‌ای که دوباره فرستاده شده (پاسخِ بارِ اول نرسیده بود) دو بار به فیلم اضافه نشود
        $seqFile = "$path.seq";
        $last = is_file($seqFile) ? (int) file_get_contents($seqFile) : -1;
        if ($seq > $last || ! is_file($path)) {
            file_put_contents($path, file_get_contents($request->file('chunk')->getRealPath()), FILE_APPEND | LOCK_EX);
            @file_put_contents($seqFile, (string) $seq);
        }
        clearstatcache(true, $path);
        $size = filesize($path);
        $rec?->forceFill(['size' => $size])->save();
        // آخرین فیلم روی خودِ کلاس هم (سازگاری با نسخه‌های قبلی)
        $room->forceFill(['recording_path' => $rel, 'recording_size' => $size])->save();

        return response()->json(['size' => $size, 'rec' => $rec?->id]);
    }

    /** پایانِ ضبط: نوشتنِ مدتِ فیلم در فایل تا نوارِ پخش کار کند. */
    public function recordFinish(Request $request, OnlineRoom $room): JsonResponse
    {
        [$role] = $this->ctx($request, $room);
        abort_unless($role === 'host' && $room->recording_path, 403);
        $d = $request->validate(['duration_ms' => 'required|numeric|min:1|max:86400000', 'rec' => 'nullable|integer']);
        $rec = ! empty($d['rec']) && \App\Models\OnlineRecording::ready() ? \App\Models\OnlineRecording::where('room_id', $room->id)->find($d['rec']) : null;
        $rel = $rec?->path ?? $room->recording_path;
        $ok = \App\Support\WebmDuration::fix(Storage::disk('local')->path($rel), (float) $d['duration_ms']);
        if ($rec) {
            clearstatcache();
            $rec->forceFill(['duration_ms' => (int) $d['duration_ms'], 'size' => (int) @filesize(Storage::disk('local')->path($rel))])->save();
        }

        return response()->json(['ok' => $ok]);
    }

    public function recording(Request $request, OnlineRoom $room): BinaryFileResponse
    {
        [$role] = $this->ctx($request, $room, false);
        abort_unless($role !== 'student' || $room->recording_shared, 404);
        $rel = $room->recording_path;
        if ($request->filled('rec') && \App\Models\OnlineRecording::ready()) {
            $rel = \App\Models\OnlineRecording::where('room_id', $room->id)->findOrFail($request->integer('rec'))->path;
        }
        abort_unless($rel && Storage::disk('local')->exists($rel), 404);

        return response()->file(Storage::disk('local')->path($rel), [
            'Content-Type' => 'video/webm', 'Cache-Control' => 'private, max-age=3600',
            'Content-Disposition' => ($request->boolean('download') ? 'attachment' : 'inline') . '; filename="class-' . $room->id . ($request->filled('rec') ? '-' . $request->integer('rec') : '') . '.webm"',
        ]);
    }

    // ── LiveKit ──────────────────────────────────────────────────────────

    public function token(Request $request, OnlineRoom $room): JsonResponse
    {
        [$role] = $this->ctx($request, $room);
        $t = $this->svc->livekitToken($room, $request->user(), $role);
        abort_unless($t, 404, 'سرورِ رسانه تنظیم نشده است.');

        return response()->json($t);
    }

    // ── 📊 گزارشِ فعالیت ─────────────────────────────────────────────────

    /** فعالیتِ لحظه‌ایِ دانش‌آموزان (معلم و مدیر/ناظر). */
    public function activity(Request $request, OnlineRoom $room): JsonResponse
    {
        [$role] = $this->ctx($request, $room, false);
        abort_unless($this->moderator($role), 403);
        $rule = \App\Models\User::find($room->teacher_id);

        return response()->json(($room->space_id ? ['noxp' => true] : []) + [
            'rows' => $this->svc->activity($room),
            'weights' => OnlineClassService::ACTIVITY_WEIGHTS,
            // پیش‌فرضِ «نمره‌ی منفی» = قاعده‌ی مدرسه (۰ یعنی مدیر خاموشش کرده)
            'penalty' => $room->space_id ? 0 : -OnlineClassService::xp($rule ?? $request->user(), 'online_low', -5),
            'at' => now()->getTimestampMs(),
        ]);
    }

    /** پیامِ معلم به یک دانش‌آموز (اگر بخواهد همراه با نمره‌ی منفی). */
    public function nudge(Request $request, OnlineRoom $room): JsonResponse
    {
        [$role] = $this->ctx($request, $room, false);
        abort_unless($this->moderator($role), 403);
        $d = $request->validate(['user' => 'required|integer', 'body' => 'required|string|max:300', 'xp' => 'required|integer|in:0,2,5,10']);
        $p = OnlineParticipant::with('user')->where('room_id', $room->id)->where('user_id', $d['user'])->where('role', 'student')->first();
        abort_unless($p, 404, 'این دانش‌آموز هنوز واردِ کلاس نشده است.');
        $cut = $this->svc->nudge($room, $p, trim($d['body']), (int) $d['xp'], $request->user());

        return response()->json(['ok' => true, 'xp' => $cut, 'online' => $p->online()]);
    }

    /** دانش‌آموز پیامِ معلم را دید. */
    public function nudgeSeen(Request $request, OnlineRoom $room): JsonResponse
    {
        [, $p] = $this->ctx($request, $room);
        $p->forceFill(['nudge' => null])->save();

        return response()->json(['ok' => true]);
    }

    // ── گزارش ────────────────────────────────────────────────────────────

    /** گزارشِ حضورِ یک کلاس (معلم، مدیر، ناظر). */
    public function report(Request $request, OnlineRoom $room): JsonResponse
    {
        [$role] = $this->ctx($request, $room, false);
        abort_unless($this->moderator($role), 403);

        return response()->json($this->reportData($request, $room));
    }

    /**
     * «🖨️ نسخه‌ی چاپی»ِ گزارشِ یک جلسه: حضور (اولین ورود، آخرین حضور، چند بار آمد)، فعالیت و گفت‌وگو —
     * صفحه‌ی جدا و ساده برای چاپ یا ذخیره به PDF. برای معلمِ کلاس، مدیر/ناظر و ادمینِ کل.
     */
    public function printReport(Request $request, OnlineRoom $room): Response
    {
        [$role] = $this->ctx($request, $room, false);
        abort_unless($this->moderator($role), 403);
        $data = $this->reportData($request, $room);
        $parts = OnlineParticipant::where('room_id', $room->id)->where('role', 'student')->get()->keyBy('user_id');
        $act = collect($this->svc->activity($room))->keyBy('id');
        $data['rows'] = collect($data['rows'])->map(function ($r) use ($parts, $act) {
            $p = $parts[$r['id']] ?? null;
            $a = $act[$r['id']] ?? [];

            return $r + [
                'last' => $p && $p->last_seen_at ? Jalali::fa($p->last_seen_at->format('H:i')) : null,
                'msgs' => (int) ($a['msgs'] ?? 0), 'polls' => (int) ($a['polls'] ?? 0), 'mic' => (int) ($a['mic'] ?? 0),
                'score' => (int) ($a['score'] ?? 0), 'level' => $a['level'] ?? null,
            ];
        })->values()->all();
        $space = $room->space_id ? \App\Models\OnlineSpace::find($room->space_id) : null;
        $data['teacher'] = \App\Models\User::whereKey($room->teacher_id)->value('name');
        $data['time'] = $room->started_at ? Jalali::fa($room->started_at->format('H:i')) . ($room->ended_at ? ' تا ' . Jalali::fa($room->ended_at->format('H:i')) : '') : null;
        $data['space'] = $space ? ['title' => $space->title, 'org' => $space->org] : null;

        return Inertia::render('Online/ReportPrint', [
            'r' => $data,
            'back' => $space ? ($request->user()->hasRole(\App\Support\Roles::SUPER_ADMIN) && OnlineSpaces::of($request->user()) === null
                ? route('admin.spaces.report', $space) : route('space.report', $space->code)) : url()->previous(),
        ]);
    }

    private function reportData(Request $request, OnlineRoom $room): array
    {        $rows = OnlineParticipant::with('user:id,name')->where('room_id', $room->id)->where('role', 'student')->get()->keyBy('user_id');
        // کلاسِ مستقل فهرستِ کلاسی ندارد: حاضران همان کسانی‌اند که آمده‌اند
        $audience = $room->space_id ? $rows->keys()->map(fn ($v) => (int) $v)->all() : $room->audienceIds();
        $names = \App\Models\User::whereIn('id', $audience)->pluck('name', 'id');
        $list = collect($audience)->map(fn ($id) => [
            'id' => $id, 'name' => $names[$id] ?? ($rows[$id]->user->name ?? '—'),
            'present' => isset($rows[$id]), 'minutes' => isset($rows[$id]) ? (int) round($rows[$id]->seconds / 60) : 0,
            'joins' => (int) ($rows[$id]->joins ?? 0), 'stars' => (int) ($rows[$id]->stars ?? 0), 'xp' => (int) ($rows[$id]->xp ?? 0),
            'first' => isset($rows[$id]) && $rows[$id]->joined_at ? Jalali::fa($rows[$id]->joined_at->format('H:i')) : null,
            // «📊 فعالیت»: صحبت و دوربین (دقیقه)، دست بالا
            'talk' => isset($rows[$id]) ? round((int) $rows[$id]->talk_seconds / 60, 1) : 0,
            'cam' => isset($rows[$id]) ? intdiv((int) $rows[$id]->cam_seconds, 60) : 0,
            'hands' => (int) ($rows[$id]->hands ?? 0),
        ])->sortBy([['present', 'desc'], ['minutes', 'desc']])->values();

        // «💬 سابقه‌ی گفت‌وگو»: همه‌ی پیام‌های کلاس (پیام‌های پنهان‌شده هم با نشانه، فقط برای معلم و مدیر/ناظر)
        $chat = OnlineMessage::with('user:id,name')->where('room_id', $room->id)->orderBy('id')->limit(3000)->get()
            ->map(fn ($m) => ['id' => $m->id, 'uid' => (int) $m->user_id, 'name' => $m->user?->name ?? '—', 'kind' => $m->kind,
                'body' => $m->body, 'hidden' => (bool) $m->hidden, 'teacher' => (int) $m->user_id === (int) $room->teacher_id,
                'at' => $m->created_at ? Jalali::fa($m->created_at->format('H:i')) : '']);

        return [
            'id' => $room->id, 'title' => $room->title, 'status' => $room->status, 'print' => route('online.print', $room),
            'date' => $room->started_at ? Jalali::format($room->started_at) : null,
            'length' => $room->started_at ? (int) round(($room->ended_at ?? now())->diffInSeconds($room->started_at, true) / 60) : 0,
            'present' => $list->where('present', true)->count(), 'total' => $list->count(), 'rows' => $list,
            'messages' => $chat->where('kind', '!=', 'system')->count(), 'chat' => $chat->values(),
            'net' => rescue(fn () => $this->svc->netReport($room), null, true),
            'exams' => rescue(fn () => collect(app(OnlineExamService::class)->reportFor($room))
                // پیوندِ گزارشِ آزمونِ هوشمند فقط برای خودِ معلم (و وقتی آزمایشگاه برایش روشن است) کار می‌کند
                ->map(fn ($x) => ['report' => $request->user()->id === $room->teacher_id && \App\Support\SmartLab::enabledFor($request->user()) ? $x['report'] : null] + $x)
                ->all(), [], true),
        ];
    }
}
