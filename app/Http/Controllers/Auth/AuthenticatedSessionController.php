<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Models\User;
use App\Support\PhoneShare;
use App\Support\Roles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

class AuthenticatedSessionController extends Controller
{
    /**
     * Display the login view.
     */
    public function create(): Response
    {
        return Inertia::render('Auth/Login', [
            'canResetPassword' => Route::has('password.request'),
            'status' => session('status'),
        ]);
    }

    /**
     * Handle an incoming authentication request.
     */
    public function store(LoginRequest $request): RedirectResponse
    {
        $users = $request->matches();
        $weak = $request->input('password') === 'password';
        if ($users->count() > 1) {
            $request->session()->put('login_which', ['ids' => $users->modelKeys(), 'remember' => $request->boolean('remember'), 'weak' => $weak, 'until' => now()->addMinutes(10)->timestamp]);

            return redirect()->route('login.which');
        }

        return $this->enter($request, $users->first(), $request->boolean('remember'), $weak);
    }

    /** «کدام فرزند؟» — فقط حساب‌هایی که همین حالا رمزشان درست وارد شده. */
    public function which(Request $request): Response|RedirectResponse
    {
        $w = $this->waiting($request);

        return $w ? Inertia::render('Auth/ChooseAccount', ['accounts' => PhoneShare::cards(User::with('school:id,name')->whereKey($w['ids'])->orderBy('id')->get())])
            : redirect()->route('login');
    }

    public function choose(Request $request): RedirectResponse
    {
        $w = $this->waiting($request);
        $user = $w && in_array((int) $request->input('id'), $w['ids'], true) ? User::find((int) $request->input('id')) : null;
        $request->session()->forget('login_which');

        return $user ? $this->enter($request, $user, $w['remember'], $w['weak']) : redirect()->route('login');
    }

    private function waiting(Request $request): ?array
    {
        $w = $request->session()->get('login_which');

        return $w && $w['until'] >= now()->timestamp ? $w : null;
    }

    private function enter(Request $request, User $user, bool $remember, bool $weak): RedirectResponse
    {
        Auth::login($user, $remember);
        $request->session()->regenerate();

        // رمزِ نمونه («password») در راهنمای عمومی نوشته شده بود؛ کادرِ مدرسه با آن کار را ادامه نمی‌دهد
        if ($weak && $user->hasAnyRole([Roles::SUPER_ADMIN, Roles::SCHOOL_ADMIN, Roles::TEACHER])) {
            $user->forceFill(['must_change_password' => true])->save();
        }

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();

        $request->session()->regenerateToken();

        return redirect('/');
    }
}
