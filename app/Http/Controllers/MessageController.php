<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Inbox;
use App\Support\Jalali;
use App\Support\Roles;
use App\Support\SmsGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «مرکزِ پیام» برای همه‌ی نقش‌ها. دسترسی و داده همه در Inbox است.
 *
 * مسیرهای /family/messages همین متدها با box=family هستند: والدین از داخلِ پرتالِ
 * فرزند، فقط وقتی «بخشِ والدین» با رمز باز شده باشد.
 */
class MessageController extends Controller
{
    private function box(Request $request): Inbox
    {
        $user = $request->user();
        if ($request->route()?->parameter('box') === 'family') {
            abort_unless($user->isStudent() && $request->session()->get("family_unlocked_{$user->id}", false), 403);

            return Inbox::familyOf($user);
        }

        return Inbox::for($user);
    }

    public function index(Request $request): Response|RedirectResponse
    {
        $user = $request->user();
        $box = Inbox::for($user);

        // نشانی‌های قدیمی و لینکِ بات/ماهو: ?with=نفر و ?student=دانش‌آموز
        if ($old = $this->legacyKey($user, $box, $request)) {
            return redirect()->route('messages.index', ['t' => $old]);
        }

        return Inertia::render('Shared/Inbox', self::payload($box, $request) + [
            'sms' => fn () => $box->isStaff() ? SmsGateway::can($user) : null,
            'classes' => fn () => $box->isStaff() ? $this->classes($user, $box) : [],
            'groups' => Inertia::optional(fn () => $box->groups()),
            'stats' => Inertia::optional(fn () => $box->isManager() ? $box->stats() : null),
        ]);
    }

    /** دو داده‌ی مشترکِ «پیام‌ها» و «بخشِ والدین»: فهرست و گفت‌وگوی باز. */
    public static function payload(Inbox $box, Request $request): array
    {
        $key = $request->query('t');
        $key = is_string($key) && $box->canSee($key) ? $key : null;
        // همین‌جا (نه در closure) ساخته می‌شود: بازکردن یعنی «خواندم» و باید پیش از شمارنده‌های فهرست، منو و زنگوله اعمال شود
        $thread = $key ? $box->thread($key, max(60, min(1500, (int) $request->query('n', 60))), is_string($request->query('m')) ? $request->query('m') : null) : null;

        return [
            'thread' => $thread,
            'inbox' => fn () => $box->overview(),
            'topics' => Inbox::TOPICS,
            'canStart' => $box->canStart(),
            'canGroup' => $box->isStaff() && Inbox::ready(),
        ];
    }

    private function legacyKey(User $user, Inbox $box, Request $request): ?string
    {
        if ($sid = (int) $request->query('student')) {
            $k = Inbox::noteKey($sid, $user->id);

            return $box->isStaff() && $box->canSee($k) ? $k : null;
        }
        if ($with = (int) $request->query('with')) {
            return $this->personKey($user, $box, $with);
        }

        return null;
    }

    /** گفت‌وگوی من با این نفر: خودش، یا گفت‌وگوی خانواده اگر یکی از دو طرف والد باشد. */
    private function personKey(User $user, Inbox $box, int $with): ?string
    {
        $keys = array_keys($box->people());
        if (in_array('u' . $with, $keys, true)) {
            return 'u' . $with;
        }
        if ($user->hasRole(Roles::PARENT)) {
            return collect($keys)->first(fn ($k) => str_ends_with($k, '-' . $with));
        }
        if ($box->isStaff()) {
            $kids = User::find($with)?->children()->pluck('users.id')->all() ?? [];
            $k = collect($kids)->map(fn ($id) => Inbox::noteKey((int) $id, $user->id))->first(fn ($x) => in_array($x, $keys, true));
            if ($k) {
                return $k;
            }
        }

        return $box->canSee('u' . $with) ? 'u' . $with : null;
    }

    private function classes(User $user, Inbox $box): array
    {
        return \App\Models\Classroom::query()->when(! $box->isManager(), fn ($q) => $q->where('teacher_id', $user->id))
            ->orderBy('name')->get(['id', 'name'])->map(fn ($c) => ['id' => $c->id, 'name' => $c->name])->all();
    }

    private function rules(): array
    {
        return ['body' => ['required', 'string', 'max:3000'], 'topic' => ['nullable', Rule::in(array_keys(Inbox::TOPICS))]];
    }

    private const WORDS = ['body.required' => 'متنِ پیام را بنویسید.', 'body.max' => 'پیام بلند است؛ در دو پیام بفرستید.', 'keys.required' => 'گیرنده را انتخاب کنید.'];

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['to' => ['nullable', 'string', 'max:40'], 'recipient_id' => ['nullable', 'integer']] + $this->rules(), self::WORDS);
        $box = $this->box($request);
        // recipient_id: بات و صفحه‌های قدیمی
        $key = $data['to'] ?? $this->personKey($request->user(), $box, (int) ($data['recipient_id'] ?? 0));
        abort_unless($key && Inbox::parseKey($key), 403);
        $box->send($key, $data['body'], $data['topic'] ?? null);

        return back(303);
    }

    public function update(Request $request, string $id): RedirectResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:3000']], self::WORDS);
        $this->box($request)->edit($id, $data['body']);

        return back(303);
    }

    public function destroy(Request $request, string $id): RedirectResponse
    {
        $this->box($request)->delete($id);

        return back(303);
    }

    /** سنجاق و بایگانی. */
    public function state(Request $request): RedirectResponse
    {
        $data = $request->validate(['key' => ['required', 'string', 'max:40'], 'pinned' => ['nullable', 'boolean'], 'archived' => ['nullable', 'boolean']]);
        $this->box($request)->setState($data['key'], $data['pinned'] ?? null, $data['archived'] ?? null);

        return back(303);
    }

    /** همه‌ی مخاطب‌ها برای «پیامِ تازه» (فقط وقتی پنجره‌اش باز شود). */
    public function people(Request $request): JsonResponse
    {
        return response()->json(['people' => array_values($this->box($request)->people())]);
    }

    public function search(Request $request): JsonResponse
    {
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:80'], 'topic' => ['nullable', Rule::in(array_keys(Inbox::TOPICS))],
            'from' => ['nullable', 'date'], 'to' => ['nullable', 'date'], 'side' => ['nullable', 'in:sent,received'],
        ]);

        return response()->json($this->box($request)->search($f));
    }

    /** یک متن برای چند نفر؛ هر کدام گفت‌وگوی خودش را دارد. */
    public function group(Request $request): RedirectResponse
    {
        $data = $request->validate(['keys' => ['required', 'array', 'min:1', 'max:1500'], 'keys.*' => ['string', 'max:40']] + $this->rules(), self::WORDS);
        $r = $this->box($request)->sendGroup($data['keys'], $data['body'], $data['topic'] ?? null);

        return $r['n'] ? back(303)->with('flash', 'پیام برای ' . Jalali::fa((string) $r['n']) . ' گیرنده فرستاده شد ✅')
            : back(303)->withErrors(['keys' => 'گیرنده‌ای پیدا نشد.']);
    }

    public function groupShow(Request $request, string $batch): JsonResponse
    {
        return response()->json(['rows' => $this->box($request)->group($batch)]);
    }

    /** یادآوریِ دستی با پیامک برای پیام‌هایی که هنوز خوانده نشده‌اند. متنِ پیام در پیامک نمی‌آید. */
    public function remind(Request $request): RedirectResponse
    {
        $user = $request->user();
        $data = $request->validate(['keys' => ['required', 'array', 'min:1', 'max:300'], 'keys.*' => ['string', 'max:40']], self::WORDS);
        $box = Inbox::for($user);
        abort_unless($box->isStaff(), 403);
        $can = SmsGateway::can($user);
        if (! $can['ok']) {
            return back(303)->withErrors(['sms' => $can['reason']]);
        }

        $targets = [];
        $used = [];
        foreach ($box->unseenOf($data['keys']) as $key) {
            $lock = "inbox-remind:{$user->id}:{$key}";
            if (Cache::has($lock)) {
                continue;
            }
            [$t, $id] = Inbox::parseKey($key);
            $u = User::find($id);
            $phones = ! $u ? [] : ($t === 'f' ? (SmsGateway::studentSetting($u)?->enabled === false ? [] : SmsGateway::parentPhones($u)) : array_filter([$u->phone]));
            foreach ($phones as $p) {
                $targets[] = ['phone' => $p, 'user' => $u];
            }
            if ($phones) {
                $used[] = $lock;
            }
        }
        if (! $targets) {
            return back(303)->withErrors(['sms' => 'پیامکی فرستاده نشد: یا پیام خوانده شده، یا شماره‌ای ثبت نیست، یا امروز یادآوری فرستاده‌اید.']);
        }
        $res = SmsGateway::sendMany($user, $user->school, $targets, "پیامِ تازه‌ای از {$user->name} در «ستاره ماه» دارید.\nبرای خواندن وارد شوید:\n" . url('/messages'), 'manual');
        if ($res['ok']) {
            foreach ($used as $l) {
                Cache::put($l, 1, now()->addHours(12));
            }
        }

        return $res['ok'] ? back(303)->with('flash', $res['message']) : back(303)->withErrors(['sms' => $res['message']]);
    }
}
