<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Support\FaText;
use App\Support\Roles;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

/** ساختِ ادمینِ کل (یا تعویضِ رمزش) در نصبِ تازه؛ رمز پرسیده می‌شود و جایی چاپ نمی‌شود. */
class MakeAdmin extends Command
{
    protected $signature = 'admin:create {phone : موبایلِ ادمینِ کل} {--name=مدیر پلتفرم}';

    protected $description = 'ساختِ ادمینِ کل یا تعویضِ رمزِ او';

    public function handle(): int
    {
        $phone = FaText::phone((string) $this->argument('phone'));
        if (! preg_match('/^09\d{9}$/', $phone)) {
            $this->error('شماره‌ی موبایل درست نیست.');

            return self::FAILURE;
        }
        // شماره می‌تواند مشترک باشد؛ فقط حسابِ ادمینِ کل اینجا دستکاری می‌شود
        $all = User::where('phone', $phone)->get();
        $user = $all->first(fn ($u) => $u->isSuperAdmin());
        if ($all->isNotEmpty() && ! $user) {
            $this->error('این شماره مالِ کاربرِ دیگری است.');

            return self::FAILURE;
        }
        $pass = (string) $this->secret('رمزِ تازه (دستِ‌کم ۸ نویسه)');
        if (mb_strlen($pass) < 8 || $pass === 'password' || $pass !== (string) $this->secret('تکرارِ رمز')) {
            $this->error('رمز کوتاه یا ساده است، یا با تکرارش یکی نیست.');

            return self::FAILURE;
        }
        $user ??= new User(['phone' => $phone, 'name' => $this->option('name')]);
        $user->forceFill(['password' => Hash::make($pass), 'must_change_password' => false, 'phone_verified_at' => now(), 'is_active' => true])->save();
        $user->assignRole(Roles::SUPER_ADMIN);
        $this->info('✅ ادمینِ کل آماده است.');

        return self::SUCCESS;
    }
}
