<?php

use App\Http\Controllers\Online\BookController;
use App\Http\Controllers\Online\CheckController;
use App\Http\Controllers\Online\ManageController;
use App\Http\Controllers\Online\RoomController;
use App\Http\Controllers\Online\SpaceAdminController;
use App\Http\Controllers\Online\SpaceController;
use Illuminate\Support\Facades\Route;

/*
| «🎥 کلاسِ آنلاین» — شبیهِ اسکای‌روم.
| ادمینِ کل: دسترسیِ مدرسه‌ها و سرورِ رسانه · مدیرِ مدرسه: اجازه‌ی معلم‌ها، نظارت و پایانِ کلاس
| معلم: ساخت و برگزاری · دانش‌آموز: ورود · اتاق: یک صفحه برای همه با نقشِ تعیین‌شده توسطِ سرور
*/

Route::middleware(['auth', 'role:super_admin'])->prefix('admin/online')->name('admin.')->group(function () {
    Route::get('/', [ManageController::class, 'admin'])->name('online');
    Route::put('/settings', [ManageController::class, 'adminSettings'])->name('online.settings');
    Route::post('/test-convert', [ManageController::class, 'adminTestConvert'])->name('online.test-convert');
    Route::put('/schools/{school}', [ManageController::class, 'adminSchool'])->name('online.school');
});

// 🎥 «کلاسِ آنلاینِ مستقل» (بدونِ عضویت در مدرسه): درخواست‌ها در پنلِ ادمینِ کل
Route::middleware(['auth', 'role:super_admin'])->prefix('admin/online/spaces')->name('admin.spaces')->group(function () {
    Route::get('/', [SpaceAdminController::class, 'index']);
    Route::put('/settings', [SpaceAdminController::class, 'settings'])->name('.settings');
    Route::post('/{space}/approve', [SpaceAdminController::class, 'approve'])->name('.approve');
    Route::post('/{space}/reject', [SpaceAdminController::class, 'reject'])->name('.reject');
    Route::post('/{space}/toggle', [SpaceAdminController::class, 'toggle'])->name('.toggle');
    Route::post('/{space}/extend', [SpaceAdminController::class, 'extend'])->name('.extend');
    Route::post('/{space}/capacity', [SpaceAdminController::class, 'capacity'])->name('.capacity');
    Route::post('/{space}/password', [SpaceAdminController::class, 'password'])->name('.password');
    Route::get('/{space}/report', [SpaceAdminController::class, 'report'])->name('.report');
    Route::post('/{space}/start', [SpaceAdminController::class, 'start'])->name('.start');
    Route::post('/{space}/exam', [SpaceAdminController::class, 'exam'])->name('.exam');
    Route::delete('/{space}', [SpaceAdminController::class, 'destroy'])->name('.destroy');
});

// صفحه‌ی عمومیِ درخواست و لینکِ ثابتِ هر کلاس (/c/{code}): بدونِ نیاز به عضویت
Route::get('/online-class', [SpaceController::class, 'landing'])->name('space.landing');
Route::post('/online-class', [SpaceController::class, 'store'])->middleware('throttle:30,60')->name('space.request');
Route::prefix('c/{code}')->where(['code' => '[A-Za-z0-9]{4,16}'])->name('space.')->group(function () {
    Route::get('/', [SpaceController::class, 'show'])->name('show');
    Route::get('/status', [SpaceController::class, 'status'])->middleware('throttle:60,1')->name('status');
    Route::post('/guest', [SpaceController::class, 'guest'])->middleware('throttle:20,1')->name('guest');
    Route::post('/host', [SpaceController::class, 'host'])->middleware('throttle:20,1')->name('host');
    Route::post('/leave', [SpaceController::class, 'leave'])->name('leave');
    Route::middleware('auth')->group(function () {
        Route::post('/start', [SpaceController::class, 'start'])->name('start');
        Route::get('/report', [SpaceController::class, 'report'])->name('report');
        Route::post('/password', [SpaceController::class, 'password'])->middleware('throttle:10,1')->name('password');
    });
});

Route::middleware(['auth', 'role:school_admin'])->prefix('school/online')->name('school.')->group(function () {
    Route::get('/', [ManageController::class, 'school'])->name('online');
    Route::post('/grant', [ManageController::class, 'grant'])->name('online.grant');
});

Route::middleware(['auth', 'role:teacher'])->prefix('teacher/online')->name('teacher.')->group(function () {
    Route::get('/', [ManageController::class, 'teacher'])->name('online');
    Route::post('/', [ManageController::class, 'store'])->name('online.store');
    Route::put('/{room}', [ManageController::class, 'update'])->name('online.update');
    Route::delete('/{room}', [ManageController::class, 'destroy'])->name('online.destroy');
    Route::post('/{room}/cover', [ManageController::class, 'cover'])->middleware('throttle:30,1')->name('online.cover');
});

Route::middleware(['auth', 'role:student'])->get('/online', [ManageController::class, 'student'])->name('online.list');
// 🛡️ ناظم: همه‌ی کلاس‌های آنلاینِ مدرسه
Route::middleware(['auth'])->get('/online/supervise', [ManageController::class, 'supervise'])->name('online.supervise');

// آزمایشِ اتصال روی همین دستگاه (برای همه‌ی نقش‌ها)
Route::middleware(['auth'])->group(function () {
    Route::get('/online-check', [CheckController::class, 'show'])->name('online.check');
    Route::post('/online-check/server', [CheckController::class, 'server'])->middleware('throttle:online-act')->name('online.check.server');
    // آزمایشِ کامل: تأخیر و سرعتِ این دستگاه تا سرورِ سایت
    Route::get('/online-check/ping', [CheckController::class, 'ping'])->middleware('throttle:online-ping')->name('online.check.ping');
    Route::post('/online-check/upload', [CheckController::class, 'upload'])->middleware('throttle:online-speed')->name('online.check.upload');
    Route::get('/online-check/down', [CheckController::class, 'down'])->middleware('throttle:online-speed')->name('online.check.down');
});

Route::middleware(['auth'])->prefix('online/{room}')->name('online.')->group(function () {
    Route::get('/', [RoomController::class, 'show'])->name('room');
    Route::post('/join', [RoomController::class, 'join'])->middleware('throttle:online-act')->name('join');
    Route::post('/sync', [RoomController::class, 'sync'])->middleware('throttle:online-sync')->name('sync');
    Route::post('/leave', [RoomController::class, 'leave'])->name('leave');
    Route::post('/signal', [RoomController::class, 'signal'])->middleware('throttle:online-signal')->name('signal');
    Route::post('/chat', [RoomController::class, 'chat'])->middleware('throttle:online-chat')->name('chat');
    Route::delete('/chat/{message}', [RoomController::class, 'hideMessage'])->name('chat.hide');
    Route::post('/hand', [RoomController::class, 'hand'])->middleware('throttle:online-act')->name('hand');
    Route::post('/control', [RoomController::class, 'control'])->middleware('throttle:online-act')->name('control');
    Route::get('/board', [RoomController::class, 'boardGet'])->name('board');
    Route::post('/board-op', [RoomController::class, 'boardOp'])->middleware('throttle:online-act')->name('board.op');
    Route::post('/board', [RoomController::class, 'boardSave'])->middleware('throttle:online-act')->name('board.save');
    Route::post('/convert', [RoomController::class, 'convert'])->middleware('throttle:online-act')->name('convert');
    // 📚 کتاب‌های درسیِ معلم
    Route::get('/books', [BookController::class, 'index'])->name('books');
    Route::post('/books/upload', [BookController::class, 'upload'])->middleware('throttle:online-act')->name('books.upload');
    Route::get('/books/{book}/file', [BookController::class, 'file'])->name('book.file');
    Route::post('/books/{book}/open', [BookController::class, 'open'])->middleware('throttle:online-act')->name('book.open');
    Route::post('/books/{book}/image', [BookController::class, 'image'])->middleware('throttle:online-act')->name('book.image');
    Route::delete('/books/{book}', [BookController::class, 'destroy'])->name('book.destroy');
    Route::get('/book-img/{book}/{page}', [BookController::class, 'pageImage'])->whereNumber('page')->name('book.img');
    Route::post('/asset', [RoomController::class, 'assetUpload'])->middleware('throttle:online-act')->name('asset.upload');
    Route::get('/asset/{name}', [RoomController::class, 'asset'])->name('asset');
    Route::post('/poll', [RoomController::class, 'pollCreate'])->name('poll');
    Route::post('/poll/{poll}/answer', [RoomController::class, 'pollAnswer'])->name('poll.answer');
    Route::post('/poll/{poll}/close', [RoomController::class, 'pollClose'])->name('poll.close');
    Route::delete('/poll/{poll}', [RoomController::class, 'pollDelete'])->name('poll.destroy');
    // 📝 آزمونِ کلاسی
    Route::get('/exam/sources', [RoomController::class, 'examSources'])->name('exam.sources');
    Route::get('/exam/bank', [RoomController::class, 'examBank'])->name('exam.bank');
    Route::post('/exam/ai', [RoomController::class, 'examAi'])->middleware('throttle:online-act')->name('exam.ai');
    Route::post('/exam/start', [RoomController::class, 'examStart'])->middleware('throttle:online-act')->name('exam.start');
    Route::post('/exam/answer', [RoomController::class, 'examAnswer'])->name('exam.answer');
    Route::post('/exam/control', [RoomController::class, 'examControl'])->name('exam.control');
    Route::post('/exam/save', [RoomController::class, 'examSave'])->middleware('throttle:online-act')->name('exam.save');
    Route::post('/exam/archive', [RoomController::class, 'examArchive'])->name('exam.archive');
    Route::post('/record', [RoomController::class, 'recordChunk'])->middleware('throttle:online-act')->name('record');
    Route::post('/record/finish', [RoomController::class, 'recordFinish'])->name('record.finish');
    Route::get('/recording', [RoomController::class, 'recording'])->name('recording');
    Route::get('/token', [RoomController::class, 'token'])->name('token');
    Route::get('/report', [RoomController::class, 'report'])->name('report');
    Route::get('/print', [RoomController::class, 'printReport'])->name('print');
    Route::post('/takeover', [RoomController::class, 'takeover'])->middleware('throttle:online-act')->name('takeover');
    Route::get('/activity', [RoomController::class, 'activity'])->name('activity');
    Route::post('/nudge', [RoomController::class, 'nudge'])->middleware('throttle:online-act')->name('nudge');
    Route::post('/nudge/seen', [RoomController::class, 'nudgeSeen'])->name('nudge.seen');
    Route::post('/recording-share', [ManageController::class, 'recording'])->name('recording.share');
    Route::post('/end', [ManageController::class, 'endRoom'])->name('end');
});
