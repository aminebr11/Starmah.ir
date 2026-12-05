<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * آزمونِ کلاسی: اجرای زنده‌ی یک «آزمونِ هوشمند» داخلِ کلاسِ آنلاین (هم‌گام یا آزاد، با زمانِ هر سؤال).
 * نتیجه‌ها همان تلاش/پاسخ‌های آزمونِ هوشمند هستند؛ این جدول فقط برنامه‌ی زمانیِ اجرا را نگه می‌دارد.
 * بدونِ کلیدِ خارجی تا روی پایگاه‌داده‌ی قدیمیِ هاست هم ساخته شود.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('online_exams')) {
            Schema::create('online_exams', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('room_id')->index();
                $t->unsignedBigInteger('smart_exam_id')->index();
                $t->string('mode', 10)->default('sync');        // sync | free
                $t->string('status', 10)->default('running');   // running | paused | ended
                $t->unsignedBigInteger('started_ms');
                $t->unsignedBigInteger('ends_ms')->nullable();   // آزاد: پایانِ کل
                $t->unsignedBigInteger('paused_ms')->nullable(); // لحظه‌ی مکث (برای ادامه)
                $t->json('plan');                                // [{i, sec}] ترتیب و زمانِ هر سؤال
                $t->json('settings')->nullable();                // reveal, chat_off, …
                $t->boolean('xp_done')->default(false);
                $t->timestamps();
            });
        }
        if (Schema::hasTable('smart_exam_attempts') && ! Schema::hasColumn('smart_exam_attempts', 'online_exam_id')) {
            Schema::table('smart_exam_attempts', function (Blueprint $t) {
                $t->unsignedBigInteger('online_exam_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('online_exams');
        if (Schema::hasColumn('smart_exam_attempts', 'online_exam_id')) {
            Schema::table('smart_exam_attempts', function (Blueprint $t) {
                $t->dropColumn('online_exam_id');
            });
        }
    }
};
