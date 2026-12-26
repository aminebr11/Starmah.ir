<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * نسخه‌ی ۱۳۲: «مرکزِ پیام».
 * هر پیامِ خانواده یک طرفِ مشخص در مدرسه پیدا می‌کند (staff_id)، پیام‌ها موضوع و
 * شناسه‌ی گروهی می‌گیرند و هر کاربر سنجاق و بایگانیِ خودش را دارد. چیزی پاک نمی‌شود.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('parent_notes')) {
            $this->add('parent_notes', 'staff_id', fn (Blueprint $t) => $t->unsignedBigInteger('staff_id')->nullable()->index());
            $this->add('parent_notes', 'topic', fn (Blueprint $t) => $t->string('topic', 16)->nullable());
            $this->add('parent_notes', 'batch_id', fn (Blueprint $t) => $t->string('batch_id', 26)->nullable()->index());
            $this->add('parent_notes', 'edited_at', fn (Blueprint $t) => $t->timestamp('edited_at')->nullable());
        }
        if (Schema::hasTable('messages')) {
            $this->add('messages', 'topic', fn (Blueprint $t) => $t->string('topic', 16)->nullable());
            $this->add('messages', 'batch_id', fn (Blueprint $t) => $t->string('batch_id', 26)->nullable()->index());
        }
        if (! Schema::hasTable('conversation_states')) {
            Schema::create('conversation_states', function (Blueprint $t) {
                $t->id();
                $t->foreignId('user_id')->constrained()->cascadeOnDelete();
                $t->string('key', 40);
                $t->boolean('pinned')->default(false);
                $t->timestamp('archived_at')->nullable();
                $t->timestamps();
                $t->unique(['user_id', 'key']);
            });
        }
        if (Schema::hasTable('parent_notes')) {
            rescue(fn () => $this->fillStaff());
        }
        if (Schema::hasTable('messages')) {
            rescue(fn () => $this->fillChild());
        }
    }

    private function add(string $table, string $col, \Closure $make): void
    {
        if (! Schema::hasColumn($table, $col)) {
            Schema::table($table, $make);
        }
    }

    /** پیامِ مدرسه ← فرستنده‌اش؛ پاسخِ والد ← آخرین کسی که پیش از آن به همان خانواده نوشته. نامعلوم = خالی می‌ماند. */
    private function fillStaff(): void
    {
        DB::table('parent_notes')->where('from_parent', false)->whereNull('staff_id')->whereNotNull('sender_id')
            ->update(['staff_id' => DB::raw('sender_id')]);

        $students = DB::table('parent_notes')->where('from_parent', true)->whereNull('staff_id')->distinct()->pluck('student_id');
        foreach ($students as $sid) {
            $last = null;
            foreach (DB::table('parent_notes')->where('student_id', $sid)->orderBy('id')->get(['id', 'from_parent', 'staff_id']) as $n) {
                if (! $n->from_parent) {
                    $last = $n->staff_id ?? $last;
                } elseif ($n->staff_id === null && $last) {
                    DB::table('parent_notes')->where('id', $n->id)->update(['staff_id' => $last]);
                }
            }
        }
    }

    /** پیام‌های قدیمیِ والد ↔ معلم/مدیر به گفت‌وگوی همان فرزند وصل می‌شوند. */
    private function fillChild(): void
    {
        $kids = DB::table('parent_student')->orderBy('student_id')->get()->groupBy('parent_id')->map(fn ($g) => $g->pluck('student_id')->all());
        if ($kids->isEmpty()) {
            return;
        }
        $staff = DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->whereIn('roles.name', ['teacher', 'school_admin'])->pluck('model_id')->flip();
        foreach ([['sender_id', 'recipient_id'], ['recipient_id', 'sender_id']] as [$p, $s]) {
            $pairs = DB::table('messages')->whereNull('student_id')->whereIn($p, $kids->keys())->whereNotNull($s)->distinct()->get([$p, $s]);
            foreach ($pairs as $x) {
                if (! $staff->has($x->$s)) {
                    continue;
                }
                $mine = DB::table('classroom_student')->join('classrooms', 'classrooms.id', '=', 'classroom_student.classroom_id')
                    ->where('classrooms.teacher_id', $x->$s)->whereIn('classroom_student.student_id', $kids[$x->$p])->min('classroom_student.student_id');
                DB::table('messages')->whereNull('student_id')->where($p, $x->$p)->where($s, $x->$s)
                    ->update(['student_id' => $mine ?? $kids[$x->$p][0]]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('conversation_states');
        foreach ([['parent_notes', ['staff_id', 'topic', 'batch_id', 'edited_at']], ['messages', ['topic', 'batch_id']]] as [$table, $cols]) {
            foreach ($cols as $c) {
                if (Schema::hasColumn($table, $c)) {
                    if (in_array($c, ['staff_id', 'batch_id'], true)) {
                        Schema::table($table, fn (Blueprint $t) => $t->dropIndex([$c]));
                    }
                    Schema::table($table, fn (Blueprint $t) => $t->dropColumn($c));
                }
            }
        }
    }
};
