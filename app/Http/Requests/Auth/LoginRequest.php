<?php

namespace App\Http\Requests\Auth;

use App\Models\User;
use App\Support\FaText;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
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
     * حساب‌هایی که این شماره/ایمیل و این رمز بازشان می‌کند. معمولاً یکی؛ برای خواهر و برادر با شماره و رمزِ یکسان بیشتر.
     *
     * @return Collection<int,User>
     *
     * @throws ValidationException
     */
    public function matches(): Collection
    {
        $this->ensureIsNotRateLimited();

        $login = (string) $this->input('login');
        $field = filter_var($login, FILTER_VALIDATE_EMAIL) ? 'email' : 'phone';
        $pass = (string) $this->input('password');

        // زمانِ پاسخ ثابت می‌ماند تا از روی آن نشود فهمید شماره حساب دارد یا نه
        $found = (new Timebox)->call(function () use ($login, $field, $pass) {
            // اول دقیقاً همان که تایپ شده؛ بعد همان با رقمِ لاتین («۰۹۱۲…» و رمزِ «۱۲۳۴۵۶» از صفحه‌کلیدِ فارسی)
            foreach (array_unique([$login, $field === 'phone' ? FaText::phone($login) : trim($login)]) as $l) {
                $users = User::where($field, $l)->whereNotNull('password')->orderBy('id')->limit(12)->get();
                foreach (array_unique([$pass, FaText::digits($pass)]) as $p) {
                    $ok = $users->filter(fn (User $u) => Hash::check($p, $u->password))->values();
                    if ($ok->isNotEmpty()) {
                        return $ok;
                    }
                }
            }

            return new Collection;
        }, 200000);

        if ($found->isEmpty()) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'login' => trans('auth.failed'),
            ]);
        }
        RateLimiter::clear($this->throttleKey());

        return $found;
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
