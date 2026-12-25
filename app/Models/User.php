<?php

namespace App\Models;

use App\Support\Roles;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasFactory, Notifiable, HasApiTokens, HasRoles;

    protected $fillable = [
        'school_id', 'name', 'phone', 'email', 'password', 'avatar',
        'theme_id', 'grade', 'national_id', 'birth_date', 'is_active', 'must_change_password', 'settings',
        // دسترسیِ پیامک (معلم) و شماره‌ی ولیِ دانش‌آموز
        'sms_allowed', 'sms_quota', 'parent_phone',
    ];

    protected $hidden = ['password', 'remember_token', 'settings', 'national_id'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'phone_verified_at' => 'datetime',
            'last_login_at'     => 'datetime',
            'last_seen_at'      => 'datetime',
            'birth_date'        => 'date',
            'password'          => 'hashed',
            'is_active'         => 'boolean',
            'must_change_password' => 'boolean',
            'settings'          => 'array',
        ];
    }

    // ---------- روابط ----------

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function theme(): BelongsTo
    {
        return $this->belongsTo(Theme::class);
    }

    /** کلاس‌هایی که این کاربر (به‌عنوان دانش‌آموز) عضو آن‌هاست */
    public function classrooms(): BelongsToMany
    {
        return $this->belongsToMany(Classroom::class, 'classroom_student', 'student_id', 'classroom_id')
            ->withPivot('joined_at');
    }

    /** کلاس‌هایی که این کاربر (به‌عنوان معلم) تدریس می‌کند */
    public function teachingClassrooms(): HasMany
    {
        return $this->hasMany(Classroom::class, 'teacher_id');
    }

    public function children(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'parent_student', 'parent_id', 'student_id')
            ->withPivot('relation');
    }

    public function parents(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'parent_student', 'student_id', 'parent_id')
            ->withPivot('relation');
    }

    public function xpEntries(): HasMany
    {
        return $this->hasMany(XpEntry::class, 'student_id');
    }

    public function skillMastery(): HasMany
    {
        return $this->hasMany(SkillMastery::class, 'student_id');
    }

    public function badges(): BelongsToMany
    {
        return $this->belongsToMany(Badge::class, 'student_badges', 'student_id', 'badge_id')
            ->withPivot('awarded_at');
    }

    // ---------- کمک‌کننده‌ها ----------

    /** جمعِ XP هر کاربر در همان کوئریِ فهرست (برای totalXp بدونِ کوئریِ جدا). */
    public function scopeWithXp($query)
    {
        return $query->withSum('xpEntries as xp_sum', 'amount');
    }

    /** مجموع XP (در صورت نیاز قابل محدود کردن به یک فصل) */
    public function totalXp(?int $seasonId = null): int
    {
        // فهرست‌ها با ->withXp() جمع را در همان یک کوئری می‌آورند (نه یک کوئری برای هر دانش‌آموز)
        if ($seasonId === null && array_key_exists('xp_sum', $this->attributes)) {
            return (int) $this->attributes['xp_sum'];
        }

        return (int) $this->xpEntries()
            ->when($seasonId, fn ($q) => $q->where('season_id', $seasonId))
            ->sum('amount');
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasRole(Roles::SUPER_ADMIN);
    }

    public function isStudent(): bool
    {
        return $this->hasRole(Roles::STUDENT);
    }

    /**
     * نشانیِ وبِ عکسِ کاربر (یا null اگر عکسی ندارد).
     *
     * یک‌جا تعریف شده تا همه‌ی کنترلرها به‌جای تکرارِ Storage::url از همین
     * استفاده کنند و عکسِ کاربر همه‌جا — فهرست‌ها، کارنامه، گزارش — یکسان
     * در دسترس باشد.
     */
    public function getAvatarUrlAttribute(): ?string
    {
        return $this->avatar
            ? \Illuminate\Support\Facades\Storage::disk('public')->url($this->avatar)
            : null;
    }
}
