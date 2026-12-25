<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/**
 * شماره‌ی مشترکِ خواهر و برادر (یا پدرِ معلم و فرزندش): یک شماره می‌تواند چند حساب داشته باشد و هنگامِ ورود
 * «کدام فرزند؟» پرسیده می‌شود. فقط ثبتِ دوباره‌ی همان نفر، یا دو نفر از کادرِ مدرسه با یک شماره، جلوگیری می‌شود.
 */
class PhoneShare
{
    /** پیامِ خطا اگر این شماره برای این نفر پذیرفتنی نیست؛ وگرنه null. */
    public static function problem(?int $schoolId, string $phone, string $name, bool $staff = false, ?int $ignore = null): ?string
    {
        if (trim($phone) === '') {
            return null;
        }
        $same = User::with('roles:id,name')->where('phone', $phone)
            ->where(fn ($q) => $schoolId ? $q->where('school_id', $schoolId) : $q->whereNull('school_id'))
            ->when($ignore, fn ($q) => $q->where('id', '!=', $ignore))->get();
        $key = fn (string $n) => preg_replace('/[\s\x{200c}]+/u', '', FaText::norm($n));
        if ($same->contains(fn ($u) => $key((string) $u->name) === $key($name))) {
            return "«{$name}» با همین شماره قبلاً ثبت شده است؛ با همان حساب وارد شوید.";
        }
        if ($staff && $same->contains(fn ($u) => $u->hasAnyRole([Roles::TEACHER, Roles::SCHOOL_ADMIN, Roles::SUPER_ADMIN]))) {
            return 'این شماره برای یکی دیگر از همکاران ثبت شده است.';
        }
        // دو بار زدنِ دکمه‌ی ثبت، دو حسابِ یکسان نسازد
        if (! $ignore && ! Cache::add('phone-new:' . sha1($schoolId . '|' . $phone . '|' . $key($name)), 1, 5)) {
            return 'همین حالا در حالِ ثبت است؛ چند ثانیه صبر کنید.';
        }

        return null;
    }

    /** قاعده‌ی اعتبارسنجی برای فرم‌های ویرایش. */
    public static function rule(User $user, string $name): \Closure
    {
        return function ($attr, $value, $fail) use ($user, $name) {
            $staff = $user->hasAnyRole([Roles::TEACHER, Roles::SCHOOL_ADMIN, Roles::SUPER_ADMIN]);
            if ($m = self::problem($user->school_id, FaText::phone((string) $value), $name, $staff, $user->id)) {
                $fail($m);
            }
        };
    }

    /** @return array<int,array{id:int,name:string,sub:string,avatar:?string}> برای صفحه‌ی انتخاب */
    public static function cards($users): array
    {
        $role = [Roles::STUDENT => 'دانش‌آموز', Roles::TEACHER => 'معلم', Roles::PARENT => 'والد', Roles::SCHOOL_ADMIN => 'مدیرِ مدرسه', Roles::SUPER_ADMIN => 'مدیرِ سایت'];

        return collect($users)->map(fn (User $u) => [
            'id' => $u->id, 'name' => $u->name, 'avatar' => $u->avatar_url,
            'sub' => implode(' · ', array_filter([$role[$u->getRoleNames()->first()] ?? null, $u->grade ? 'پایه‌ی ' . $u->grade : null, $u->school?->name])),
        ])->values()->all();
    }
}
