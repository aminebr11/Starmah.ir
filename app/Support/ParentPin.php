<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Hash;

/** رمزِ «بخشِ والدین»: درهم‌شده در settings.guardian.pin. رمزهای قدیمیِ خوانا کار می‌کنند و با اولین ورود درهم می‌شوند. */
class ParentPin
{
    public static function make(string $pin): string
    {
        return Hash::make(trim(FaText::digits($pin)));
    }

    public static function isSet(User $user): bool
    {
        return filled(data_get($user->settings, 'guardian.pin'));
    }

    public static function check(User $user, string $input): bool
    {
        $saved = (string) data_get($user->settings, 'guardian.pin', '');
        $input = trim(FaText::digits($input));
        if ($saved === '' || $input === '') {
            return false;
        }
        if (Hash::isHashed($saved)) {
            return Hash::check($input, $saved);
        }
        if (! hash_equals(trim(FaText::digits($saved)), $input)) {
            return false;
        }
        $settings = $user->settings;
        data_set($settings, 'guardian.pin', self::make($input));
        $user->forceFill(['settings' => $settings])->save();

        return true;
    }
}
