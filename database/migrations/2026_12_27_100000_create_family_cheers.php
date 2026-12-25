<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** «آفرینِ خانواده». */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('family_cheers')) {
            return;
        }
        Schema::create('family_cheers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->nullable()->index();
            $t->foreignId('student_id')->constrained('users')->cascadeOnDelete();
            $t->string('emoji', 16);
            $t->string('text', 120);
            $t->timestamp('seen_at')->nullable();
            $t->timestamps();
            $t->index(['student_id', 'seen_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('family_cheers');
    }
};
