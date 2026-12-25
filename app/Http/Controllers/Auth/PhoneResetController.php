<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\SmsService;
use App\Support\FaText;
use App\Support\PhoneShare;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Inertia\Response;

/**
 * بازیابیِ رمز با «کدِ پیامکی» — روشِ دومِ فراموشیِ رمز (در کنارِ ایمیل).
 * وابسته به «سامانه‌ی پیامکِ» تنظیم‌شده در تنظیماتِ ادمین.
 */
class PhoneResetController extends Controller
{
    private const ALL_PER_HOUR = 150;

    public function create(Request $request, SmsService $sms): Response
    {
        return Inertia::render('Auth/PhoneReset', [
            'smsEnabled' => $sms->enabled(),
            'sent'       => (bool) $request->session()->get('otp_phone'),
            'phone'      => $request->session()->get('otp_phone'),
            // کد درست بود ولی این شماره چند حساب دارد: رمزِ کدام عوض شود؟
            'accounts'   => $request->session()->get('otp_accounts', []),
        ]);
    }

    /** گامِ ۱: ارسالِ کد به موبایل. */
    public function send(Request $request, SmsService $sms): RedirectResponse
    {
        $request->validate(['phone' => ['required', 'string', 'max:20']]);
        $phone = FaText::phone((string) $request->phone);

        $key = 'otp-send:'.$phone;
        if (RateLimiter::tooManyAttempts($key, 3)) {
            return back()->withErrors(['phone' => 'درخواستِ زیاد — چند دقیقه صبر کنید.']);
        }
        // هر شماره ۶ بار در روز؛ هر نشانیِ اینترنتی ۳۰ بار در ساعت (چند خانواده پشتِ یک نشانی‌اند)
        $limits = ['otp-day:' . $phone => [6, 86400], 'otp-ip:' . $request->ip() => [30, 3600]];
        foreach ($limits as $k => [$max]) {
            if (RateLimiter::tooManyAttempts($k, $max)) {
                return back()->withErrors(['phone' => 'درخواستِ زیاد — بعداً دوباره امتحان کنید یا از معلم بخواهید رمز را عوض کند.']);
            }
        }
        RateLimiter::hit($key, 120);
        foreach ($limits as $k => [, $sec]) {
            RateLimiter::hit($k, $sec);
        }

        // برای جلوگیری از افشای وجودِ حساب، پیام یکسان است؛ فقط اگر کاربر باشد کد می‌فرستیم
        $user = User::where('phone', $phone)->exists();
        // سقفِ کلِ سایت: کسی نتواند با شماره‌های زیاد، شارژِ پیامک را تمام کند
        if ($user && ! RateLimiter::attempt('otp-all', self::ALL_PER_HOUR, fn () => true, 3600)) {
            \Illuminate\Support\Facades\Log::warning('otp hourly cap reached');

            return back()->withErrors(['phone' => 'همین حالا درخواستِ بازیابی زیاد است؛ یک ساعتِ دیگر دوباره امتحان کنید یا از معلم کمک بگیرید.']);
        }
        if ($user) {
            $code = (string) random_int(100000, 999999);
            Cache::put('otp:'.$phone, $code, now()->addMinutes(5));
            $sms->send($phone, "ستاره ماه: کدِ بازیابیِ رمزِ شما: {$code}\nتا ۵ دقیقه معتبر است.");
        }

        $request->session()->put('otp_phone', $phone);

        return back()->with('flash', 'اگر این شماره در سامانه ثبت باشد، کدِ بازیابی برایش پیامک شد.');
    }

    /** گامِ ۲: تأییدِ کد و تنظیمِ رمزِ جدید. */
    public function reset(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'phone'    => ['required', 'string', 'max:20'],
            'code'     => ['required', 'string', 'max:20'],
            'password' => ['required', 'string', 'min:6', 'confirmed'],
        ], ['password.confirmed' => 'تکرارِ رمز یکی نیست.']);
        $phone = FaText::phone($data['phone']);

        $key = 'otp-verify:'.$phone;
        if (RateLimiter::tooManyAttempts($key, 6)) {
            return back()->withErrors(['code' => 'تلاشِ زیاد — بعداً دوباره امتحان کنید.']);
        }

        $expected = Cache::get('otp:'.$phone);
        if (! $expected || ! hash_equals($expected, trim(FaText::digits($data['code'])))) {
            RateLimiter::hit($key, 300);

            return back()->withErrors(['code' => 'کد نادرست یا منقضی است.']);
        }

        $users = User::with('school:id,name')->where('phone', $phone)->orderBy('id')->get();
        if ($users->isEmpty()) {
            return back()->withErrors(['phone' => 'کاربری با این شماره یافت نشد.']);
        }
        $user = $users->count() === 1 ? $users->first() : $users->firstWhere('id', (int) $request->input('user_id'));
        if (! $user) {
            return back()->with('otp_accounts', PhoneShare::cards($users));
        }

        $user->update(['password' => Hash::make($data['password']), 'must_change_password' => false]);
        Cache::forget('otp:'.$phone);
        RateLimiter::clear($key);
        $request->session()->forget('otp_phone');

        return redirect()->route('login')->with('status', ($users->count() > 1 ? "رمزِ «{$user->name}» تغییر کرد؛ " : 'رمزِ شما با موفقیت تغییر کرد؛ ') . 'اکنون وارد شوید.');
    }
}
