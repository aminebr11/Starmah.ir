<?php

namespace App\Models;

use App\Support\DbSchema;
use Illuminate\Database\Eloquent\Model;

/** چالش‌های آزمایشگاه که یک دانش‌آموز در یک روز با یک ابزار حل کرده است. */
class LabRun extends Model
{
    protected $fillable = ['student_id', 'tool', 'day', 'solved', 'tried'];

    public static function ready(): bool
    {
        return DbSchema::hasTable('lab_runs') && DbSchema::hasColumn('missions', 'tool');
    }

    public static function solvedToday(int $studentId, ?string $tool): int
    {
        if (! $tool || ! self::ready()) {
            return 0;
        }

        return (int) self::where('student_id', $studentId)->where('tool', $tool)->where('day', now()->toDateString())->value('solved');
    }
}
