<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** شماره‌ی مشترکِ خواهر و برادر + عکسِ «انجام دادمِ» تکلیفِ ساده. */
return new class extends Migration
{
    public function up(): void
    {
        $names = array_column(Schema::getIndexes('users'), 'name');
        // اول نمایه‌ی معمولی: کلیدِ خارجیِ school_id در MySQL به یک نمایه تکیه دارد
        if (! in_array('users_school_phone_index', $names, true)) {
            Schema::table('users', fn (Blueprint $t) => $t->index(['school_id', 'phone'], 'users_school_phone_index'));
        }
        if (in_array('users_school_id_phone_unique', $names, true)) {
            Schema::table('users', fn (Blueprint $t) => $t->dropUnique('users_school_id_phone_unique'));
        }
        if (Schema::hasTable('content_views') && ! Schema::hasColumn('content_views', 'photo_path')) {
            Schema::table('content_views', fn (Blueprint $t) => $t->string('photo_path')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('content_views', 'photo_path')) {
            Schema::table('content_views', fn (Blueprint $t) => $t->dropColumn('photo_path'));
        }
        // یکتاییِ شماره عمداً برنمی‌گردد: ممکن است شماره‌ی مشترک ثبت شده باشد
    }
};
