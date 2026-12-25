<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LiveContestPlayer extends Model
{
    protected $fillable = ['live_contest_id', 'student_id', 'score', 'correct', 'streak', 'last_seen_at'];

    protected $casts = ['last_seen_at' => 'datetime', 'shadow' => 'boolean'];

    /** «👻 ثبت نشود» هرگز به دانش‌آموز/والد فرستاده نشود (فقط کدِ سمتِ معلم آن را می‌خواند). */
    protected $hidden = ['shadow', 'shadow_undo'];


    /** «👻 ثبت نشود»ِ زمان‌دارِ معلم: بازیکنِ تازه از همان اول سایه است. */
    protected static function booted(): void
    {
        static::created(fn (self $p) => \App\Services\ShadowService::stamp($p,
            (int) LiveContest::whereKey($p->live_contest_id)->value('teacher_id'), 'game'));
    }

    public function student(): BelongsTo { return $this->belongsTo(User::class, 'student_id'); }
}
