<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * اجرای زنده‌ی یک آزمونِ هوشمند در کلاسِ آنلاین.
 * plan: ترتیب و زمانِ هر سؤال [{i: اندیسِ سؤال در آزمون, sec}] — زمان‌بندی از started_ms حساب می‌شود.
 */
class OnlineExam extends Model
{
    protected $fillable = ['room_id', 'smart_exam_id', 'mode', 'status', 'started_ms', 'ends_ms', 'paused_ms', 'plan', 'settings', 'xp_done'];

    protected $casts = ['plan' => 'array', 'settings' => 'array', 'xp_done' => 'boolean'];

    public function exam(): BelongsTo { return $this->belongsTo(SmartExam::class, 'smart_exam_id'); }

    public function room(): BelongsTo { return $this->belongsTo(OnlineRoom::class, 'room_id'); }

    /** رتبه‌بندیِ ذخیره‌شده پاک شود تا با نمره‌ی تازه از نو حساب شود (بعد از باطل‌کردن یا تصحیحِ تشریحی). */
    public static function forgetFinal(?int $id): void
    {
        if ($id && ($oe = self::find($id)) && $oe->status === 'ended') {
            rescue(fn () => self::whereKey($oe->id)->update(['settings' => json_encode(array_diff_key($oe->settings ?? [], ['final' => 1]), JSON_UNESCAPED_UNICODE)]), null, true);
        }
    }

    public static function ready(): bool
    {
        return \App\Support\DbSchema::hasTable('online_exams') && \App\Support\DbSchema::hasColumn('smart_exam_attempts', 'online_exam_id');
    }

    public function opt(string $key, mixed $default = null): mixed
    {
        return ($this->settings ?? [])[$key] ?? $default;
    }
}
