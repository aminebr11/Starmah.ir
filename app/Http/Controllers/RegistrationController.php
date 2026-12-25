<?php

namespace App\Http\Controllers;

use App\Models\Classroom;
use App\Models\School;
use App\Models\SchoolRequest;
use App\Models\Theme;
use App\Models\User;
use App\Support\Roles;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Inertia\Response;

class RegistrationController extends Controller
{
    use \App\Http\Controllers\Concerns\StoresUploads;

    /** صفحه‌ی انتخاب نوع ثبت‌نام: مدرسه یا دانش‌آموز. */
    public function choice(): Response
    {
        return Inertia::render('Auth/RegisterChoice');
    }

    /* ---------------- ثبت‌نام مدرسه (درخواست) ---------------- */

    public function schoolForm(Request $request): Response
    {
        $plans = \App\Models\Plan::where('is_active', true)->orderBy('sort')->get()
            ->map(fn ($p) => ['key' => $p->key, 'name' => $p->name, 'price' => (int) $p->price, 'period_label' => $p->period_label, 'highlighted' => (bool) $p->highlighted]);

        return Inertia::render('Auth/RegisterSchool', [
            'plans' => $plans,
            'selectedPlan' => $request->query('plan'),
        ]);
    }

    public function schoolStore(Request $request, \App\Services\PaymentService $pay): RedirectResponse
    {
        $data = $request->validate([
            'school_name'   => ['required', 'string', 'max:150'],
            'manager_name'  => ['required', 'string', 'max:100'],
            'manager_phone' => ['required', 'string', 'max:20'],
            'manager_email' => ['nullable', 'email'],
            'city'          => ['nullable', 'string', 'max:80'],
            'level'         => ['required', 'in:دبستان,متوسطه اول,متوسطه دوم'],
            'classes_count' => ['required', 'integer', 'min:1', 'max:200'],
            'plan_key'      => ['nullable', 'string', 'max:40'],
            'note'          => ['nullable', 'string', 'max:500'],
        ]);

        $req = SchoolRequest::create($data);
        \App\Support\AdminAlert::send('school_request', "🏫 درخواستِ ثبت‌نامِ مدرسه‌ی تازه:\n"
            . ($data['school_name'] ?? '') . (! empty($data['city']) ? ' — ' . $data['city'] : '')
            . "\nمدیر: " . ($data['manager_name'] ?? '') . ' ' . ($data['manager_phone'] ?? ''));
        $plan = $data['plan_key'] ? \App\Models\Plan::where('key', $data['plan_key'])->where('is_active', true)->first() : null;

        // اگر طرحِ رایگان/بدونِ قیمت است → مستقیم به تشکر (بررسیِ دستیِ ادمین)
        if (! $plan || (int) $plan->price === 0) {
            return redirect()->route('register.thanks');
        }

        // ایجادِ تراکنش و آغازِ پرداخت
        $tx = \App\Models\PaymentTransaction::create([
            'gateway' => $pay->provider(), 'amount' => (int) $plan->price,
            'purpose' => 'school_subscription', 'plan_id' => $plan->id,
            'school_request_id' => $req->id, 'payer_name' => $data['manager_name'],
            'payer_phone' => $data['manager_phone'], 'status' => 'pending',
        ]);
        $start = $pay->start($tx, route('pay.callback', $tx));

        if ($start['ok'] && $start['redirect']) {
            return redirect()->away($start['redirect']);
        }

        // درگاه خاموش/ناموفق → پیامِ «بررسیِ دستی»
        return redirect()->route('register.thanks', ['manual' => 1]);
    }

    public function thanks(Request $request): Response
    {
        return Inertia::render('Auth/RegisterThanks', [
            'ref'    => $request->query('ref'),
            'failed' => (bool) $request->query('failed'),
            'manual' => (bool) $request->query('manual'),
        ]);
    }

    /* ---------------- ثبت‌نام دانش‌آموز ---------------- */

    public function studentForm(): Response
    {
        // مدارس فعال به‌همراه معلم‌ها و کلاس‌هایشان (برای انتخاب آبشاری)
        $schools = School::where('status', 'active')->orderBy('name')->get()->map(function ($s) {
            $teachers = Classroom::where('school_id', $s->id)->with('teacher:id,name')->get()
                ->filter(fn ($c) => $c->teacher)
                ->map(fn ($c) => [
                    'classroom_id' => $c->id,
                    'teacher_name' => $c->teacher->name,
                    'class_name'   => $c->name,
                ])->values();

            return ['id' => $s->id, 'name' => $s->name, 'classes' => $teachers];
        })->filter(fn ($s) => $s['classes']->isNotEmpty())->values();

        $themes = Theme::where('is_active', true)->where('key', '!=', 'brand')->orderBy('sort')->get()
            ->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'emoji' => $t->emoji, 'skin' => $t->skin]);

        return Inertia::render('Auth/RegisterStudent', [
            'schools' => $schools,
            'themes'  => $themes,
        ]);
    }

    public function studentStore(Request $request): RedirectResponse
    {
        \App\Support\FaText::cleanInput($request, ['national_id', 'parent_pin'], ['phone', 'parent_phone']);
        $data = $request->validate([
            'first_name'   => ['required', 'string', 'max:60'],
            'last_name'    => ['required', 'string', 'max:60'],
            'gender'       => ['nullable', 'in:پسر,دختر'],
            'national_id'  => ['nullable', 'digits:10'],
            'birth_date'   => ['nullable', 'date'],
            'grade'        => ['nullable', 'string', 'max:40'],
            'phone'        => ['required', 'string', 'max:20'],
            'password'     => ['required', 'string', 'min:6', 'confirmed'],
            'classroom_id' => ['required', 'exists:classrooms,id'],
            'join_code'    => ['required', 'string', 'max:20'],
            'theme_id'     => ['required', 'exists:themes,id'],
            // اطلاعاتِ سرپرست/والدین
            'father_name'    => ['nullable', 'string', 'max:80'],
            'mother_name'    => ['nullable', 'string', 'max:80'],
            'parent_relation'=> ['nullable', 'in:پدر,مادر,ولی'],
            'parent_phone'   => ['required', 'string', 'max:20'],
            'address'        => ['nullable', 'string', 'max:300'],
            'parent_pin'     => ['nullable', 'digits_between:4,8'],
            // عکسِ دانش‌آموز — در مرورگر به JPEGِ کوچک تبدیل می‌شود، پس سقفِ ۴ مگابایت
            // با فاصله‌ی امن کافی است (سقفِ قبلیِ ۲ مگابایت عکسِ خامِ گوشی را رد می‌کرد).
            'avatar'         => ['nullable', 'file', 'max:4096'],
        ], [
            'password.confirmed' => 'تکرارِ رمزِ عبور با رمز یکی نیست.',
            'join_code.required' => 'کدِ کلاس را وارد کنید؛ معلم این کد را به شما می‌دهد.',
            'parent_phone.required' => 'شماره‌ی موبایلِ والد/سرپرست را وارد کنید.',
            'national_id.digits'    => 'کدِ ملی باید ۱۰ رقم باشد.',
            'avatar.max'            => 'حجمِ عکس بیش از حد است. دوباره عکس بگیرید تا خودکار فشرده شود.',
        ]);

        $classroom = Classroom::findOrFail($data['classroom_id']);

        // کدِ کلاس را فقط معلم به خانواده می‌دهد؛ غریبه بدونِ آن عضو نمی‌شود. فقط کدِ غلط شمرده می‌شود
        // تا ثبت‌نامِ یک کلاس از اینترنتِ مشترکِ مدرسه گیر نکند.
        $key = 'join-code:' . $request->ip();
        if (RateLimiter::tooManyAttempts($key, 20)) {
            return back()->withErrors(['join_code' => 'کدِ اشتباه زیاد وارد شد؛ ده دقیقه صبر کنید و کد را از معلم بپرسید.']);
        }
        $typed = strtoupper(preg_replace('/\s+/u', '', \App\Support\FaText::digits($data['join_code'])));
        if (! hash_equals(strtoupper((string) $classroom->join_code), $typed)) {
            RateLimiter::hit($key, 600);

            return back()->withErrors(['join_code' => 'کدِ کلاس درست نیست. کد را از معلم یا مدیرِ مدرسه بگیرید.']);
        }

        // محدودیت طرح: انقضای اشتراک و سقف دانش‌آموز در هر کلاس
        $school = $classroom->school;
        if ($school && $school->isExpired()) {
            return back()->withErrors(['classroom_id' => 'اشتراک این مدرسه منقضی شده است؛ فعلاً امکان ثبت‌نام نیست.']);
        }
        $maxPerClass = $school?->maxStudentsPerClass();
        if ($maxPerClass !== null && $classroom->students()->count() >= $maxPerClass) {
            return back()->withErrors(['classroom_id' => "ظرفیت این کلاس (حداکثر {$maxPerClass} دانش‌آموز) تکمیل است."]);
        }

        // عکس پیش از ساختِ حساب: اگر عکس پذیرفته نشود، حسابِ نیمه‌کاره نمی‌ماند
        $avatar = $request->hasFile('avatar') ? $this->storeImageOrFail($request->file('avatar'), 'avatars') : null;

        // خواهر و برادر می‌توانند شماره‌ی مشترک داشته باشند؛ فقط ثبتِ دوباره‌ی همان بچه نه
        if ($m = \App\Support\PhoneShare::problem($classroom->school_id, $data['phone'], trim($data['first_name'] . ' ' . $data['last_name']))) {
            if ($avatar) {
                \Illuminate\Support\Facades\Storage::disk('public')->delete($avatar);
            }

            return back()->withErrors(['phone' => $m]);
        }

        $pin = ! empty($data['parent_pin']) ? $data['parent_pin'] : (string) random_int(10000, 99999);
        $student = User::create([
            'school_id'   => $classroom->school_id,
            'name'        => trim($data['first_name'] . ' ' . $data['last_name']),
            'phone'       => $data['phone'],
            'avatar'      => $avatar,
            // شماره‌ی ولی در ستونِ خودش هم می‌نشیند — پیامک‌های خودکار از همین ستون می‌خوانند
            'parent_phone' => $data['parent_phone'] ?? null,
            'password'    => Hash::make($data['password']),
            'theme_id'    => $data['theme_id'],
            'national_id' => $data['national_id'] ?? null,
            'birth_date'  => $data['birth_date'] ?? null,
            'grade'       => $data['grade'] ?? null,
            'phone_verified_at' => now(),
            // مشخصاتِ تکمیلی و اطلاعاتِ سرپرست در settings (بدونِ نیاز به ستون‌های تازه)
            'settings'    => [
                'gender'   => $data['gender'] ?? null,
                'guardian' => array_filter([
                    'father_name' => $data['father_name'] ?? null,
                    'mother_name' => $data['mother_name'] ?? null,
                    'relation'    => $data['parent_relation'] ?? null,
                    'phone'       => $data['parent_phone'] ?? null,
                    'address'     => $data['address'] ?? null,
                    // رمزِ «بخشِ والدین» — اگر در فرم داده نشد، خودکار ساخته می‌شود
                    'pin'         => \App\Support\ParentPin::make($pin),
                ], fn ($v) => $v !== null && $v !== ''),
            ],
        ]);
        $student->assignRole(Roles::STUDENT);
        $classroom->students()->syncWithoutDetaching([$student->id => ['joined_at' => now()]]);

        // پیامکِ خوش‌آمد به دانش‌آموز و ولی (رمزی که خودش انتخاب کرده فرستاده نمی‌شود)
        \App\Support\SmsGateway::welcome($student, [
            'classroom' => $classroom, 'teacher' => $classroom->teacher,
            'pin' => $pin,
        ]);

        Auth::login($student);

        return redirect()->route('dashboard');
    }
}
