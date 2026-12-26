<?php

namespace App\Http\Controllers\Student;

use App\Http\Controllers\Controller;
use App\Models\FamilyCheer;
use App\Models\User;
use App\Services\AnalyticsService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «بخشِ والدین» داخلِ پرتالِ دانش‌آموز — با رمزِ مخصوصِ والدین قفل است.
 * بعد از بازشدن: گزارشِ محرمانه‌ی فرزند + گفت‌وگو با معلم و مدیر (Inbox::familyOf).
 */
class FamilyController extends Controller
{
    private function sessionKey(int $studentId): string
    {
        return "family_unlocked_{$studentId}";
    }

    public function index(Request $request, AnalyticsService $analytics): Response
    {
        $user = $request->user();
        $unlocked = (bool) $request->session()->get($this->sessionKey($user->id), false);
        $hasPin = \App\Support\ParentPin::isSet($user);

        $payload = ['unlocked' => $unlocked, 'hasPin' => $hasPin];

        if ($unlocked) {
            $payload['report'] = $analytics->childReport($user, forFamily: true);
            $payload['summary'] = rescue(fn () => \App\Support\FamilySummary::for($user), null);
            $payload['today'] = \App\Support\Today::for($user);
            $payload['cheers'] = FamilyCheer::panelFor($user);
            $payload += \App\Http\Controllers\MessageController::payload(\App\Services\Inbox::familyOf($user), $request);
        }

        if ($unlocked && \App\Models\ScreenTime::ready()) {
            $payload['screen'] = rescue(fn () => app(\App\Services\WellbeingService::class)->status($user), null, false);
        }

        return Inertia::render('Student/Family', $payload);
    }

    /** بازکردنِ قفل با رمزِ والدین (با محدودیتِ تلاش). */
    public function unlock(Request $request): RedirectResponse
    {
        $user = $request->user();
        $request->validate(['pin' => ['required', 'string', 'max:20']]);

        $key = 'family-pin:'.$user->id;
        if (RateLimiter::tooManyAttempts($key, 5)) {
            return back()->withErrors(['pin' => 'تلاشِ زیاد — چند دقیقه صبر کنید.']);
        }

        if (! \App\Support\ParentPin::check($user, (string) $request->pin)) {
            RateLimiter::hit($key, 300);

            return back()->withErrors(['pin' => 'رمزِ والدین درست نیست.']);
        }

        RateLimiter::clear($key);
        $request->session()->put($this->sessionKey($user->id), true);

        return redirect()->route('family');
    }

    /** خروج از بخشِ والدین (قفلِ دوباره). */
    public function lock(Request $request): RedirectResponse
    {
        $request->session()->forget($this->sessionKey($request->user()->id));

        return redirect()->route('dashboard');
    }

    /** «آفرینِ خانواده»: از بخشِ والدین (پشتِ رمز) یا حسابِ والد برای فرزندِ خودش. */
    public function cheer(Request $request, ?User $child = null): RedirectResponse
    {
        $user = $request->user();
        if ($child) {
            abort_unless($user->children()->whereKey($child->id)->exists(), 403);
        } else {
            abort_unless($user->isStudent() && $request->session()->get($this->sessionKey($user->id), false), 403);
        }
        $data = $request->validate([
            'emoji' => ['required', 'string', 'max:16', \Illuminate\Validation\Rule::in(array_column(FamilyCheer::READY, 'emoji'))],
            'text' => ['required', 'string', 'max:120'],
        ], ['text.required' => 'یک جمله انتخاب کنید یا بنویسید.', 'text.max' => 'جمله را کوتاه‌تر بنویسید.']);

        if (! FamilyCheer::send($child ?? $user, $data['emoji'], trim($data['text']))) {
            return back()->withErrors(['text' => 'امروز چند آفرین فرستاده‌اید؛ فردا دوباره بفرستید.']);
        }

        return back()->with('flash', 'آفرینِ شما فرستاده شد 💛 فرزندتان آن را در خانه‌ی خودش می‌بیند.');
    }

    /** بچه «دیدم» را زد. */
    public function cheerSeen(Request $request): RedirectResponse
    {
        if (FamilyCheer::ready()) {
            FamilyCheer::where('student_id', $request->user()->id)->whereNull('seen_at')->update(['seen_at' => now()]);
        }

        return back();
    }
}
