<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «↩️ برگرداندنِ باطل‌شده»: آنچه با باطل‌کردن پاک شد (امتیاز، جایزه، مرور) همین‌جا نگه داشته می‌شود. */
return new class extends Migration
{
    private const TABLES = ['smart_exam_attempts', 'edu_game_attempts', 'live_contest_players'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, 'shadow_undo')) {
                Schema::table($table, fn (Blueprint $t) => $t->longText('shadow_undo')->nullable());
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'shadow_undo')) {
                Schema::table($table, fn (Blueprint $t) => $t->dropColumn('shadow_undo'));
            }
        }
    }
};
