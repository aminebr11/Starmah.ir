<?php

namespace App\Models;

use App\Support\DbSchema;
use App\Support\Jalali;
use Illuminate\Database\Eloquent\Model;

/** «آفرینِ خانواده»: پدر و مادر یک جمله‌ی دلگرم‌کننده می‌فرستند و بچه آن را در خانه‌اش می‌بیند. */
class FamilyCheer extends Model
{
    /** جمله‌های آماده درباره‌ی تلاش است، نه نمره و رتبه. */
    public const READY = [
        ['emoji' => '🌟', 'text' => 'به تلاشت افتخار می‌کنم!'],
        ['emoji' => '💪', 'text' => 'دیدم که دست نکشیدی؛ آفرین!'],
        ['emoji' => '🤗', 'text' => 'خیلی دوستت دارم.'],
        ['emoji' => '📚', 'text' => 'چه خوب که امروز وقت گذاشتی!'],
        ['emoji' => '🎈', 'text' => 'امشب با هم بازی کنیم؟'],
        ['emoji' => '🌱', 'text' => 'هر روز داری یک قدم جلو می‌روی.'],
    ];

    public const PER_DAY = 5;

    protected $fillable = ['school_id', 'student_id', 'emoji', 'text', 'seen_at'];

    protected $casts = ['seen_at' => 'datetime'];

    public static function ready(): bool
    {
        return DbSchema::hasTable('family_cheers');
    }

    /** ثبت؛ اگر امروز به سقف رسیده باشد null. */
    public static function send(User $student, string $emoji, string $text): ?self
    {
        if (! self::ready() || self::where('student_id', $student->id)->where('created_at', '>=', now()->startOfDay())->count() >= self::PER_DAY) {
            return null;
        }

        return self::create(['school_id' => $student->school_id, 'student_id' => $student->id, 'emoji' => $emoji, 'text' => $text]);
    }

    /** پیام‌های دیده‌نشده برای خانه‌ی بچه. */
    public static function unseenFor(User $student): array
    {
        return self::ready() ? self::where('student_id', $student->id)->whereNull('seen_at')->latest('id')->limit(3)->get(['id', 'emoji', 'text'])->toArray() : [];
    }

    /** آنچه بالای بخشِ والدین لازم است. */
    public static function panelFor(User $student): ?array
    {
        return self::ready() ? [
            'ready' => self::READY,
            'sent' => self::where('student_id', $student->id)->latest('id')->limit(3)->get()
                ->map(fn ($c) => ['id' => $c->id, 'emoji' => $c->emoji, 'text' => $c->text, 'date' => Jalali::format($c->created_at), 'seen' => (bool) $c->seen_at])->all(),
        ] : null;
    }
}
