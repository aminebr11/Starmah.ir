<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Models\Classroom;
use App\Models\User;
use App\Support\Levels;
use App\Support\PhoneShare;
use App\Support\Roles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

/**
 * ویرایش/حذف کاربران و کلاس‌ها با کنترل دسترسی نقش‌محور:
 *  - ادمین کل: همه‌ی مدارس
 *  - مدیر مدرسه: فقط مدرسه‌ی خودش (معلم/دانش‌آموز/کلاس)
 *  - معلم: فقط دانش‌آموزانِ کلاس خودش
 */
class ManagementController extends Controller
{
    use \App\Http\Controllers\Concerns\StoresUploads;

    /** آیا کاربر جاری مجاز به مدیریت این کاربرِ هدف است؟ */
    private function canManageUser(User $actor, User $target): bool
    {
        if ($actor->hasRole(Roles::SUPER_ADMIN)) {
            return true;
        }
        if ($actor->hasRole(Roles::SCHOOL_ADMIN)) {
            return $target->school_id === $actor->school_id && ! $target->hasRole(Roles::SUPER_ADMIN);
        }
        if ($actor->hasRole(Roles::TEACHER)) {
            // فقط دانش‌آموزانِ کلاسِ خودِ معلم
            if (! $target->hasRole(Roles::STUDENT)) {
                return false;
            }
            return Classroom::where('teacher_id', $actor->id)
                ->whereHas('students', fn ($q) => $q->where('users.id', $target->id))->exists();
        }
        return false;
    }

    private function canManageClassroom(User $actor, Classroom $classroom): bool
    {
        if ($actor->hasRole(Roles::SUPER_ADMIN)) {
            return true;
        }
        if ($actor->hasRole(Roles::SCHOOL_ADMIN)) {
            return $classroom->school_id === $actor->school_id;
        }
        return false;
    }

    public function updateUser(Request $request, User $user): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($this->canManageUser($actor, $user), 403);

        \App\Support\FaText::cleanInput($request, ['national_id', 'parent_pin'], ['phone', 'parent_phone']);
        $isTeacherActor = $actor->hasRole(Roles::TEACHER);
        $level = $user->school?->level;

        $rules = [
            'name'        => ['required', 'string', 'max:100'],
            'phone'       => ['required', 'string', 'max:20', PhoneShare::rule($user, (string) $request->input('name'))],
            'national_id' => ['nullable', 'string', 'max:20'],
            'password'    => ['nullable', 'string', 'min:6'],
            'parent_pin'  => ['nullable', 'digits_between:4,8'],
        ];
        // مدیر/ادمین می‌تواند پایه و نام کلاسِ معلم را هم اصلاح کند
        if (! $isTeacherActor && $user->hasRole(Roles::TEACHER)) {
            $rules['grade'] = ['nullable', 'string', Rule::in(Levels::grades($level) ?: Levels::allGrades())];
            $rules['class_name'] = ['nullable', 'string', 'max:60'];
        }
        $data = $request->validate($rules, [], ['grade' => 'پایه']);

        $user->fill(['name' => $data['name'], 'phone' => $data['phone'], 'national_id' => $data['national_id'] ?? $user->national_id]);
        if (! empty($data['password'])) {
            $user->password = Hash::make($data['password']);
            $user->must_change_password = true;
        }
        // رمزِ «بخشِ والدین» — مدیر می‌تواند عوض کند (دیدنی نیست؛ درهم‌شده ذخیره می‌شود)
        if (array_key_exists('parent_pin', $data) && $data['parent_pin'] !== null && $data['parent_pin'] !== '') {
            $settings = $user->settings ?? [];
            $settings['guardian'] = array_merge($settings['guardian'] ?? [], ['pin' => \App\Support\ParentPin::make((string) $data['parent_pin'])]);
            $user->settings = $settings;
        }
        $user->save();

        // به‌روزرسانی کلاسِ معلم
        if (! $isTeacherActor && $user->hasRole(Roles::TEACHER) && (isset($data['grade']) || isset($data['class_name']))) {
            $class = Classroom::where('teacher_id', $user->id)->first();
            if ($class) {
                $class->update(array_filter([
                    'name'  => $data['class_name'] ?? null,
                    'grade' => $data['grade'] ?? null,
                ], fn ($v) => $v !== null && $v !== ''));
            }
        }

        $roleFa = $user->hasRole(Roles::TEACHER) ? 'معلم' : ($user->hasRole(Roles::STUDENT) ? 'دانش‌آموز' : 'کاربر');
        AuditLog::record($actor, "ویرایش {$roleFa}", "«{$user->name}» ویرایش شد");

        return back()->with('flash', "اطلاعات «{$user->name}» به‌روزرسانی شد ✅");
    }

    /**
     * ویرایشِ **پرونده‌ی کاملِ** دانش‌آموز — همان فیلدهایی که هنگامِ ثبت‌نام
     * گرفته شده، به‌علاوه‌ی عکس.
     *
     * چرا جدا از updateUser: آن متد فقط نام/موبایل/کدِملی/رمز را می‌گرفت،
     * پس مشخصاتِ سرپرست، جنسیت، تاریخِ تولد، نشانی و عکس هیچ راهی برای
     * اصلاح نداشتند و پرونده‌ها ناقص می‌ماندند.
     */
    public function updateStudentProfile(Request $request, User $user): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($this->canManageUser($actor, $user) && $user->hasRole(Roles::STUDENT), 403);
        \App\Support\FaText::cleanInput($request, ['national_id', 'parent_pin'], ['phone', 'parent_phone']);
        $level = $user->school?->level;

        $data = $request->validate([
            'first_name'  => ['required', 'string', 'max:60'],
            'last_name'   => ['required', 'string', 'max:60'],
            'phone'       => ['required', 'string', 'max:20', PhoneShare::rule($user, trim($request->input('first_name') . ' ' . $request->input('last_name')))],
            'password'    => ['nullable', 'string', 'min:6'],
            'gender'      => ['nullable', 'in:پسر,دختر'],
            'national_id' => ['nullable', 'digits:10'],
            'birth_date'  => ['nullable', 'date'],
            'grade'       => ['nullable', 'string', Rule::in(Levels::grades($level) ?: Levels::allGrades())],
            'theme_id'    => ['nullable', 'exists:themes,id'],
            'father_name' => ['nullable', 'string', 'max:80'],
            'mother_name' => ['nullable', 'string', 'max:80'],
            'parent_relation' => ['nullable', 'in:پدر,مادر,ولی'],
            'parent_phone' => ['nullable', 'string', 'max:20'],
            'address'      => ['nullable', 'string', 'max:300'],
            'parent_pin'   => ['nullable', 'digits_between:4,8'],
            'avatar'       => ['nullable', 'file', 'max:4096'],
            'remove_avatar' => ['nullable', 'boolean'],
        ], [
            'national_id.digits' => 'کدِ ملی باید ۱۰ رقم باشد.',
            'avatar.max'         => 'حجمِ عکس بیش از حد است. دوباره عکس بگیرید تا خودکار فشرده شود.',
        ], ['grade' => 'پایه']);

        $settings = $user->settings ?? [];
        $guardian = $settings['guardian'] ?? [];

        // فیلدهای سرپرست: رشته‌ی خالی یعنی «پاک کن»، نه «دست نزن»
        foreach ([
            'father_name' => 'father_name', 'mother_name' => 'mother_name',
            'parent_relation' => 'relation', 'parent_phone' => 'phone', 'address' => 'address',
        ] as $in => $key) {
            if (array_key_exists($in, $data)) {
                $v = trim((string) ($data[$in] ?? ''));
                if ($v === '') {
                    unset($guardian[$key]);
                } else {
                    $guardian[$key] = $v;
                }
            }
        }
        if (! empty($data['parent_pin'])) {
            $guardian['pin'] = \App\Support\ParentPin::make((string) $data['parent_pin']);
        }
        $settings['guardian'] = $guardian;
        $settings['gender'] = $data['gender'] ?: null;

        $user->fill([
            'name'        => trim($data['first_name'] . ' ' . $data['last_name']),
            'phone'       => $data['phone'],
            'national_id' => $data['national_id'] ?: null,
            'birth_date'  => $data['birth_date'] ?: null,
            'grade'       => $data['grade'] ?: null,
            'theme_id'    => $data['theme_id'] ?: null,
            'settings'    => $settings,
            // هم‌گام با فرم — پیامک‌های خودکار شماره‌ی ولی را از این ستون می‌خوانند
            'parent_phone' => $guardian['phone'] ?? null,
        ]);
        if (! empty($data['password'])) {
            $user->password = Hash::make($data['password']);
            $user->must_change_password = true;
        }

        // عکس: جایگزینی یا حذف — فایلِ قبلی پاک می‌شود تا دیسک پر نشود
        $old = $user->avatar;
        if ($request->hasFile('avatar')) {
            $user->avatar = $this->storeImageOrFail($request->file('avatar'), 'avatars');
        } elseif (! empty($data['remove_avatar'])) {
            $user->avatar = null;
        }
        $user->save();
        if ($old && $user->avatar !== $old) {
            Storage::disk('public')->delete($old);
        }

        AuditLog::record($actor, 'ویرایشِ پرونده‌ی دانش‌آموز', "پرونده‌ی «{$user->name}» به‌روزرسانی شد");

        return back()->with('flash', "پرونده‌ی «{$user->name}» به‌روزرسانی شد ✅");
    }

    public function destroyUser(Request $request, User $user): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($this->canManageUser($actor, $user), 403);
        abort_if($user->id === $actor->id, 403, 'حذف حساب خودتان ممکن نیست.');

        $name = $user->name;
        $roleFa = $user->hasRole(Roles::TEACHER) ? 'معلم' : ($user->hasRole(Roles::STUDENT) ? 'دانش‌آموز' : 'کاربر');

        // اگر معلم است، کلاس‌هایش هم حذف می‌شوند (دانش‌آموزان از کلاس آزاد می‌شوند)
        if ($user->hasRole(Roles::TEACHER)) {
            Classroom::where('teacher_id', $user->id)->get()->each->delete();
        }
        $user->delete();

        AuditLog::record($actor, "حذف {$roleFa}", "«{$name}» حذف شد");

        return back()->with('flash', "«{$name}» حذف شد 🗑️");
    }

    public function updateClassroom(Request $request, Classroom $classroom): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($this->canManageClassroom($actor, $classroom), 403);
        $level = $classroom->school?->level;

        $data = $request->validate([
            'name'  => ['required', 'string', 'max:60'],
            'grade' => ['required', 'string', Rule::in(Levels::grades($level) ?: Levels::allGrades())],
        ], [], ['grade' => 'پایه']);

        $classroom->update(['name' => $data['name'], 'grade' => $data['grade']]);
        AuditLog::record($actor, 'ویرایش کلاس', "کلاس «{$classroom->name}» (پایه {$classroom->grade}) ویرایش شد");

        return back()->with('flash', 'کلاس به‌روزرسانی شد ✅');
    }

    public function destroyClassroom(Request $request, Classroom $classroom): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($this->canManageClassroom($actor, $classroom), 403);
        $name = $classroom->name;
        $classroom->delete();
        AuditLog::record($actor, 'حذف کلاس', "کلاس «{$name}» حذف شد");

        return back()->with('flash', 'کلاس حذف شد 🗑️');
    }

    /** جابه‌جایی دانش‌آموز به کلاسِ دیگر (مدیر/ادمین). */
    public function moveStudent(Request $request, User $user): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($this->canManageUser($actor, $user) && $user->hasRole(Roles::STUDENT), 403);

        $data = $request->validate(['classroom_id' => ['required', 'integer']]);
        $target = Classroom::findOrFail($data['classroom_id']);
        abort_unless($this->canManageClassroom($actor, $target), 403);

        // از کلاس‌های فعلیِ همان مدرسه جدا و به کلاس هدف متصل شود
        $schoolClassIds = Classroom::where('school_id', $target->school_id)->pluck('id');
        $user->classrooms()->detach($schoolClassIds);
        $user->classrooms()->attach($target->id, ['joined_at' => now()]);

        AuditLog::record($actor, 'تغییر کلاس دانش‌آموز', "«{$user->name}» به کلاس «{$target->name}» منتقل شد");

        return back()->with('flash', "«{$user->name}» به کلاس «{$target->name}» منتقل شد ✅");
    }

    /** تغییر معلمِ یک کلاس (مدیر/ادمین). */
    public function reassignTeacher(Request $request, Classroom $classroom): RedirectResponse
    {
        $actor = $request->user();
        abort_unless($this->canManageClassroom($actor, $classroom), 403);

        $data = $request->validate(['teacher_id' => ['required', 'integer']]);
        $teacher = User::findOrFail($data['teacher_id']);
        abort_unless($teacher->school_id === $classroom->school_id && $teacher->hasRole(Roles::TEACHER), 403);

        // اگر معلم مقصد کلاس دیگری داشته باشد، به همان می‌ماند؛ این کلاس به او هم اضافه می‌شود
        $old = $classroom->teacher?->name;
        $classroom->update(['teacher_id' => $teacher->id]);

        AuditLog::record($actor, 'تغییر معلمِ کلاس', "معلمِ کلاس «{$classroom->name}» از «" . ($old ?? '—') . "» به «{$teacher->name}» تغییر کرد");

        return back()->with('flash', "معلمِ کلاس «{$classroom->name}» به «{$teacher->name}» تغییر کرد ✅");
    }
}
