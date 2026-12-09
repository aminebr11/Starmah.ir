<?php

namespace App\Providers;

use Illuminate\Support\Facades\Vite;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // حافظه‌های موقتِ «هر درخواست» (فیدِ اعلان‌ها، کلاس‌های ناظر) بعد از پاسخ خالی شوند،
        // تا در پردازه‌های ماندگار (صف، تست، Octane) داده‌ی کهنه به درخواستِ بعدی نرسد.
        $this->app->terminating(function () {
            \App\Support\Notifications::forget();
            \App\Support\ClassSupervision::forget();
        });

        // «کلاسِ آنلاین»: هر نوع درخواست شمارنده‌ی جدای خودش را دارد (برای هر نفر در هر کلاس)؛
        // throttle:N معمولی یک شمارنده‌ی مشترک برای همه‌ی مسیرها داشت و معلمی که با ۴۰ نفر
        // تبادلِ اتصال می‌کرد، همگام‌سازی‌اش «429» می‌گرفت.
        $key = fn (string $kind) => fn (\Illuminate\Http\Request $r) => \Illuminate\Cache\RateLimiting\Limit::perMinute(
            // ping/speed: «🔍 آزمایشِ اتصال» (۱۰ ping در هر بار؛ آپلود/دانلودِ آزمایشی)
            ['sync' => 300, 'signal' => 1500, 'act' => 600, 'chat' => 40, 'ping' => 120, 'speed' => 20][$kind]
        )->by($kind . ':' . ($r->user()?->id ?? $r->ip()) . ':' . (is_object($r->route('room')) ? $r->route('room')->id : $r->route('room')));
        foreach (['sync', 'signal', 'act', 'chat', 'ping', 'speed'] as $kind) {
            \Illuminate\Support\Facades\RateLimiter::for('online-' . $kind, $key($kind));
        }

        // حذفِ یک موضوع (املا، مسابقه، کاربرگ، بازی، آزمون، مأموریت، محتوا…) → اعلان‌هایش هم کامل پاک شوند
        foreach (\App\Support\NoticeCleanup::MODELS as $model) {
            if (class_exists($model)) {
                $model::deleted(fn ($m) => rescue(fn () => \App\Support\NoticeCleanup::purge($m), null, true));
            }
        }

        // روی سرورِ واقعی، هشدار و Deprecatedِ PHP نباید وسطِ پاسخ چاپ شود؛ روی بعضی
        // هاست‌ها display_errors روشن است و همین JSONِ پاسخ‌ها را خراب می‌کرد
        // (مثلاً «پاسخِ نامعتبر از سرور (200)» در طراحیِ سؤال). خطاها همچنان در لاگ ثبت می‌شوند.
        if (! config('app.debug')) {
            @ini_set('display_errors', '0');
        }

        // مصرفِ توکنِ هوش مصنوعی از پاسخِ همه‌ی سرویس‌ها
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Http\Client\Events\ResponseReceived::class, [\App\Support\AiUsage::class, 'handle']);

        // آخرین ورود و شمارِ ورودها — برای گزارشِ بازدید
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Auth\Events\Login::class, function ($e) {
            try {
                \Illuminate\Support\Facades\DB::table('users')->where('id', $e->user->getAuthIdentifier())->update([
                    'last_login_at' => now(), 'last_seen_at' => now(), 'login_count' => \Illuminate\Support\Facades\DB::raw('login_count + 1'),
                ]);
            } catch (\Throwable $x) {
                report($x); // ورود هرگز نباید به‌خاطرِ آمار شکست بخورد
            }
        });

        // Vite::prefetch عمداً خاموش است.
        //
        // به‌صورتِ پیش‌فرض برای **همه‌ی** فایل‌های build (اینجا ۱۱۶ تکه،
        // نزدیکِ ۱.۷ مگابایت، شاملِ three.js و صفحه‌های معلم و ادمین) تگِ
        // prefetch می‌گذاشت — حتی برای مهمانی که فقط صفحه‌ی اول را باز کرده.
        // روی موبایل و اینترنتِ همراه این یعنی مصرفِ بی‌هوده‌ی حجم و اشغالِ
        // پهنای باند درست همان لحظه‌ای که کاربر می‌خواهد روی دکمه بزند.
        // هر صفحه همچنان تکه‌ی خودش را هنگامِ نیاز می‌گیرد (۱۵ تا ۳۰ کیلوبایت).
    }
}
