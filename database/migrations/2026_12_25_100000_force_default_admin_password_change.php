<?php

use App\Support\Roles;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/** ادمینِ کلی که هنوز رمزِ پیش‌فرضِ نمونه («password») را دارد، در اولین بازدید باید آن را عوض کند. */
return new class extends Migration
{
    public function up(): void
    {
        rescue(function () {
            $ids = DB::table('model_has_roles')->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
                ->where('roles.name', Roles::SUPER_ADMIN)->pluck('model_has_roles.model_id');
            foreach (DB::table('users')->whereIn('id', $ids)->get(['id', 'password']) as $u) {
                if (Hash::check('password', (string) $u->password)) {
                    DB::table('users')->where('id', $u->id)->update(['must_change_password' => true]);
                }
            }
        }, null, true);
    }

    public function down(): void {}
};
