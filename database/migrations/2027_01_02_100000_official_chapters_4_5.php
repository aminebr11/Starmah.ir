<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/** نسخه‌ی ۱۳۲: قرآنِ چهارم و پنجم و دو اصلاح از روی کتابِ رسمی. به فصلِ ویرایش‌شده دست نمی‌زند. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('curriculum_chapters') && Schema::hasTable('curriculum_books')) {
            rescue(fn () => (new \Database\Seeders\CurriculumChapterSeeder())->run());
        }
    }

    public function down(): void
    {
        // فصل‌ها ممکن است ویرایش یا به سؤال وصل شده باشند؛ حذفِ خودکار نمی‌کنیم.
    }
};
