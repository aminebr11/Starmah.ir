<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/** یک رویدادِ اتصال در کلاسِ آنلاین (قطع/وصلِ رسانه، شکستِ همگام‌سازی، کندیِ سرور، …). */
class OnlineNetEvent extends Model
{
    public $timestamps = false;

    protected $fillable = ['room_id', 'user_id', 'at', 'kind', 'detail'];

    protected $casts = ['at' => 'datetime'];

    /** نوع‌های مجاز (از مرورگر یا خودِ سرور). */
    public const KINDS = [
        'sync_fail',          // همگام‌سازی با سرورِ سایت نرسید (detail: timeout | net | کدِ HTTP)
        'sync_back',          // پس از چند شکست دوباره رسید (detail: ثانیه‌ی قطعی)
        'srv_slow',           // سرورِ سایت خودش کند بود (detail: میلی‌ثانیه‌ی پردازش) — از سمتِ سرور
        'media_reconnecting', // اتصالِ رسانه افتاد و در حالِ برگشتن است
        'media_reconnected',  // برگشت (detail: ثانیه‌ی قطعی)
        'media_lost',         // کاملاً قطع شد (تلاش‌ها تمام شد)
        'media_restart',      // از نو وصل شد
        'media_fail',         // اصلاً وصل نشد (detail: پیامِ خطا)
        'quality',            // کیفیتِ رسانه عوض شد (detail: excellent | good | poor | lost)
        'offline',            // اینترنتِ دستگاه قطع شد
        'online',             // اینترنتِ دستگاه برگشت
        'rec_start', 'rec_error', 'rec_lag', 'rec_stop',
        'upload_fail',        // بارگذاریِ عکس/فایل نشد
        'join',               // ورود (detail: نوعِ شبکه/دستگاه)
    ];

    private static ?bool $ready = null;

    public static function ready(): bool
    {
        return self::$ready ??= Schema::hasTable('online_net_events');
    }
}
