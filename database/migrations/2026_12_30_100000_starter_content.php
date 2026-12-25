<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** نسخه‌ی ۱۳۰: مثالِ حل‌شده‌ی پیش از مأموریت، حالتِ «آرام» در مسابقه و فصل‌های پیشنهادیِ کتاب‌ها. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('missions') && ! Schema::hasColumn('missions', 'example')) {
            Schema::table('missions', fn (Blueprint $t) => $t->json('example')->nullable());
        }
        if (Schema::hasTable('live_contests') && ! Schema::hasColumn('live_contests', 'style')) {
            Schema::table('live_contests', fn (Blueprint $t) => $t->string('style', 12)->default('speed'));
        }
        if (Schema::hasTable('curriculum_chapters')) {
            rescue(fn () => (new \Database\Seeders\CurriculumChapterSeeder())->run());
        }
    }

    public function down(): void
    {
        // فصل‌ها ممکن است ویرایش شده باشند؛ حذفِ خودکار نمی‌کنیم.
        foreach ([['missions', 'example'], ['live_contests', 'style']] as [$table, $col]) {
            if (Schema::hasColumn($table, $col)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn($col));
            }
        }
    }
};
