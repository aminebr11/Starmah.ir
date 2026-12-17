<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** علامتِ زمان‌دارِ «👻 ثبت نشود» که معلم روی یک دانش‌آموز می‌گذارد. */
class ShadowMark extends Model
{
    protected $fillable = ['teacher_id', 'student_id', 'kinds', 'until', 'ended_at', 'note'];

    protected $casts = ['until' => 'datetime', 'ended_at' => 'datetime'];

    public const KINDS = ['all', 'exams', 'games'];

    public function student(): BelongsTo { return $this->belongsTo(User::class, 'student_id'); }

    /** علامت‌هایی که الان روشن‌اند. */
    public function scopeActive(Builder $q): Builder
    {
        return $q->whereNull('ended_at')->where(fn ($w) => $w->whereNull('until')->orWhere('until', '>', now()));
    }
}
