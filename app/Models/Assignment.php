<?php

namespace App\Models;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Assignment extends Model
{
    use BelongsToSchool;

    protected $fillable = [
        'school_id', 'classroom_id', 'teacher_id', 'title', 'type',
        'skill_ids', 'question_count', 'due_at', 'config', 'is_published',
    ];

    protected $casts = [
        'skill_ids'    => 'array',
        'config'       => 'array',
        'due_at'       => 'datetime',
        'is_published' => 'boolean',
    ];

    use \App\Models\Concerns\StampsPublishDate;

    protected function publishStampColumn(): string { return 'config'; }

    protected function scheduledPublishAt(): ?\Carbon\Carbon
    {
        $at = $this->config['scheduled_at'] ?? null;

        return $at ? \Carbon\Carbon::parse($at) : null;
    }

    public function isPublishedState(bool $original = false): bool
    {
        return (bool) ($original ? $this->getOriginal('is_published') : $this->is_published);
    }

    public function classroom(): BelongsTo { return $this->belongsTo(Classroom::class); }
    public function submissions(): HasMany { return $this->hasMany(AssignmentSubmission::class); }
}
