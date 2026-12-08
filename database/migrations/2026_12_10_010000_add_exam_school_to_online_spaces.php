<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «آزمونِ کلاسی با بانکِ سؤالات» برای کلاسِ آنلاینِ مستقل: ادمین برای هر کلاس اجازه می‌دهد
 * و تعیین می‌کند بانکِ سؤالاتِ کدام مدرسه در اختیارِ برگزارکننده باشد (خالی = بدونِ آزمون).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('online_spaces') && ! Schema::hasColumn('online_spaces', 'exam_school_id')) {
            Schema::table('online_spaces', function (Blueprint $t) {
                $t->unsignedBigInteger('exam_school_id')->nullable()->after('room_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('online_spaces') && Schema::hasColumn('online_spaces', 'exam_school_id')) {
            Schema::table('online_spaces', fn (Blueprint $t) => $t->dropColumn('exam_school_id'));
        }
    }
};
