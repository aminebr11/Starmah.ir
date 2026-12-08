<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «📊 گزارشِ فعالیت» کلاسِ آنلاین: زمانِ میکروفون/دوربین/صحبت، شمارِ دست بالا،
 * و پیامِ معلم به یک دانش‌آموز (همراه با نمره‌ی منفی). بدونِ کلیدِ خارجی تا روی هاستِ قدیمی هم ساخته شود.
 */
return new class extends Migration
{
    private array $cols = ['mic_seconds', 'cam_seconds', 'talk_seconds', 'hands', 'nudges', 'nudge'];

    public function up(): void
    {
        if (! Schema::hasTable('online_participants')) {
            return;
        }
        Schema::table('online_participants', function (Blueprint $t) {
            if (! Schema::hasColumn('online_participants', 'mic_seconds')) {
                $t->unsignedInteger('mic_seconds')->default(0);   // میکروفون روشن (با اجازه‌ی صحبت)
            }
            if (! Schema::hasColumn('online_participants', 'cam_seconds')) {
                $t->unsignedInteger('cam_seconds')->default(0);   // دوربین روشن (با اجازه)
            }
            if (! Schema::hasColumn('online_participants', 'talk_seconds')) {
                $t->unsignedInteger('talk_seconds')->default(0);  // واقعاً صحبت کرده (از صفحه‌ی معلم)
            }
            if (! Schema::hasColumn('online_participants', 'hands')) {
                $t->unsignedSmallInteger('hands')->default(0);    // چند بار دست بالا کرده
            }
            if (! Schema::hasColumn('online_participants', 'nudges')) {
                $t->unsignedSmallInteger('nudges')->default(0);   // چند پیامِ «فعالیتت کم است» گرفته
            }
            if (! Schema::hasColumn('online_participants', 'nudge')) {
                $t->string('nudge', 600)->nullable();             // آخرین پیامِ دیده‌نشده (JSON)
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('online_participants')) {
            return;
        }
        foreach ($this->cols as $c) {
            if (Schema::hasColumn('online_participants', $c)) {
                Schema::table('online_participants', fn (Blueprint $t) => $t->dropColumn($c));
            }
        }
    }
};
