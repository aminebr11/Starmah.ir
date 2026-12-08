<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Schema;

/**
 * «کلاسِ آنلاینِ مستقل» (فضا) برای کسانی که عضوِ مدرسه نیستند.
 * وضعیت: pending → active (یا rejected)؛ ادمین می‌تواند disabled کند. «منقضی» از روی expires_at.
 */
class OnlineSpace extends Model
{
    protected $fillable = ['code', 'track', 'title', 'name', 'phone', 'email', 'org', 'note', 'capacity_req', 'capacity', 'days_req',
        'starts_on', 'expires_at', 'status', 'host_id', 'room_id', 'reviewed_by', 'admin_note', 'ip', 'exam_school_id'];

    protected $casts = ['starts_on' => 'date', 'expires_at' => 'datetime'];

    /** گزینه‌های مدت (روز) در فرمِ درخواست. */
    public const DURATIONS = [1 => 'یک روز', 7 => 'یک هفته', 30 => 'یک ماه', 60 => 'دو ماه', 90 => 'سه ماه'];

    private static ?bool $ready = null;

    /** جدول ساخته شده است؟ (پیش از اجرای migration، صفحه‌ها خطای ۵۰۰ ندهند) */
    public static function ready(): bool
    {
        return self::$ready ??= rescue(fn () => Schema::hasTable('online_spaces') && Schema::hasColumn('online_rooms', 'space_id'), false, false);
    }

    private static ?bool $examReady = null;

    /** ستونِ «بانکِ سؤالات برای آزمونِ کلاسی» ساخته شده است؟ */
    public static function examReady(): bool
    {
        return self::$examReady ??= rescue(fn () => Schema::hasColumn('online_spaces', 'exam_school_id'), false, false);
    }

    public function host(): BelongsTo { return $this->belongsTo(User::class, 'host_id'); }
    public function rooms(): HasMany { return $this->hasMany(OnlineRoom::class, 'space_id'); }

    public function expired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function started(): bool
    {
        return $this->starts_on === null || ! $this->starts_on->isFuture();
    }

    /** کلاس قابلِ استفاده است: فعال، شروع شده و منقضی نشده. */
    public function usable(): bool
    {
        return $this->status === 'active' && $this->started() && ! $this->expired();
    }

    /** وضعیتِ نمایشی: pending | active | soon | expired | disabled | rejected */
    public function state(): string
    {
        if ($this->status !== 'active') {
            return $this->status;
        }

        return $this->expired() ? 'expired' : ($this->started() ? 'active' : 'soon');
    }

    public function link(): ?string
    {
        return $this->code ? url('/c/' . $this->code) : null;
    }

    /** جلسه‌ی زنده‌ی همین فضا (یا null). */
    public function liveRoom(): ?OnlineRoom
    {
        $r = $this->room_id ? OnlineRoom::find($this->room_id) : null;
        if ($r && $r->live()) {
            $r->closeIfAbandoned();
        }

        return $r && $r->live() ? $r : null;
    }
}
