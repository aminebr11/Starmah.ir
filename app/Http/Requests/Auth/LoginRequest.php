<?php

namespace App\Http\Requests\Auth;

use App\Support\FaText;
use App\Support\Roles;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        // ورود با موبایل یا ایمیل (در ایران موبایل مرسوم‌تر است)
        return [
            'login' => ['required', 'string'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        $login = (string) $this->input('login');
        $field = filter_var($login, FILTER_VALIDATE_EMAIL) ? 'email' : 'phone';
        $pass = (string) $this->input('password');

        // اول دقیقاً همان که تایپ شده؛ بعد همان با رقمِ لاتین («۰۹۱۲…» و رمزِ «۱۲۳۴۵۶» از صفحه‌کلیدِ فارسی)
        $ok = false;
        foreach (array_unique([$login, $field === 'phone' ? FaText::phone($login) : trim($login)]) as $l) {
            foreach (array_unique([$pass, FaText::digits($pass)]) as $p) {
                if ($ok = Auth::attempt([$field => $l, 'password' => $p], $this->boolean('remember'))) {
                    break 2;
                }
            }
        }
        if (! $ok) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'login' => trans('auth.failed'),
            ]);
        }

        RateLimiter::clear($this->throttleKey());

        // رمزِ نمونه («password») در راهنمای عمومی نوشته شده بود؛ کادرِ مدرسه با آن کار را ادامه نمی‌دهد
        $user = Auth::user();
        if ($pass === 'password' && $user->hasAnyRole([Roles::SUPER_ADMIN, Roles::SCHOOL_ADMIN, Roles::TEACHER])) {
            $user->forceFill(['must_change_password' => true])->save();
        }
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'login' => trans('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower(FaText::phone((string) $this->input('login'))).'|'.$this->ip());
    }
}
