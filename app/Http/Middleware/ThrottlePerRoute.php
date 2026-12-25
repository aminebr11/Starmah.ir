<?php

namespace App\Http\Middleware;

use Illuminate\Routing\Middleware\ThrottleRequests;

/**
 * «throttle:60,1» لاراول برای هر کاربر فقط یک شمارنده‌ی مشترک بینِ همه‌ی مسیرها دارد؛ یعنی مأموریت، بلندخوانی و
 * نظرسنجیِ خودکارِ مسابقه از یک سهم کم می‌کنند و جوابِ بچه در مسابقه رد می‌شد. اینجا هر مسیر شمارنده‌ی خودش را دارد.
 */
class ThrottlePerRoute extends ThrottleRequests
{
    protected function resolveRequestSignature($request)
    {
        return parent::resolveRequestSignature($request) . ':' . sha1((string) ($request->route()?->getName() ?: $request->route()?->uri()));
    }
}
