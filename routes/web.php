<?php

use App\Http\Controllers\Admin\PlatformController;
use App\Http\Controllers\Admin\SchoolApprovalController;
use App\Http\Controllers\ExamController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\RegistrationController;
use App\Http\Controllers\SchoolAdmin\SchoolDashboardController;
use App\Http\Controllers\SchoolAdmin\TeacherController as SchoolTeacherController;
use App\Http\Controllers\WelcomeController;
use App\Http\Controllers\LeaderboardController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\PracticeController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProgressController;
use App\Http\Controllers\Teacher\AssignmentController;
use App\Http\Controllers\Teacher\DisciplineController;
use App\Http\Controllers\Teacher\TeacherDashboardController;
use App\Http\Controllers\ThemeController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// کنترلرهای تک‌متدی به‌صورتِ [Class, '__invoke'] ثبت می‌شوند: اگر در به‌روزرسانی فایلشان جا بماند،
// فقط همان آدرس خطا می‌دهد، نه کلِ سایت («Invalid route action» هنگامِ بارگذاریِ مسیرها).
Route::get('/', [WelcomeController::class, '__invoke'])->name('welcome');

// صفحه‌ی درباره‌ی معلم/کلاس — عمومی
Route::get('/about', fn () => Inertia::render('About'))->name('about');

// راهنمای نصبِ اپ روی اندروید و آیفون (PWA)
Route::get('/install', fn () => Inertia::render('Install'))->name('install');

// نقطه‌ی ورود مشترک — بر اساس نقش هدایت می‌شود
// ضربانِ حضور: آنلاین‌بودن و زمانِ فعالِ کاربرانِ واردشده
Route::post('/presence', function (\Illuminate\Http\Request $r) {
    \App\Support\VisitTracker::hit($r, false);
    // دانش‌آموز: زمانِ استفاده (سلامتِ دیجیتال) — یادآوریِ استراحت و قفلِ بعد از سقف
    // کلاسِ آنلاین درس است: زمانش در سقفِ روزانه شمرده نمی‌شود و وسطش «استراحت» نمی‌آید
    $inClass = $r->boolean('in_class') || preg_match('#/online(-check)?/#', (string) $r->headers->get('referer'));
    if ($r->user()?->isStudent() && ! $inClass) {
        $wb = rescue(fn () => app(\App\Services\WellbeingService::class)->beat($r->user()), null, true);
        if ($wb) return response()->json(['wellbeing' => $wb]);
    }
    return response()->noContent();
})->middleware(['auth', 'throttle:10,1'])->name('presence');

// صفحه‌ای که با پیش‌بارگذاری باز شد (درخواستی به سرور نرسید) هم در آمارِ بازدید شمرده شود
Route::post('/presence/view', function (\Illuminate\Http\Request $r) {
    $path = (string) $r->input('path', '');
    if ($path === '' || $path[0] !== '/' || strlen($path) > 300) return response()->noContent();
    $name = rescue(fn () => app('router')->getRoutes()->match(\Illuminate\Http\Request::create($path, 'GET'))->getName(), null, false);
    if ($name) \App\Support\VisitTracker::hit($r, true, $name);
    return response()->noContent();
})->middleware(['auth', 'throttle:60,1'])->name('presence.view');

Route::get('/dashboard', [HomeController::class, '__invoke'])->middleware('auth')->name('dashboard');

// صفحه‌ی قیمت (عمومی) + بازگشت از درگاهِ پرداخت
Route::get('/pricing', [\App\Http\Controllers\PricingController::class, 'index'])->name('pricing');
Route::get('/pay/callback/{transaction}', [\App\Http\Controllers\PublicPaymentController::class, 'callback'])->name('pay.callback');

/* ---------------- ثبت‌نام (عمومی) ---------------- */
Route::middleware('guest')->group(function () {
    Route::get('/register', [RegistrationController::class, 'choice'])->name('register');
    Route::get('/register/school', [RegistrationController::class, 'schoolForm'])->name('register.school');
    Route::post('/register/school', [RegistrationController::class, 'schoolStore'])->name('register.school.store');
    Route::get('/register/thanks', [RegistrationController::class, 'thanks'])->name('register.thanks');
    Route::get('/register/student', [RegistrationController::class, 'studentForm'])->name('register.student');
    Route::post('/register/student', [RegistrationController::class, 'studentStore'])->middleware('throttle:60,1,register')->name('register.student.store');
});

/* ---------------- ادمین کل (سوپرادمین) ---------------- */
Route::middleware(['auth', 'role:super_admin'])->prefix('admin')->name('admin.')->group(function () {
    // 🤖 باتِ معلم (بله / تلگرام)
    Route::get('/bot', [\App\Http\Controllers\Bot\BotSettingsController::class, 'admin'])->name('bot');
    Route::post('/bot', [\App\Http\Controllers\Bot\BotSettingsController::class, 'adminSave'])->name('bot.save');
    Route::post('/bot/{platform}/webhook', [\App\Http\Controllers\Bot\BotSettingsController::class, 'adminWebhook'])->whereIn('platform', ['bale', 'telegram'])->name('bot.webhook');
    Route::post('/bot/{platform}/diagnose', [\App\Http\Controllers\Bot\BotSettingsController::class, 'adminDiagnose'])->whereIn('platform', ['bale', 'telegram'])->name('bot.diagnose');
    Route::post('/bot/brain-test', [\App\Http\Controllers\Bot\BotSettingsController::class, 'adminBrain'])->middleware('throttle:10,1')->name('bot.brain');
    Route::get('/', [PlatformController::class, 'overview'])->name('overview');
    Route::get('/schools', [SchoolApprovalController::class, 'index'])->name('schools');
    Route::get('/schools/{school}/manage', [\App\Http\Controllers\Admin\SchoolManageController::class, 'show'])->name('schools.manage');
    Route::put('/schools/{school}', [\App\Http\Controllers\Admin\SchoolManageController::class, 'update'])->name('schools.update');
    // حذفِ کاملِ مدرسه به‌همراهِ همه‌ی داده‌هایش (نیازمندِ تایپِ نامِ مدرسه)
    Route::delete('/schools/{school}', [\App\Http\Controllers\Admin\SchoolManageController::class, 'destroy'])->name('schools.destroy');
    Route::post('/schools/requests/{schoolRequest}/approve', [SchoolApprovalController::class, 'approve'])->name('schools.approve');
    Route::post('/schools/requests/{schoolRequest}/reject', [SchoolApprovalController::class, 'reject'])->name('schools.reject');
    Route::post('/schools/{school}/plan', [SchoolApprovalController::class, 'updatePlan'])->name('schools.plan');
    // طرح‌های اشتراک
    Route::get('/plans', [\App\Http\Controllers\Admin\PlanController::class, 'index'])->name('plans');
    Route::post('/plans', [\App\Http\Controllers\Admin\PlanController::class, 'store'])->name('plans.store');
    Route::put('/plans/{plan}', [\App\Http\Controllers\Admin\PlanController::class, 'update'])->name('plans.update');
    Route::post('/plans/{plan}/toggle', [\App\Http\Controllers\Admin\PlanController::class, 'toggle'])->name('plans.toggle');
    Route::delete('/plans/{plan}', [\App\Http\Controllers\Admin\PlanController::class, 'destroy'])->name('plans.destroy');
    // درگاه‌ها: پیامک و پرداخت
    // سامانه‌ی جامعِ پیامک — درگاه، دسترسیِ مدرسه‌ها، مصرف و سابقه
    Route::get('/sms', [\App\Http\Controllers\Admin\SmsAdminController::class, 'index'])->name('sms');
    Route::post('/sms/gateway', [\App\Http\Controllers\Admin\SmsAdminController::class, 'storeGateway'])->name('sms.gateway');
    Route::post('/sms/test', [\App\Http\Controllers\Admin\SmsAdminController::class, 'test'])->name('sms.test');
    Route::post('/sms/school/{school}', [\App\Http\Controllers\Admin\SmsAdminController::class, 'updateSchool'])->name('sms.school');
    Route::post('/sms/alerts', [\App\Http\Controllers\Admin\SmsAdminController::class, 'alerts'])->name('sms.alerts');
    // فهرستِ همه‌ی کاربران — ویرایشِ نام و شماره‌ی موبایلِ هر کس (حتی خودِ ادمین)
    Route::get('/users', [\App\Http\Controllers\Admin\UserDirectoryController::class, 'index'])->name('users');
    Route::put('/users/{user}', [\App\Http\Controllers\Admin\UserDirectoryController::class, 'update'])->name('users.update');
    Route::get('/integrations', [PlatformController::class, 'integrations'])->name('integrations');
    Route::put('/integrations', [PlatformController::class, 'storeIntegrations'])->name('integrations.store');
    Route::post('/integrations/test-sms', [PlatformController::class, 'testSms'])->name('integrations.test-sms');
    // ساختِ مستقیمِ مدرسه توسطِ ادمین (تریال/پرو/…)
    Route::post('/schools/create', [SchoolApprovalController::class, 'storeDirect'])->name('schools.create');
    // دروس/کتاب‌های مقاطع
    Route::get('/curriculum', [\App\Http\Controllers\Admin\CurriculumController::class, 'index'])->name('curriculum');
    Route::post('/curriculum', [\App\Http\Controllers\Admin\CurriculumController::class, 'store'])->name('curriculum.store');
    Route::post('/curriculum/sync', [\App\Http\Controllers\Admin\CurriculumController::class, 'sync'])->middleware('throttle:60,1,chsync')->name('curriculum.sync');
    Route::put('/curriculum/{curriculumBook}', [\App\Http\Controllers\Admin\CurriculumController::class, 'update'])->name('curriculum.update');
    Route::delete('/curriculum/{curriculumBook}', [\App\Http\Controllers\Admin\CurriculumController::class, 'destroy'])->name('curriculum.destroy');
    Route::post('/curriculum/{curriculumBook}/chapters', [\App\Http\Controllers\Curriculum\ChapterController::class, 'adminStore'])->name('chapters.store');
    Route::put('/chapters/{chapter}', [\App\Http\Controllers\Curriculum\ChapterController::class, 'adminUpdate'])->name('chapters.update');
    Route::delete('/chapters/{chapter}', [\App\Http\Controllers\Curriculum\ChapterController::class, 'adminDestroy'])->name('chapters.destroy');
    Route::get('/themes', [PlatformController::class, 'themes'])->name('themes');
    Route::post('/themes', [PlatformController::class, 'storeTheme'])->name('themes.store');
    Route::post('/themes/{theme}/toggle', [PlatformController::class, 'toggleTheme'])->name('themes.toggle');
    Route::post('/themes/{theme}/header', [PlatformController::class, 'uploadHeader'])->name('themes.header');
    // قالب‌های بازی (مکانیک‌ها)
    Route::get('/game-templates', [\App\Http\Controllers\Admin\GameTemplateController::class, 'index'])->name('game-templates');
    Route::post('/game-templates', [\App\Http\Controllers\Admin\GameTemplateController::class, 'store'])->name('game-templates.store');
    Route::post('/game-templates/{gameTemplate}/toggle', [\App\Http\Controllers\Admin\GameTemplateController::class, 'toggle'])->name('game-templates.toggle');
    Route::put('/game-templates/{gameTemplate}', [\App\Http\Controllers\Admin\GameTemplateController::class, 'update'])->name('game-templates.update');
    Route::delete('/game-templates/{gameTemplate}', [\App\Http\Controllers\Admin\GameTemplateController::class, 'destroy'])->name('game-templates.destroy');
    // آزمایشگاه هوشمند آزمون — پرچم‌ها و دامنه (بدون گیت؛ ادمین همیشه دسترسی دارد)
    Route::get('/smart-lab', [\App\Http\Controllers\Admin\SmartLabController::class, 'index'])->name('smart-lab');
    Route::post('/smart-lab', [\App\Http\Controllers\Admin\SmartLabController::class, 'update'])->name('smart-lab.update');
    Route::get('/reports', [PlatformController::class, 'reports'])->name('reports');
    Route::get('/visits', [\App\Http\Controllers\Admin\VisitReportController::class, 'index'])->name('visits');
    // مرکزِ هوش مصنوعی
    // سلامتِ سیستم: مایگریشن‌ها، ستون‌ها، charset، خطاهای اخیر و آزمایشِ ذخیره
    Route::get('/diagnostics', [\App\Http\Controllers\Admin\DiagnosticsController::class, 'index'])->name('diagnostics');
    Route::post('/diagnostics/migrate', [\App\Http\Controllers\Admin\DiagnosticsController::class, 'migrate'])->name('diagnostics.migrate');
    Route::post('/diagnostics/clear', [\App\Http\Controllers\Admin\DiagnosticsController::class, 'clearCaches'])->name('diagnostics.clear');
    Route::post('/diagnostics/test-save', [\App\Http\Controllers\Admin\DiagnosticsController::class, 'testSave'])->name('diagnostics.test');
    Route::get('/ai', [\App\Http\Controllers\Admin\AiCenterController::class, 'index'])->name('ai');
    // 🌙 ماهو: کارهای مجاز در کلِ سامانه، ورودِ نمایشی، صدا و خوش‌آمدِ گفتاری
    Route::get('/mahoo', [\App\Http\Controllers\MahooSettingsController::class, 'show'])->name('mahoo');
    Route::put('/mahoo', [\App\Http\Controllers\MahooSettingsController::class, 'save'])->name('mahoo.save');
    Route::post('/ai', [\App\Http\Controllers\Admin\AiCenterController::class, 'save'])->name('ai.save');
    Route::post('/ai/tts', [\App\Http\Controllers\Admin\AiCenterController::class, 'tts'])->name('ai.tts');
    Route::post('/ai/test', [\App\Http\Controllers\Admin\AiCenterController::class, 'test'])->middleware('throttle:15,1')->name('ai.test');
    Route::post('/ai/test-questions', [\App\Http\Controllers\Admin\AiCenterController::class, 'testQuestions'])->middleware('throttle:6,1')->name('ai.testq');
    Route::post('/ai/prices', [\App\Http\Controllers\Admin\AiCenterController::class, 'savePrices'])->name('ai.prices');
    Route::get('/settings', [PlatformController::class, 'settings'])->name('settings');
    Route::post('/settings', [PlatformController::class, 'storeSettings'])->name('settings.store');
    Route::post('/settings/test-image', [PlatformController::class, 'testImage'])->name('settings.test-image');
    Route::post('/settings/ui-default', [PlatformController::class, 'storeUiDefault'])->name('settings.ui-default');
});

/* ---------------- مدیر مدرسه ---------------- */
Route::middleware(['auth', 'role:school_admin'])->prefix('school')->name('school.')->group(function () {
    Route::get('/', [SchoolDashboardController::class, 'overview'])->name('overview');
    Route::post('/branding', [SchoolDashboardController::class, 'updateBranding'])->name('branding');
    Route::get('/teachers', [SchoolTeacherController::class, 'index'])->name('teachers');
    Route::post('/teachers', [SchoolTeacherController::class, 'store'])->name('teachers.store');
    Route::put('/teachers/{user}/supervise', [SchoolTeacherController::class, 'supervise'])->name('teachers.supervise');
    Route::get('/students', [SchoolDashboardController::class, 'students'])->name('students');
    Route::get('/announcements', [SchoolDashboardController::class, 'announcements'])->name('announcements');
    Route::post('/announcements', [SchoolDashboardController::class, 'storeAnnouncement'])->name('announcements.store');
    Route::put('/announcements/{announcement}', [SchoolDashboardController::class, 'updateAnnouncement'])->name('announcements.update');
    Route::delete('/announcements/{announcement}', [SchoolDashboardController::class, 'destroyAnnouncement'])->name('announcements.destroy');
    Route::post('/announcements/ai', [SchoolDashboardController::class, 'aiAnnouncement'])->name('announcements.ai');
    Route::get('/schedule', [\App\Http\Controllers\ScheduleController::class, 'manage'])->name('schedule');
    Route::post('/schedule', [\App\Http\Controllers\ScheduleController::class, 'store'])->name('schedule.store');
    Route::delete('/schedule/{scheduleEntry}', [\App\Http\Controllers\ScheduleController::class, 'destroy'])->name('schedule.destroy');
    Route::get('/schedule-overview', [\App\Http\Controllers\ScheduleController::class, 'schoolView'])->name('schedule.overview');
    Route::get('/reports', [SchoolDashboardController::class, 'reports'])->name('reports');
    Route::get('/visits', [\App\Http\Controllers\SchoolAdmin\VisitReportController::class, 'index'])->name('visits');
    Route::get('/early-warning', [\App\Http\Controllers\SchoolAdmin\EarlyWarningController::class, 'index'])->name('early.warning');
    // مدیریتِ امتیازها (XP): کدام منبع امتیاز بدهد و چقدر — فقط برای همین مدرسه
    Route::get('/xp-rules', [\App\Http\Controllers\SchoolAdmin\XpRulesController::class, 'index'])->name('xp-rules');
    Route::put('/xp-rules', [\App\Http\Controllers\SchoolAdmin\XpRulesController::class, 'update'])->name('xp-rules.update');
    Route::post('/xp-rules/reset', [\App\Http\Controllers\SchoolAdmin\XpRulesController::class, 'reset'])->name('xp-rules.reset');
    // ثبت حضور و غیاب توسط مدیر مدرسه (همه‌ی کلاس‌ها)
    Route::get('/attendance', [\App\Http\Controllers\AttendanceController::class, 'record'])->name('attendance');
    Route::post('/attendance', [\App\Http\Controllers\AttendanceController::class, 'store'])->name('attendance.store');
    Route::delete('/attendance/day', [\App\Http\Controllers\AttendanceController::class, 'destroyDay'])->name('attendance.day.destroy');
    Route::delete('/attendance/one', [\App\Http\Controllers\AttendanceController::class, 'destroyOne'])->name('attendance.one.destroy');
    Route::get('/attendance/monthly-sheet', [\App\Http\Controllers\AttendanceController::class, 'monthlySheet'])->name('attendance.monthly');
    Route::get('/attendance-report', [\App\Http\Controllers\AttendanceReportController::class, 'index'])->name('attendance.report');
    Route::get('/exam-reports', [\App\Http\Controllers\SchoolAdmin\ExamOverviewController::class, 'index'])->name('exam.reports');
    // پیامک: ارسال، اجازه‌ی معلم‌ها، رویدادها
    Route::get('/sms', [\App\Http\Controllers\SmsController::class, 'index'])->name('sms');
    Route::post('/sms/send', [\App\Http\Controllers\SmsController::class, 'send'])->name('sms.send');
    Route::post('/sms/events', [\App\Http\Controllers\SmsController::class, 'events'])->name('sms.events');
    Route::post('/sms/teacher/{user}', [\App\Http\Controllers\SmsController::class, 'teacher'])->name('sms.teacher');
    Route::post('/sms/student/{student}', [\App\Http\Controllers\SmsController::class, 'studentAccess'])->name('sms.student');
    // دسترسیِ دستیارِ هوشمند (در همان صفحه‌ی تنظیماتِ مدرسه)
    Route::post('/assistant-access', [\App\Http\Controllers\SmsController::class, 'assistant'])->name('assistant.access');
    // 🌙 ماهو: دیده‌شدن، هوش مصنوعی و کارهای مجاز برای معلم‌ها و دانش‌آموزانِ همین مدرسه
    Route::get('/mahoo', [\App\Http\Controllers\MahooSettingsController::class, 'show'])->name('mahoo');
    Route::put('/mahoo', [\App\Http\Controllers\MahooSettingsController::class, 'save'])->name('mahoo.save');
});

/* ---------------- آزمایشگاه (دانش‌آموز؛ معلم هم برای نشان‌دادن روی تخته) ---------------- */
Route::middleware(['auth', 'role:student|teacher'])->group(function () {
    Route::get('/lab/{tool?}', [\App\Http\Controllers\LabController::class, 'show'])->name('lab');
    Route::post('/lab/{tool}/challenge', [\App\Http\Controllers\LabController::class, 'challenge'])->middleware('throttle:60,1,lab-new')->name('lab.challenge');
    Route::post('/lab/{tool}/check', [\App\Http\Controllers\LabController::class, 'check'])->middleware('throttle:90,1,lab-check')->name('lab.check');
});

/* ---------------- دانش‌آموز ---------------- */
Route::middleware(['auth', 'role:student'])->group(function () {
    Route::get('/world', [ThemeController::class, 'index'])->name('world.choose');
    Route::post('/world', [ThemeController::class, 'update'])->name('world.update');

    // «تمرینِ آزادِ قدیمی» حذف شد؛ هدایت به مأموریت‌های تعریف‌شده‌ی معلم.
    Route::get('/practice/{skill?}', fn () => redirect()->route('missions'))->name('practice.start');

    // مأموریت‌های روزانه (معلم‌محور — سؤال‌ها از بانکِ سؤالِ معلم)
    Route::get('/missions', [\App\Http\Controllers\Student\MissionController::class, 'index'])->name('missions');
    Route::post('/missions/submit', [\App\Http\Controllers\Student\MissionController::class, 'submit'])->name('missions.submit');
    // ⚠️ مسیرهای «ثابت» باید پیش از مسیرهای پارامتری بیایند، وگرنه {mission}
    //    رشته‌ی «combo» را به‌جای شناسه می‌گیرد و نتیجه ۴۰۴ می‌شود.
    //    قیدِ whereNumber هم گذاشته شده تا این اشتباه دوباره ممکن نباشد.
    Route::post('/missions/combo/claim', [\App\Http\Controllers\Student\MissionController::class, 'claimCombo'])->name('missions.combo');
    // بازخوردِ همان لحظه (بررسیِ هر پاسخ + راهنما) و «مرورِ امروز»
    Route::post('/missions/check', [\App\Http\Controllers\Student\MissionController::class, 'check'])->middleware('throttle:120,1')->name('missions.check');
    Route::post('/missions/hint', [\App\Http\Controllers\Student\MissionController::class, 'hint'])->middleware('throttle:60,1')->name('missions.hint');
    Route::post('/me/a11y', [\App\Http\Controllers\Student\A11yController::class, 'update'])->name('a11y.update');
    Route::post('/speech', [\App\Http\Controllers\SpeechController::class, '__invoke'])->middleware('throttle:40,1')->name('speech');
    Route::get('/missions/review/play', [\App\Http\Controllers\Student\MissionController::class, 'reviewPlay'])->name('missions.review.play');
    // «مرورِ اشتباه‌های من» — صفحه‌ی اختصاصی (منو)
    Route::get('/review', [\App\Http\Controllers\Student\MissionController::class, 'reviewBoard'])->name('review');
    Route::get('/missions/remedial/play', [\App\Http\Controllers\Student\MissionController::class, 'remedialPlay'])->name('missions.remedial.play');
    Route::get('/missions/{mission}/play', [\App\Http\Controllers\Student\MissionController::class, 'play'])->whereNumber('mission')->name('missions.play');
    Route::post('/missions/{mission}/claim', [\App\Http\Controllers\Student\MissionController::class, 'claim'])->whereNumber('mission')->name('missions.claim');

    // کارنامه‌ی یکپارچه (خلاصه/درس‌به‌درس/نمرات کلاسی/آزمون هوشمند در یک صفحه‌ی تب‌دار)
    Route::get('/report', [\App\Http\Controllers\Student\ReportHubController::class, '__invoke'])->name('report');
    // مسیرهای قدیمی به تبِ مربوطه‌ی کارنامه هدایت می‌شوند (لینک‌های قدیمی نشکنند)
    Route::get('/progress', fn () => redirect('/report?tab=overview'))->name('progress');
    Route::get('/my-reports', fn () => redirect('/report?tab=overview'))->name('my.reports');
    Route::get('/my-grades', fn () => redirect('/report?tab=grades'))->name('my.grades');

    Route::get('/leaderboard', [LeaderboardController::class, '__invoke'])->name('leaderboard');
    Route::get('/my-rank', \App\Http\Controllers\Student\RankController::class)->name('my.rank');
    Route::get('/my-team', [\App\Http\Controllers\Student\TeamController::class, '__invoke'])->name('my.team');

    // بخشِ والدین (قفل‌شده با رمزِ والدین)
    Route::get('/family', [\App\Http\Controllers\Student\FamilyController::class, 'index'])->name('family');
    Route::post('/family/unlock', [\App\Http\Controllers\Student\FamilyController::class, 'unlock'])->name('family.unlock');
    Route::post('/family/lock', [\App\Http\Controllers\Student\FamilyController::class, 'lock'])->name('family.lock');
    // پیام‌های والدین از داخلِ پرتالِ فرزند (پشتِ رمز): همان مرکزِ پیام با box=family
    Route::get('/family/messages/search', [MessageController::class, 'search'])->middleware('throttle:60,1,msg-search')->defaults('box', 'family')->name('family.messages.search');
    Route::post('/family/messages/state', [MessageController::class, 'state'])->defaults('box', 'family')->name('family.messages.state');
    Route::post('/family/messages', [MessageController::class, 'store'])->middleware('throttle:40,1,msg-send')->defaults('box', 'family')->name('family.messages.store');
    Route::put('/family/messages/{id}', [MessageController::class, 'update'])->where('id', 'n\d+')->defaults('box', 'family')->name('family.messages.update');
    Route::delete('/family/messages/{id}', [MessageController::class, 'destroy'])->where('id', 'n\d+')->defaults('box', 'family')->name('family.messages.destroy');
    Route::post('/family/cheer', [\App\Http\Controllers\Student\FamilyController::class, 'cheer'])->middleware('throttle:20,1')->name('family.cheer');
    Route::post('/family/cheer/seen', [\App\Http\Controllers\Student\FamilyController::class, 'cheerSeen'])->name('family.cheer.seen');
    Route::post('/family/screen-time', [\App\Http\Controllers\Student\TimeUpController::class, 'family'])->name('family.screen');
    // 🌿 سلامتِ دیجیتال: «وقتِ استراحت» و بازکردن با رمزِ والدین
    Route::get('/time-up', [\App\Http\Controllers\Student\TimeUpController::class, 'show'])->name('time-up');
    Route::post('/time-up/unlock', [\App\Http\Controllers\Student\TimeUpController::class, 'unlock'])->middleware('throttle:10,1')->name('time-up.unlock');
    Route::get('/schedule', [\App\Http\Controllers\ScheduleController::class, 'studentView'])->name('schedule');
    Route::get('/my-discipline', [\App\Http\Controllers\StudentDisciplineController::class, 'index'])->name('my.discipline');
    // کارت‌های صفحه‌ی خانه: محتوای کلاس، تکالیف، فعالیت‌ها، گزارش‌ها
    Route::get('/class-content', [\App\Http\Controllers\Student\StudentHubController::class, 'content'])->name('my.content');
    Route::post('/class-content/{classContent}/progress', [\App\Http\Controllers\Student\StudentHubController::class, 'contentProgress'])->name('my.content.progress');
    Route::post('/class-content/{classContent}/done', [\App\Http\Controllers\Student\StudentHubController::class, 'homeworkDone'])->middleware('throttle:20,1')->name('my.homework.done');
    Route::get('/homework', [\App\Http\Controllers\Student\StudentHubController::class, 'homework'])->name('my.homework');
    // «🎧 املا و روخوانی»
    Route::get('/listen', [\App\Http\Controllers\AudioSubmissionController::class, 'index'])->name('listen');
    Route::get('/listen/{task}', [\App\Http\Controllers\AudioSubmissionController::class, 'show'])->name('listen.show');
    Route::post('/listen/{task}/submit', [\App\Http\Controllers\AudioSubmissionController::class, 'submit'])->middleware('throttle:20,1')->name('listen.submit');
    Route::post('/listen/{task}/played', [\App\Http\Controllers\AudioSubmissionController::class, 'played'])->middleware('throttle:120,1')->name('listen.played');
    // 🏆 مسابقه‌ی زنده
    Route::get('/live', [\App\Http\Controllers\Live\PlayController::class, 'index'])->name('live');
    Route::get('/live/{contest}', [\App\Http\Controllers\Live\PlayController::class, 'show'])->name('live.play');
    Route::get('/live/{contest}/music', [\App\Http\Controllers\Live\PlayController::class, 'music'])->name('live.music');
    Route::get('/live/{contest}/poll', [\App\Http\Controllers\Live\PlayController::class, 'poll'])->middleware('throttle:150,1')->name('live.poll');
    Route::post('/live/{contest}/answer', [\App\Http\Controllers\Live\PlayController::class, 'answer'])->middleware('throttle:60,1')->name('live.answer');
    Route::get('/worksheets/{worksheet}', [\App\Http\Controllers\Student\StudentWorksheetController::class, 'show'])->name('my.worksheet');
    Route::post('/worksheets/{worksheet}/download', [\App\Http\Controllers\Student\StudentWorksheetController::class, 'download'])->name('my.worksheet.download');
    Route::post('/worksheets/{worksheet}/submit', [\App\Http\Controllers\Student\StudentWorksheetController::class, 'submit'])->name('my.worksheet.submit');
    Route::get('/my-activities', [\App\Http\Controllers\Student\StudentHubController::class, 'activities'])->name('my.activities');

    Route::get('/exams', [ExamController::class, 'index'])->name('exams');
    Route::get('/exams/{assignment}/take', [ExamController::class, 'take'])->name('exams.take');
    Route::post('/exams/{assignment}/submit', [ExamController::class, 'submit'])->name('exams.submit');
    Route::get('/exams/{assignment}/review', [ExamController::class, 'review'])->name('exams.review');

    // بازی‌های دانش‌آموز (نسخه‌ی ساده‌ی قبلی)
    Route::get('/games', [\App\Http\Controllers\Student\GameController::class, 'index'])->name('games');
    Route::get('/games/{classActivity}/play', [\App\Http\Controllers\Student\GameController::class, 'play'])->name('games.play');
    Route::post('/games/{classActivity}/submit', [\App\Http\Controllers\Student\GameController::class, 'submit'])->name('games.submit');

    // دنیای بازی‌های آموزشی
    Route::get('/game-world', [\App\Http\Controllers\Student\EduGameWorldController::class, 'world'])->name('gameworld');
    Route::get('/game-world/{eduGame}/play', [\App\Http\Controllers\Student\EduGameWorldController::class, 'play'])->name('gameworld.play');
    Route::post('/game-world/{eduGame}/progress', [\App\Http\Controllers\Student\EduGameWorldController::class, 'progress'])->name('gameworld.progress');
    Route::post('/game-world/{eduGame}/finish', [\App\Http\Controllers\Student\EduGameWorldController::class, 'finish'])->name('gameworld.finish');

    // آزمایشگاه هوشمند — سمت دانش‌آموز (آزمایشی)
    Route::middleware('smartlab')->prefix('student/smart-exams')->name('student.smart.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Student\SmartExamController::class, 'index'])->name('index');
        Route::get('/my-performance', [\App\Http\Controllers\Student\SmartExamController::class, 'performance'])->name('performance');
        Route::get('/{smartExam}/take', [\App\Http\Controllers\Student\SmartExamController::class, 'take'])->name('take');
        Route::post('/{smartExam}/save', [\App\Http\Controllers\Student\SmartExamController::class, 'save'])->name('save');
        Route::post('/{smartExam}/submit', [\App\Http\Controllers\Student\SmartExamController::class, 'submit'])->name('submit');
        Route::get('/{smartExam}/result/{attempt}', [\App\Http\Controllers\Student\SmartExamController::class, 'result'])->name('result');
    });
});

/* ---------------- معلم ---------------- */
Route::middleware(['auth', 'role:teacher'])->prefix('teacher')->name('teacher.')->group(function () {
    Route::get('/', [TeacherDashboardController::class, 'index'])->name('dashboard');
    Route::post('/dismiss-alarm', [TeacherDashboardController::class, 'dismissAlarm'])->name('dismiss-alarm');
    // «🛡️ نظارتِ کلاس‌ها» — فقط کلاس‌هایی که مدیر به این ناظر سپرده
    Route::get('/supervise', [\App\Http\Controllers\Teacher\SuperviseController::class, 'index'])->name('supervise');
    // حضور و غیاب
    Route::get('/attendance', [\App\Http\Controllers\AttendanceController::class, 'record'])->name('attendance');
    Route::post('/attendance', [\App\Http\Controllers\AttendanceController::class, 'store'])->name('attendance.store');
    Route::delete('/attendance/day', [\App\Http\Controllers\AttendanceController::class, 'destroyDay'])->name('attendance.day.destroy');
    Route::delete('/attendance/one', [\App\Http\Controllers\AttendanceController::class, 'destroyOne'])->name('attendance.one.destroy');
    Route::get('/attendance/monthly-sheet', [\App\Http\Controllers\AttendanceController::class, 'monthlySheet'])->name('attendance.monthly');
    Route::get('/attendance-report', [\App\Http\Controllers\AttendanceReportController::class, 'index'])->name('attendance.report');
    Route::get('/class/{classroom}', [TeacherDashboardController::class, 'show'])->name('classroom');
    Route::get('/students', [TeacherDashboardController::class, 'myClass'])->name('students');
    Route::get('/birthdays', [\App\Http\Controllers\Teacher\BirthdayController::class, 'index'])->name('birthdays');
    Route::post('/birthdays/{user}', [\App\Http\Controllers\Teacher\BirthdayController::class, 'send'])->name('birthdays.send');
    Route::post('/students/{user}/team', [TeacherDashboardController::class, 'setTeam'])->name('students.team');
    // «👻 ثبت نشود» (وقتی والد به‌جای دانش‌آموز جواب می‌دهد)
    Route::post('/shadow', [\App\Http\Controllers\Teacher\ShadowController::class, 'store'])->name('shadow.store');
    Route::delete('/shadow/{mark}', [\App\Http\Controllers\Teacher\ShadowController::class, 'end'])->name('shadow.end');
    Route::post('/shadow/exam/{attempt}', [\App\Http\Controllers\Teacher\ShadowController::class, 'voidExam'])->name('shadow.exam');
    Route::post('/shadow/game/{attempt}', [\App\Http\Controllers\Teacher\ShadowController::class, 'voidGame'])->name('shadow.game');
    Route::post('/shadow/exam/{attempt}/restore', [\App\Http\Controllers\Teacher\ShadowController::class, 'restoreExam'])->name('shadow.exam.restore');
    Route::post('/shadow/game/{attempt}/restore', [\App\Http\Controllers\Teacher\ShadowController::class, 'restoreGame'])->name('shadow.game.restore');
    Route::post('/students', [\App\Http\Controllers\Teacher\StudentController::class, 'store'])->name('students.store');
    // «امتیازدهیِ گروهی» و «امتیازِ تیم‌ها» در «مرکزِ امتیاز» ادغام شدند
    Route::get('/activities', fn () => redirect('/teacher/points?tab=activities'))->name('activities');
    Route::post('/activities', [\App\Http\Controllers\Teacher\ActivityController::class, 'store'])->name('activities.store');
    Route::post('/activities/{classActivity}/award', [\App\Http\Controllers\Teacher\ActivityController::class, 'award'])->name('activities.award');
    Route::put('/activities/{classActivity}', [\App\Http\Controllers\Teacher\ActivityController::class, 'update'])->name('activities.update');
    Route::delete('/activities/{classActivity}', [\App\Http\Controllers\Teacher\ActivityController::class, 'destroy'])->name('activities.destroy');
    // مدیریت امتیازاتِ دانش‌آموز (افزودن/کسر/حذف سابقه)
    Route::get('/points', [\App\Http\Controllers\Teacher\StudentPointsController::class, 'index'])->name('points');
    Route::get('/points/print', [\App\Http\Controllers\Teacher\StudentPointsController::class, 'print'])->name('points.print');
    Route::post('/points/adjust', [\App\Http\Controllers\Teacher\StudentPointsController::class, 'adjust'])->name('points.adjust');
    Route::delete('/points/entry/{xpEntry}', [\App\Http\Controllers\Teacher\StudentPointsController::class, 'destroyEntry'])->name('points.entry.destroy');
    Route::post('/points/destroy-many', [\App\Http\Controllers\Teacher\StudentPointsController::class, 'destroyMany'])->name('points.destroyMany');
    Route::post('/points/clear', [\App\Http\Controllers\Teacher\StudentPointsController::class, 'clear'])->name('points.clear');
    // مرکزِ امتیاز: نوبت‌های امتیازدهی (یک/چند نفر، یک/چند تیم، کلِ کلاس) + ویرایش/حذف
    Route::post('/points/give', [\App\Http\Controllers\Teacher\PointBatchController::class, 'store'])->name('points.give');
    Route::put('/points/batch/{batch}', [\App\Http\Controllers\Teacher\PointBatchController::class, 'update'])->name('points.batch.update');
    Route::delete('/points/batch/{batch}', [\App\Http\Controllers\Teacher\PointBatchController::class, 'destroy'])->name('points.batch.destroy');
    Route::delete('/points/batch/{batch}/student/{student}', [\App\Http\Controllers\Teacher\PointBatchController::class, 'removeStudent'])->name('points.batch.student');
    Route::put('/points/entry/{xpEntry}', [\App\Http\Controllers\Teacher\PointBatchController::class, 'updateEntry'])->name('points.entry.update');
    Route::put('/groups/entry/{teamPoint}', [\App\Http\Controllers\Teacher\PointBatchController::class, 'updateTeamPoint'])->name('groups.entry.update');
    // بازی‌ساز (بانک بازی، انتشار، XP)
    Route::get('/games', [\App\Http\Controllers\Teacher\GameController::class, 'index'])->name('games');
    Route::post('/games/ai', [\App\Http\Controllers\Teacher\GameController::class, 'aiGenerate'])->name('games.ai');
    Route::post('/games', [\App\Http\Controllers\Teacher\GameController::class, 'store'])->name('games.store');
    Route::put('/games/{classActivity}', [\App\Http\Controllers\Teacher\GameController::class, 'update'])->name('games.update');
    Route::post('/games/{classActivity}/toggle', [\App\Http\Controllers\Teacher\GameController::class, 'toggle'])->name('games.toggle');
    Route::post('/games/{classActivity}/duplicate', [\App\Http\Controllers\Teacher\GameController::class, 'duplicate'])->name('games.duplicate');
    Route::delete('/games/{classActivity}', [\App\Http\Controllers\Teacher\GameController::class, 'destroy'])->name('games.destroy');
    // «مرورِ اشتباه‌ها»: فرستادن برای دانش‌آموز/فصل و بستن
    Route::get('/review', [\App\Http\Controllers\Teacher\RemediationController::class, 'index'])->name('review');
    Route::put('/review/plan', [\App\Http\Controllers\Teacher\RemediationController::class, 'plan'])->name('review.plan');
    Route::post('/remediations', [\App\Http\Controllers\Teacher\RemediationController::class, 'store'])->name('remediations.store');
    Route::delete('/remediations/{remediation}', [\App\Http\Controllers\Teacher\RemediationController::class, 'destroy'])->name('remediations.destroy');
    Route::get('/gradebook', [\App\Http\Controllers\Teacher\GradebookController::class, 'index'])->name('gradebook');
    Route::post('/gradebook/activities', [\App\Http\Controllers\Teacher\GradebookController::class, 'storeActivity'])->name('gradebook.activities');
    Route::post('/gradebook/columns/{gradeColumn}', [\App\Http\Controllers\Teacher\GradebookController::class, 'updateActivity'])->name('gradebook.columns.update');
    Route::post('/gradebook/columns/{gradeColumn}/grades', [\App\Http\Controllers\Teacher\GradebookController::class, 'saveGrades'])->name('gradebook.grades');
    Route::delete('/gradebook/columns/{gradeColumn}', [\App\Http\Controllers\Teacher\GradebookController::class, 'destroyColumn'])->name('gradebook.columns.destroy');
    Route::get('/discipline', [DisciplineController::class, 'index'])->name('discipline');
    Route::post('/discipline/topics', [DisciplineController::class, 'storeTopic'])->name('discipline.topics');
    Route::delete('/discipline/topics/{disciplineTopic}', [DisciplineController::class, 'destroyTopic'])->name('discipline.topics.destroy');
    Route::post('/discipline/record', [DisciplineController::class, 'record'])->name('discipline.record');
    // محتوای کلاس: جزوه/فایل، پادکست، گالری، تکلیف (بارگذاری واقعی)
    // پیامک به دانش‌آموزان و اولیا (در صورتِ اجازه‌ی مدیرِ مدرسه)
    Route::get('/sms', [\App\Http\Controllers\SmsController::class, 'index'])->name('sms');
    Route::post('/sms/send', [\App\Http\Controllers\SmsController::class, 'send'])->name('sms.send');
    // معلم برای هر دانش‌آموزِ خودش تعیین می‌کند پیامک‌های سامانه کجا برود
    Route::post('/sms/student/{student}', [\App\Http\Controllers\SmsController::class, 'studentAccess'])->name('sms.student');
    Route::get('/materials', [\App\Http\Controllers\Teacher\ClassContentController::class, 'index'])->name('materials');
    Route::post('/materials', [\App\Http\Controllers\Teacher\ClassContentController::class, 'store'])->name('materials.store');
    Route::post('/materials/{classContent}', [\App\Http\Controllers\Teacher\ClassContentController::class, 'update'])->name('materials.update');
    Route::post('/materials/{classContent}/visibility', [\App\Http\Controllers\Teacher\ClassContentController::class, 'toggleVisibility'])->name('materials.visibility');
    Route::delete('/materials/{classContent}', [\App\Http\Controllers\Teacher\ClassContentController::class, 'destroy'])->name('materials.destroy');
    // گالریِ آلبومی
    Route::post('/gallery/upload', [\App\Http\Controllers\Teacher\GalleryController::class, 'upload'])->name('gallery.upload');
    Route::post('/gallery/video', [\App\Http\Controllers\Teacher\GalleryController::class, 'uploadVideo'])->middleware('throttle:900,1')->name('gallery.video');
    Route::post('/gallery/albums/{album}', [\App\Http\Controllers\Teacher\GalleryController::class, 'update'])->name('gallery.albums.update');
    Route::post('/gallery/albums/{album}/visibility', [\App\Http\Controllers\Teacher\GalleryController::class, 'visibility'])->name('gallery.albums.visibility');
    Route::post('/gallery/albums/{album}/cover/{photo}', [\App\Http\Controllers\Teacher\GalleryController::class, 'cover'])->name('gallery.albums.cover');
    Route::post('/gallery/albums/{album}/photos/delete', [\App\Http\Controllers\Teacher\GalleryController::class, 'destroyPhotos'])->name('gallery.albums.photos.destroy');
    Route::delete('/gallery/albums/{album}', [\App\Http\Controllers\Teacher\GalleryController::class, 'destroy'])->name('gallery.albums.destroy');
    Route::post('/gallery/photos/{photo}', [\App\Http\Controllers\Teacher\GalleryController::class, 'updatePhoto'])->name('gallery.photos.update');
    // مدیریتِ امتیازِ گروه‌ها (تیم‌های تم‌دار)
    Route::get('/groups', fn (\Illuminate\Http\Request $r) => redirect('/teacher/points?tab=teams'))->name('groups');
    Route::post('/groups/adjust', [\App\Http\Controllers\Teacher\GroupPointsController::class, 'adjust'])->name('groups.adjust');
    Route::delete('/groups/entry/{teamPoint}', [\App\Http\Controllers\Teacher\GroupPointsController::class, 'destroyEntry'])->name('groups.entry.destroy');
    // تنظیماتِ مأموریت‌های روزانه
    Route::get('/missions', [\App\Http\Controllers\Teacher\MissionController::class, 'index'])->name('missions');
    Route::post('/missions', [\App\Http\Controllers\Teacher\MissionController::class, 'store'])->name('missions.store');
    Route::put('/missions/{mission}', [\App\Http\Controllers\Teacher\MissionController::class, 'update'])->whereNumber('mission')->name('missions.update');
    Route::post('/missions/{mission}/toggle', [\App\Http\Controllers\Teacher\MissionController::class, 'toggle'])->whereNumber('mission')->name('missions.toggle');
    Route::post('/missions/{mission}/duplicate', [\App\Http\Controllers\Teacher\MissionController::class, 'duplicate'])->whereNumber('mission')->name('missions.duplicate');
    Route::get('/missions/bank', [\App\Http\Controllers\Teacher\MissionController::class, 'bank'])->name('missions.bank');
    Route::post('/missions/quick-question', [\App\Http\Controllers\Teacher\MissionController::class, 'quickQuestion'])->name('missions.quick');
    Route::post('/missions/ai-questions', [\App\Http\Controllers\Teacher\MissionController::class, 'aiQuestions'])->name('missions.ai');
    Route::delete('/missions/{mission}', [\App\Http\Controllers\Teacher\MissionController::class, 'destroy'])->whereNumber('mission')->name('missions.destroy');
    Route::get('/reports', [TeacherDashboardController::class, 'reports'])->name('reports');
    Route::get('/visits', [\App\Http\Controllers\Teacher\VisitReportController::class, 'index'])->name('visits');
    Route::get('/schedule', [\App\Http\Controllers\ScheduleController::class, 'manage'])->name('schedule');
    Route::post('/schedule', [\App\Http\Controllers\ScheduleController::class, 'store'])->name('schedule.store');
    Route::delete('/schedule/{scheduleEntry}', [\App\Http\Controllers\ScheduleController::class, 'destroy'])->name('schedule.destroy');
    Route::get('/assignments/create', [AssignmentController::class, 'create'])->name('assignments.create');
    Route::post('/assignments', [AssignmentController::class, 'store'])->name('assignments.store');
    // کاربرگ‌سازِ هوشمند + بانک کاربرگ‌ها
    Route::get('/worksheets', [\App\Http\Controllers\Teacher\WorksheetController::class, 'index'])->name('worksheets');
    Route::get('/worksheets/create', [\App\Http\Controllers\Teacher\WorksheetController::class, 'create'])->name('worksheets.create');
    Route::post('/worksheets/ai', [\App\Http\Controllers\Teacher\WorksheetController::class, 'ai'])->name('worksheets.ai');
    Route::post('/worksheets/art-preview', [\App\Http\Controllers\Teacher\WorksheetController::class, 'artPreview'])->name('worksheets.art');
    Route::post('/worksheets', [\App\Http\Controllers\Teacher\WorksheetController::class, 'store'])->name('worksheets.store');
    // «🎧 املا و روخوانی»
    Route::get('/wellbeing', [\App\Http\Controllers\Teacher\WellbeingController::class, 'index'])->name('wellbeing');
    Route::post('/wellbeing/settings', [\App\Http\Controllers\Teacher\WellbeingController::class, 'settings'])->name('wellbeing.settings');
    Route::post('/wellbeing/{student}/reset', [\App\Http\Controllers\Teacher\WellbeingController::class, 'reset'])->name('wellbeing.reset');
    Route::get('/weekly-reports', [\App\Http\Controllers\Teacher\WeeklyReportController::class, 'index'])->name('weekly');
    Route::post('/weekly-reports/settings', [\App\Http\Controllers\Teacher\WeeklyReportController::class, 'settings'])->name('weekly.settings');
    Route::post('/weekly-reports/build', [\App\Http\Controllers\Teacher\WeeklyReportController::class, 'build'])->middleware('throttle:20,1')->name('weekly.build');
    Route::post('/weekly-reports/send', [\App\Http\Controllers\Teacher\WeeklyReportController::class, 'send'])->middleware('throttle:20,1')->name('weekly.send');
    Route::patch('/weekly-reports/{report}', [\App\Http\Controllers\Teacher\WeeklyReportController::class, 'update'])->name('weekly.update');
    Route::get('/live', [\App\Http\Controllers\Teacher\LiveContestController::class, 'index'])->name('live');
    Route::post('/live', [\App\Http\Controllers\Teacher\LiveContestController::class, 'store'])->name('live.store');
    Route::get('/live/import', [\App\Http\Controllers\Teacher\LiveContestController::class, 'import'])->name('live.import');
    Route::get('/live/{contest}/host', [\App\Http\Controllers\Teacher\LiveContestController::class, 'host'])->name('live.host');
    Route::post('/live-tracks', [\App\Http\Controllers\Teacher\LiveContestController::class, 'storeTrack'])->middleware('throttle:20,1')->name('live.tracks.store');
    Route::delete('/live-tracks/{track}', [\App\Http\Controllers\Teacher\LiveContestController::class, 'destroyTrack'])->name('live.tracks.destroy');
    Route::get('/live-tracks/{track}', [\App\Http\Controllers\Teacher\LiveContestController::class, 'track'])->name('live.track');
    Route::post('/live/{contest}/music', [\App\Http\Controllers\Teacher\LiveContestController::class, 'music'])->name('live.music');
    Route::get('/live/{contest}/results', [\App\Http\Controllers\Teacher\LiveContestController::class, 'results'])->name('live.results');
    Route::get('/live/{contest}/state', [\App\Http\Controllers\Teacher\LiveContestController::class, 'state'])->middleware('throttle:200,1')->name('live.state');
    Route::post('/live/{contest}/go', [\App\Http\Controllers\Teacher\LiveContestController::class, 'go'])->name('live.go');
    Route::post('/live/{contest}/shadow', [\App\Http\Controllers\Teacher\LiveContestController::class, 'shadow'])->name('live.shadow');
    Route::put('/live/{contest}', [\App\Http\Controllers\Teacher\LiveContestController::class, 'update'])->name('live.update');
    Route::delete('/live/{contest}', [\App\Http\Controllers\Teacher\LiveContestController::class, 'destroy'])->name('live.destroy');
    Route::get('/audio', [\App\Http\Controllers\Teacher\AudioTaskController::class, 'index'])->name('audio');
    Route::post('/audio', [\App\Http\Controllers\Teacher\AudioTaskController::class, 'store'])->middleware('throttle:20,1')->name('audio.store');
    Route::get('/audio/{task}', [\App\Http\Controllers\Teacher\AudioTaskController::class, 'show'])->name('audio.show');
    Route::post('/audio/{task}/publish', [\App\Http\Controllers\Teacher\AudioTaskController::class, 'publish'])->name('audio.publish');
    Route::post('/audio/{task}/audio', [\App\Http\Controllers\Teacher\AudioTaskController::class, 'replaceAudio'])->middleware('throttle:20,1')->name('audio.replace');
    Route::put('/audio/{task}', [\App\Http\Controllers\Teacher\AudioTaskController::class, 'update'])->name('audio.update');
    Route::post('/audio/{task}/schedule', [\App\Http\Controllers\Teacher\AudioTaskController::class, 'schedule'])->name('audio.schedule');
    Route::post('/audio/{task}/rebuild', [\App\Http\Controllers\Teacher\AudioTaskController::class, 'rebuild'])->middleware('throttle:10,1')->name('audio.rebuild');
    // ساختِ قدم‌به‌قدمِ صدای سیستم (صفحه پشتِ سرِ هم صدا می‌زند)
    Route::post('/audio/{task}/build', [\App\Http\Controllers\Teacher\AudioTaskController::class, 'build'])->middleware('throttle:120,1')->name('audio.build');
    Route::delete('/audio/{task}', [\App\Http\Controllers\Teacher\AudioTaskController::class, 'destroy'])->name('audio.destroy');
    Route::get('/worksheet-inbox', [\App\Http\Controllers\Teacher\WorksheetController::class, 'inbox'])->name('worksheets.inbox');
    Route::get('/worksheets/{worksheet}', [\App\Http\Controllers\Teacher\WorksheetController::class, 'show'])->name('worksheets.show');
    Route::post('/worksheets/{worksheet}/publish', [\App\Http\Controllers\Teacher\WorksheetController::class, 'publish'])->name('worksheets.publish');
    Route::post('/worksheets/{worksheet}/update', [\App\Http\Controllers\Teacher\WorksheetController::class, 'update'])->name('worksheets.update');
    Route::post('/worksheets/{worksheet}/unpublish', [\App\Http\Controllers\Teacher\WorksheetController::class, 'unpublish'])->name('worksheets.unpublish');
    Route::delete('/worksheets/{worksheet}', [\App\Http\Controllers\Teacher\WorksheetController::class, 'destroy'])->name('worksheets.destroy');
    // آزمون‌ساز (دستی + AI)
    Route::get('/exams', [\App\Http\Controllers\Teacher\ExamBuilderController::class, 'index'])->name('exams');
    Route::post('/exams/generate', [\App\Http\Controllers\Teacher\ExamBuilderController::class, 'generate'])->name('exams.generate');
    Route::post('/exams', [\App\Http\Controllers\Teacher\ExamBuilderController::class, 'store'])->name('exams.store');
    Route::put('/exams/{assignment}', [\App\Http\Controllers\Teacher\ExamBuilderController::class, 'update'])->name('exams.update');
    Route::delete('/exams/{assignment}', [\App\Http\Controllers\Teacher\ExamBuilderController::class, 'destroy'])->name('exams.destroy');
    Route::get('/exams/{assignment}/report', [\App\Http\Controllers\Teacher\ExamBuilderController::class, 'report'])->name('exams.report');
    Route::post('/exams/{assignment}/grade-descriptive', [\App\Http\Controllers\Teacher\ExamBuilderController::class, 'gradeDescriptive'])->name('exams.grade');
    Route::post('/exam-bank', [\App\Http\Controllers\Teacher\ExamBuilderController::class, 'saveToBank'])->name('exams.bank.store');
    Route::delete('/exam-bank/{examQuestion}', [\App\Http\Controllers\Teacher\ExamBuilderController::class, 'deleteFromBank'])->name('exams.bank.destroy');
    // تنظیم مرحله‌ها (سطوح پیشرفت)
    Route::get('/levels', [\App\Http\Controllers\Teacher\LevelSettingsController::class, 'edit'])->name('levels');
    Route::post('/levels', [\App\Http\Controllers\Teacher\LevelSettingsController::class, 'update'])->name('levels.update');

    // آزمایشگاه هوشمند آزمون (آزمایشی — پشتِ Feature Flag)
    Route::middleware('smartlab')->prefix('smart-exams')->name('smart.')->group(function () {
        Route::get('/', [\App\Http\Controllers\Teacher\SmartExamController::class, 'lab'])->name('lab');
        Route::get('/new', [\App\Http\Controllers\Teacher\SmartExamController::class, 'create'])->name('create');
        Route::get('/{smartExam}/report/print', [\App\Http\Controllers\Teacher\SmartExamController::class, 'reportPrint'])->name('report.print');
        Route::get('/{smartExam}/edit', [\App\Http\Controllers\Teacher\SmartExamController::class, 'edit'])->name('edit');
        Route::get('/{smartExam}/preview', [\App\Http\Controllers\Teacher\SmartExamController::class, 'preview'])->name('preview');
        Route::post('/', [\App\Http\Controllers\Teacher\SmartExamController::class, 'store'])->name('store');
        Route::put('/{smartExam}', [\App\Http\Controllers\Teacher\SmartExamController::class, 'update'])->name('update');
        Route::post('/{smartExam}/status', [\App\Http\Controllers\Teacher\SmartExamController::class, 'status'])->name('status');
        Route::delete('/{smartExam}', [\App\Http\Controllers\Teacher\SmartExamController::class, 'destroy'])->name('destroy');
        Route::get('/{smartExam}/report', [\App\Http\Controllers\Teacher\SmartExamController::class, 'report'])->name('report');
        Route::post('/attempts/{attempt}/grade', [\App\Http\Controllers\Teacher\SmartExamController::class, 'gradeAttempt'])->name('grade');
        Route::post('/{smartExam}/release', [\App\Http\Controllers\Teacher\SmartExamController::class, 'release'])->name('release');
        Route::post('/{smartExam}/build-game', [\App\Http\Controllers\Teacher\SmartExamController::class, 'buildGame'])->name('buildgame');
        Route::post('/ai/generate', [\App\Http\Controllers\Teacher\SmartExamController::class, 'aiGenerate'])->name('ai');
        Route::get('/bank/list', [\App\Http\Controllers\Teacher\SmartExamController::class, 'bank'])->name('bank');
        Route::get('/bank/pick', [\App\Http\Controllers\Teacher\SmartExamController::class, 'bankPick'])->name('bankpick');
        Route::post('/bank', [\App\Http\Controllers\Teacher\SmartExamController::class, 'bankStore'])->name('bank.store');
        Route::delete('/bank/{question}', [\App\Http\Controllers\Teacher\SmartExamController::class, 'bankDestroy'])->name('bank.destroy');
    });
    // بانکِ سؤالاتِ معلم (همیشه در دسترس؛ مستقل از آزمایشگاه هوشمند)
    Route::get('/my-bank', [\App\Http\Controllers\Teacher\MyBankController::class, 'index'])->name('mybank');
    Route::get('/starter', [\App\Http\Controllers\Teacher\StarterController::class, 'index'])->name('starter');
    Route::post('/starter/approve', [\App\Http\Controllers\Teacher\StarterController::class, 'approve'])->name('starter.approve');
    Route::get('/my-bank/list', [\App\Http\Controllers\Teacher\MyBankController::class, 'list'])->name('mybank.list');
    Route::post('/my-bank/move', [\App\Http\Controllers\Teacher\MyBankController::class, 'move'])->name('mybank.move');
    Route::put('/my-bank/{question}', [\App\Http\Controllers\Teacher\MyBankController::class, 'update'])->name('mybank.update');
    Route::delete('/my-bank/{question}', [\App\Http\Controllers\Teacher\MyBankController::class, 'destroy'])->name('mybank.destroy');
    // استودیوی ساخت بازی (دنیای بازی‌های آموزشی)
    Route::get('/studio', [\App\Http\Controllers\Teacher\EduGameController::class, 'index'])->name('studio');
    Route::get('/studio/new', [\App\Http\Controllers\Teacher\EduGameController::class, 'create'])->name('studio.create');
    // 🖼️ شکلِ سؤال (رسم، عکس، هوش مصنوعی) — آزمون‌ساز و استودیوی بازی
    Route::post('/figures/preview', [\App\Http\Controllers\Teacher\FigureController::class, 'preview'])->name('figures.preview');
    Route::post('/figures', [\App\Http\Controllers\Teacher\FigureController::class, 'store'])->name('figures.store');
    Route::post('/figures/upload', [\App\Http\Controllers\Teacher\FigureController::class, 'upload'])->name('figures.upload');
    Route::post('/figures/ai', [\App\Http\Controllers\Teacher\FigureController::class, 'ai'])->middleware('throttle:30,1')->name('figures.ai');
    Route::get('/studio/{eduGame}/report/print', [\App\Http\Controllers\Teacher\EduGameController::class, 'reportPrint'])->name('studio.report.print');
    Route::post('/studio/ai', [\App\Http\Controllers\Teacher\EduGameController::class, 'aiGenerate'])->name('studio.ai');
    Route::get('/studio/bank', [\App\Http\Controllers\Teacher\EduGameController::class, 'bankQuestions'])->name('studio.bank');
    Route::get('/studio/{eduGame}/edit', [\App\Http\Controllers\Teacher\EduGameController::class, 'show'])->name('studio.edit');
    Route::get('/studio/{eduGame}/preview', [\App\Http\Controllers\Teacher\EduGameController::class, 'preview'])->name('studio.preview');
    Route::post('/studio', [\App\Http\Controllers\Teacher\EduGameController::class, 'store'])->name('studio.store');
    Route::put('/studio/{eduGame}', [\App\Http\Controllers\Teacher\EduGameController::class, 'update'])->name('studio.update');
    Route::post('/studio/{eduGame}/status', [\App\Http\Controllers\Teacher\EduGameController::class, 'status'])->name('studio.status');
    Route::post('/studio/{eduGame}/release', [\App\Http\Controllers\Teacher\EduGameController::class, 'release'])->name('studio.release');
    Route::post('/studio/{eduGame}/duplicate', [\App\Http\Controllers\Teacher\EduGameController::class, 'duplicate'])->name('studio.duplicate');
    Route::post('/studio/{eduGame}/remedial', [\App\Http\Controllers\Teacher\EduGameController::class, 'remedial'])->name('studio.remedial');
    Route::delete('/studio/{eduGame}', [\App\Http\Controllers\Teacher\EduGameController::class, 'destroy'])->name('studio.destroy');
    Route::get('/studio/{eduGame}/report', [\App\Http\Controllers\Teacher\EduGameController::class, 'report'])->name('studio.report');
});

/* ---------------- والد ---------------- */
Route::middleware(['auth', 'role:parent'])->group(function () {
    Route::get('/parent', [\App\Http\Controllers\ParentHomeController::class, '__invoke'])->name('parent.home');
    Route::post('/parent/{child}/cheer', [\App\Http\Controllers\Student\FamilyController::class, 'cheer'])->whereNumber('child')->middleware('throttle:20,1')->name('parent.cheer');
});

/* ---------------- مشترک ---------------- */
Route::middleware('auth')->group(function () {
    // کاربرگِ پرشده: فایل از مسیرِ خودِ سایت (نه لینکِ مستقیم) + تصحیحِ معلم
    Route::get('/worksheet-files/{submission}/{which?}', [\App\Http\Controllers\WorksheetSubmissionController::class, 'file'])
        ->whereIn('which', ['file', 'marked'])->name('worksheet.file');
    // املا و روخوانی: فایل‌ها از مسیرِ سایت + تصحیح
    Route::get('/audio-files/{submission}/{which?}', [\App\Http\Controllers\AudioSubmissionController::class, 'file'])
        ->whereIn('which', ['file', 'marked'])->name('audio.file');
    Route::get('/audio-task-audio/{task}', [\App\Http\Controllers\AudioSubmissionController::class, 'taskAudio'])->name('audio.task-audio');
    Route::get('/audio-task-sentence/{task}/{i}', [\App\Http\Controllers\AudioSubmissionController::class, 'sentence'])->whereNumber('i')->name('audio.sentence');
    Route::post('/audio-submissions/{submission}/grade', [\App\Http\Controllers\AudioSubmissionController::class, 'grade'])
        ->middleware('throttle:60,1')->name('audio.grade');
    Route::post('/audio-submissions/{submission}/ungrade', [\App\Http\Controllers\AudioSubmissionController::class, 'ungrade'])
        ->middleware('throttle:60,1')->name('audio.ungrade');
    // خودِ کاربرگ (خالی): عکس/فایلِ معلم — هم از مسیرِ سایت تا 403 نگیرد
    Route::get('/worksheet-sheet/{worksheet}/{which}/{n?}', [\App\Http\Controllers\WorksheetSubmissionController::class, 'sheet'])
        ->whereIn('which', ['file', 'image'])->whereNumber('n')->name('worksheet.sheet');
    Route::post('/worksheet-submissions/{submission}/grade', [\App\Http\Controllers\WorksheetSubmissionController::class, 'grade'])
        ->middleware('throttle:60,1')->name('worksheet.grade');
    // سقفِ نرخ: هزینه‌ی کلیدِ هوش مصنوعی را از تکرارِ پرشتاب حفظ می‌کند
    // برنامه‌ی درسی (کلاس‌ها، درس‌ها و فصل‌ها) برای فرم‌های ساختِ آزمون و بازی
    Route::middleware('role:teacher|school_admin|super_admin')->prefix('curriculum')->name('curriculum.')->group(function () {
        Route::get('/context', [\App\Http\Controllers\Curriculum\ChapterController::class, 'context'])->name('context');
        Route::get('/chapters', [\App\Http\Controllers\Curriculum\ChapterController::class, 'index'])->name('chapters');
        Route::post('/chapters', [\App\Http\Controllers\Curriculum\ChapterController::class, 'storeForSchool'])->name('chapters.store');
    });
    Route::post('/assistant/chat', [\App\Http\Controllers\AssistantController::class, 'chat'])
        ->middleware('throttle:20,1,mahoo-chat')->name('assistant.chat');
    Route::get('/assistant/hello', [\App\Http\Controllers\AssistantController::class, 'hello'])
        ->middleware('throttle:30,1,mahoo-hello')->name('assistant.hello');
    Route::post('/assistant/act', [\App\Http\Controllers\AssistantController::class, 'act'])
        ->middleware('throttle:20,1,mahoo-act')->name('assistant.act');
    Route::post('/assistant/answer', [\App\Http\Controllers\AssistantController::class, 'answer'])
        ->middleware('throttle:60,1,mahoo-answer')->name('assistant.answer');
    Route::post('/assistant/voice', [\App\Http\Controllers\AssistantController::class, 'voice'])
        ->middleware('throttle:10,1,mahoo-voice')->name('assistant.voice');

    // نشانیِ قدیمیِ «پیامِ محرمانه به والدین» — لینک‌های بات، ماهو و اعلان‌های پیشین
    Route::get('/family-notes', fn (\Illuminate\Http\Request $r) => redirect()->route('messages.index', $r->only('student')))->name('family.notes');

    // خروجی‌های چاپی (A4 / PDF از طریقِ چاپِ مرورگر)
    Route::get('/print/me', fn (\Illuminate\Http\Request $r) => redirect()->route('print.student', [$r->user()->id] + $r->query()))->name('print.me');
    Route::get('/print/student/{user}', [\App\Http\Controllers\PrintController::class, 'student'])->name('print.student');
    Route::get('/print/student/{user}/card', [\App\Http\Controllers\PrintController::class, 'studentCard'])->name('print.student.card');
    Route::get('/print/class', [\App\Http\Controllers\PrintController::class, 'classroom'])->name('print.class');
    Route::get('/print/roster', [\App\Http\Controllers\PrintController::class, 'roster'])->name('print.roster');

    // «مرکزِ پیام» — همه‌ی نقش‌ها. مسیرهای ثابت پیش از پارامتری.
    Route::get('/messages', [MessageController::class, 'index'])->name('messages.index');
    Route::get('/messages/people', [MessageController::class, 'people'])->middleware('throttle:60,1,msg-people')->name('messages.people');
    Route::get('/messages/search', [MessageController::class, 'search'])->middleware('throttle:60,1,msg-search')->name('messages.search');
    Route::get('/messages/group/{batch}', [MessageController::class, 'groupShow'])->where('batch', '[0-9A-Za-z]{26}')->name('messages.group.show');
    Route::post('/messages/group', [MessageController::class, 'group'])->middleware('throttle:12,1,msg-group')->name('messages.group');
    Route::post('/messages/remind', [MessageController::class, 'remind'])->middleware('throttle:12,1,msg-remind')->name('messages.remind');
    Route::post('/messages/state', [MessageController::class, 'state'])->name('messages.state');
    Route::post('/messages', [MessageController::class, 'store'])->middleware('throttle:40,1,msg-send')->name('messages.store');
    Route::put('/messages/{id}', [MessageController::class, 'update'])->where('id', '[nm]\d+')->name('messages.update');
    Route::delete('/messages/{id}', [MessageController::class, 'destroy'])->where('id', '[nm]\d+')->name('messages.destroy');

    // کارتابل اعلان‌ها/پیام‌ها (معلم و دانش‌آموز)
    Route::get('/notices', [\App\Http\Controllers\NoticeController::class, '__invoke'])->name('notices');
    // مسیرهای ثابت پیش از مسیرِ پارامتری ثبت می‌شوند تا بلعیده نشوند
    Route::get('/notices/pulse', [\App\Http\Controllers\NoticeController::class, 'pulse'])->name('notices.pulse');
    Route::post('/notices/read-all', [\App\Http\Controllers\NoticeController::class, 'readAll'])->name('notices.read-all');
    Route::post('/notices/read/{key}', [\App\Http\Controllers\NoticeController::class, 'read'])
        ->where('key', '[A-Za-z0-9_:.\-]{1,60}')->name('notices.read');
    Route::post('/notices/{announcement}/dismiss', [\App\Http\Controllers\NoticeController::class, 'dismiss'])->name('notices.dismiss');
    Route::post('/notices/clear', [\App\Http\Controllers\NoticeController::class, 'clear'])->name('notices.clear');
    Route::post('/notices/remove', [\App\Http\Controllers\NoticeController::class, 'remove'])->name('notices.remove');

    // بانک سؤالاتِ حرفه‌ای — ادمین کل (کلِ بانک) + مدیر مدرسه (بانکِ مدرسه)
    Route::middleware('role:super_admin|school_admin')->prefix('question-bank')->name('bank.')->group(function () {
        Route::get('/', [\App\Http\Controllers\QuestionBankController::class, 'index'])->name('index');
        Route::post('/', [\App\Http\Controllers\QuestionBankController::class, 'store'])->name('store');
        Route::put('/{question}', [\App\Http\Controllers\QuestionBankController::class, 'update'])->name('update');
        Route::delete('/{question}', [\App\Http\Controllers\QuestionBankController::class, 'destroy'])->name('destroy');
        Route::post('/bulk-destroy', [\App\Http\Controllers\QuestionBankController::class, 'bulkDestroy'])->name('bulk-destroy');
        Route::post('/ai', [\App\Http\Controllers\QuestionBankController::class, 'ai'])->name('ai');
        Route::post('/share', [\App\Http\Controllers\QuestionBankController::class, 'share'])->name('share');
        Route::delete('/share/{bankShare}', [\App\Http\Controllers\QuestionBankController::class, 'unshare'])->name('unshare');
    });

    // مدیریت کاربران و کلاس‌ها (کنترل دسترسی نقش‌محور داخل کنترلر)
    Route::put('/manage/users/{user}', [\App\Http\Controllers\ManagementController::class, 'updateUser'])->name('manage.users.update');
    // POST است نه PUT: فرم عکس دارد و مرورگر multipart را با PUT نمی‌فرستد
    Route::post('/manage/students/{user}/profile', [\App\Http\Controllers\ManagementController::class, 'updateStudentProfile'])->name('manage.students.profile');
    Route::delete('/manage/users/{user}', [\App\Http\Controllers\ManagementController::class, 'destroyUser'])->name('manage.users.destroy');
    Route::put('/manage/classrooms/{classroom}', [\App\Http\Controllers\ManagementController::class, 'updateClassroom'])->name('manage.classrooms.update');
    Route::delete('/manage/classrooms/{classroom}', [\App\Http\Controllers\ManagementController::class, 'destroyClassroom'])->name('manage.classrooms.destroy');
    Route::post('/manage/users/{user}/move', [\App\Http\Controllers\ManagementController::class, 'moveStudent'])->name('manage.users.move');
    Route::post('/manage/classrooms/{classroom}/teacher', [\App\Http\Controllers\ManagementController::class, 'reassignTeacher'])->name('manage.classrooms.teacher');

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::post('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->name('profile.password');

    // تغییر اجباری رمز در اولین ورود
    Route::get('/force-password', [\App\Http\Controllers\ForcePasswordController::class, 'show'])->name('password.force');
    Route::post('/force-password', [\App\Http\Controllers\ForcePasswordController::class, 'update'])->name('password.force.update');
});

/**
 * تورِ ایمنیِ فایل‌های آپلودی.
 * اگر پوشه‌ی «storage» زیرِ ریشه‌ی وب‌سرور نباشد (چیدمانِ رایجِ cPanel)، وب‌سرور
 * فایل را پیدا نمی‌کند و درخواست به اینجا می‌رسد. در حالتِ درست هرگز اجرا نمی‌شود.
 * بدونِ auth است، چون همین حالا هم این فایل‌ها با آدرسِ مستقیم عمومی‌اند.
 */
Route::get('/storage/{path}', [\App\Http\Controllers\PublicFileController::class, '__invoke'])
    ->where('path', '.*')->name('storage.file');

require __DIR__.'/auth.php';

// 🤖 باتِ معلم: دریافتِ پیام از بله/تلگرام (بدونِ ورود؛ نشانی رازِ تصادفی دارد)
Route::post('/bot/{platform}/{secret}', \App\Http\Controllers\Bot\BotWebhookController::class)
    ->whereIn('platform', ['bale', 'telegram'])->middleware('throttle:240,1')->name('bot.webhook');

// 🤖 اتصالِ حسابِ معلم/مدیر به بات
Route::middleware(['auth', 'role:teacher|school_admin|super_admin'])->prefix('bot')->name('bot.')->group(function () {
    Route::get('/', [\App\Http\Controllers\Bot\BotSettingsController::class, 'connect'])->name('connect');
    Route::post('/code', [\App\Http\Controllers\Bot\BotSettingsController::class, 'code'])->middleware('throttle:20,1')->name('code');
    Route::post('/links/{link}', [\App\Http\Controllers\Bot\BotSettingsController::class, 'update'])->name('links.update');
    Route::delete('/links/{link}', [\App\Http\Controllers\Bot\BotSettingsController::class, 'unlink'])->name('links.destroy');
    Route::post('/school', [\App\Http\Controllers\Bot\BotSettingsController::class, 'school'])->name('school');
});
