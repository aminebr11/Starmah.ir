<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * پیامِ خانواده: یک معلم یا مدیر (staff_id) ↔ والدینِ یک دانش‌آموز.
 * read_at یعنی «طرفِ مقابل خواند»: پیامِ مدرسه را خانواده، پیامِ والد را فقط همان staff.
 * خواندن، شمردن و اجازه‌ی دسترسی همه در App\Services\Inbox است.
 */
class ParentNote extends Model
{
    protected $fillable = ['school_id', 'student_id', 'sender_id', 'from_parent', 'title', 'body', 'read_at', 'staff_id', 'topic', 'batch_id', 'edited_at'];

    protected $casts = ['from_parent' => 'boolean', 'read_at' => 'datetime', 'edited_at' => 'datetime'];

    protected static function booted(): void
    {
        // پیش از اجرای مهاجرتِ ۱۳۲ این ستون‌ها نیستند؛ نوشتن نباید خطا بدهد
        static::saving(function (ParentNote $n) {
            if (! \App\Services\Inbox::ready()) {
                foreach (['staff_id', 'topic', 'batch_id', 'edited_at'] as $c) {
                    $n->offsetUnset($c);
                }
            } elseif (! $n->from_parent && ! $n->staff_id) {
                $n->staff_id = $n->sender_id;
            }
        });
    }

    public function student(): BelongsTo
    {
        return $this->belongsTo(User::class, 'student_id');
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_id');
    }
}
