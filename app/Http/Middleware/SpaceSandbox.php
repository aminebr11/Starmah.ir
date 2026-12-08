<?php

namespace App\Http\Middleware;

use App\Models\OnlineSpace;
use App\Support\OnlineSpaces;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * «قرنطینه»ی حساب‌های کلاسِ آنلاینِ مستقل (برگزارکننده و مهمان): فقط صفحه‌ی لینکِ کلاسِ خودشان،
 * خودِ کلاس، آزمایشِ اتصال و خروج. هر جای دیگرِ سایت (داشبورد، پروفایل، صفحه‌های مدرسه…) به لینکِ کلاس برمی‌گردد.
 * برای کاربرانِ معمولی فقط یک بررسیِ آرایه‌ی در حافظه است (بدونِ کوئری).
 */
class SpaceSandbox
{
    private const ALLOW = '/^(space\.|online\.(?!list$|supervise$)|logout$)/';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $space = $user ? OnlineSpaces::of($user) : null;
        if ($space === null) {
            return $next($request);
        }
        $name = (string) $request->route()?->getName();
        if ($name !== '' && preg_match(self::ALLOW, $name)) {
            return $next($request);
        }
        if ($request->expectsJson() && ! $request->header('X-Inertia')) {
            return response()->json(['message' => 'این حساب فقط برای کلاسِ آنلاینِ خودش است.'], 403);
        }
        $code = OnlineSpace::whereKey($space)->value('code');

        return redirect($code ? route('space.show', $code) : '/');
    }
}
