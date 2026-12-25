<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** آزمایشگاه: ابزارِ وصل به مأموریت + شمارِ چالش‌های حل‌شده‌ی هر روز. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('missions') && ! Schema::hasColumn('missions', 'tool')) {
            Schema::table('missions', fn (Blueprint $t) => $t->string('tool', 20)->nullable());
        }
        if (! Schema::hasTable('lab_runs')) {
            Schema::create('lab_runs', function (Blueprint $t) {
                $t->id();
                $t->foreignId('student_id')->constrained('users')->cascadeOnDelete();
                $t->string('tool', 20);
                $t->date('day');
                $t->unsignedSmallInteger('solved')->default(0);
                $t->unsignedSmallInteger('tried')->default(0);
                $t->timestamps();
                $t->unique(['student_id', 'tool', 'day']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('lab_runs');
        if (Schema::hasColumn('missions', 'tool')) {
            Schema::table('missions', fn (Blueprint $t) => $t->dropColumn('tool'));
        }
    }
};
