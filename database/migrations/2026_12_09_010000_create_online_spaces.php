<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * «کلاسِ آنلاینِ مستقل» (فضا): برای کسانی که عضوِ هیچ مدرسه‌ای نیستند.
 * درخواست → تأییدِ ادمینِ کل → لینکِ ثابتِ /c/{code}. کلاس‌هایش همان online_rooms با space_id هستند.
 * بدونِ کلیدِ خارجی تا روی هاستِ قدیمی هم ساخته شود.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('online_spaces')) {
            Schema::create('online_spaces', function (Blueprint $t) {
                $t->id();
                $t->string('code', 16)->nullable()->unique();          // لینکِ کلاس؛ پس از تأیید ساخته می‌شود
                $t->string('track', 12)->nullable()->unique();         // کدِ پیگیریِ درخواست
                $t->string('title', 150);
                $t->string('name', 100);
                $t->string('phone', 20)->index();
                $t->string('email', 150)->nullable();
                $t->string('org', 150)->nullable();
                $t->text('note')->nullable();
                $t->unsignedSmallInteger('capacity_req')->default(10);
                $t->unsignedSmallInteger('capacity')->default(10);
                $t->unsignedSmallInteger('days_req')->default(30);
                $t->date('starts_on')->nullable();
                $t->timestamp('expires_at')->nullable();
                $t->string('status', 12)->default('pending')->index(); // pending | active | disabled | rejected
                $t->unsignedBigInteger('host_id')->nullable()->index();
                $t->unsignedBigInteger('room_id')->nullable();
                $t->unsignedBigInteger('reviewed_by')->nullable();
                $t->string('admin_note', 500)->nullable();
                $t->string('ip', 45)->nullable();
                $t->timestamps();
            });
        }
        if (Schema::hasTable('online_rooms') && ! Schema::hasColumn('online_rooms', 'space_id')) {
            Schema::table('online_rooms', function (Blueprint $t) {
                $t->unsignedBigInteger('space_id')->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('online_rooms') && Schema::hasColumn('online_rooms', 'space_id')) {
            Schema::table('online_rooms', fn (Blueprint $t) => $t->dropColumn('space_id'));
        }
        Schema::dropIfExists('online_spaces');
    }
};
