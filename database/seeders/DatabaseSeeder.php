<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            RoleSeeder::class,
            PlanSeeder::class,
            CurriculumBookSeeder::class,
            ThemeSeeder::class,
            GameTemplateSeeder::class,
            GameBoardSeeder::class,
            CurriculumSeeder::class,
        ]);

        // مدرسه و کاربرانِ نمونه رمزِ ساده و عمومی دارند؛ فقط روی کامپیوترِ توسعه ساخته می‌شوند.
        // نصبِ واقعی: php artisan admin:create 09xxxxxxxxx
        if (app()->environment('local', 'testing')) {
            $this->call(DemoSeeder::class);
        }
    }
}
