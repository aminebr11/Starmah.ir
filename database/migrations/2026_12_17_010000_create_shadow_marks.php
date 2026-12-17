<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «👻 ثبت نشود»: معلم بی‌صدا دانش‌آموزی را علامت می‌زند که (مثلاً) والدش به‌جایش جواب می‌دهد.
 * صفحه‌ی دانش‌آموز عادی ادامه می‌دهد، ولی نمره، رتبه، امتیاز، جایزه و سابقه‌ی یادگیری ثبت نمی‌شود.
 *   - shadow_marks: علامتِ زمان‌دار (برای همه‌ی آزمون‌ها/بازی‌های همان معلم)
 *   - ستونِ shadow روی هر تلاش/بازیکن: علامتِ همان یک فعالیت
 * بدونِ کلیدِ خارجی تا روی هاستِ قدیمی هم ساخته شود.
 */
return new class extends Migration
{
    private const COLS = ['smart_exam_attempts', 'live_contest_players', 'edu_game_attempts'];

    public function up(): void
    {
        if (! Schema::hasTable('shadow_marks')) {
            Schema::create('shadow_marks', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('teacher_id')->index();
                $t->unsignedBigInteger('student_id')->index();
                $t->string('kinds', 10)->default('all');   // all | exams | games
                $t->dateTime('until')->nullable();
                $t->dateTime('ended_at')->nullable();
                $t->string('note', 200)->nullable();
                $t->timestamps();
            });
        }
        foreach (self::COLS as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'shadow')) {
                Schema::table($table, fn (Blueprint $t) => $t->boolean('shadow')->default(false));
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('shadow_marks');
        foreach (self::COLS as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'shadow')) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn('shadow'));
            }
        }
    }
};
