<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «🔌 اتصال و قطعی‌ها» در کلاسِ آنلاین: آخرین وضعیتِ اتصالِ هر نفر (سرورِ سایت و سرورِ رسانه)
 * و رویدادهای قطع/وصل، تا پس از کلاس معلوم شود مشکل از اینترنتِ یک نفر بود یا از سرور.
 * بدونِ کلیدِ خارجی تا روی هاستِ قدیمی هم ساخته شود.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('online_participants') && ! Schema::hasColumn('online_participants', 'net')) {
            Schema::table('online_participants', function (Blueprint $t) {
                $t->string('net', 400)->nullable();   // JSON: {q, srt, srv, mrt, loss, up, rc, fl, at}
            });
        }
        if (! Schema::hasTable('online_net_events')) {
            Schema::create('online_net_events', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('room_id')->index();
                $t->unsignedBigInteger('user_id')->index();
                $t->dateTime('at')->index();
                $t->string('kind', 24);
                $t->string('detail', 200)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('online_net_events');
        if (Schema::hasTable('online_participants') && Schema::hasColumn('online_participants', 'net')) {
            Schema::table('online_participants', fn (Blueprint $t) => $t->dropColumn('net'));
        }
    }
};
