<?php

namespace Tests\Feature;

use App\Support\Roles;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\Concerns\BuildsSchool;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use BuildsSchool, RefreshDatabase;

    public function test_every_role_sees_and_updates_the_profile(): void
    {
        $this->seedRoles();
        $school = $this->makeSchool();
        foreach ([Roles::STUDENT, Roles::TEACHER, Roles::PARENT, Roles::SCHOOL_ADMIN] as $i => $role) {
            $u = $this->makeUser($school, $role);
            $this->actingAs($u)->get('/profile')->assertOk();
            $this->from('/profile')->post('/profile', ['name' => "نامِ تازه {$i}", 'email' => "new{$i}@example.com", 'bio' => 'معرفی'])
                ->assertSessionHasNoErrors()->assertRedirect('/profile');
            $u->refresh();
            $this->assertSame(["نامِ تازه {$i}", "new{$i}@example.com", 'معرفی'], [$u->name, $u->email, $u->settings['bio']]);
        }
    }

    public function test_password_changes_only_with_the_current_one(): void
    {
        $this->seedRoles();
        $u = $this->makeUser($this->makeSchool(), Roles::TEACHER);
        $this->actingAs($u)->from('/profile')->put('/profile/password', ['current_password' => 'wrong', 'password' => 'newpass1', 'password_confirmation' => 'newpass1'])
            ->assertSessionHasErrors('current_password');
        $this->put('/profile/password', ['current_password' => 'password', 'password' => 'newpass1', 'password_confirmation' => 'newpass1'])->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check('newpass1', $u->fresh()->password));
    }

    public function test_accounts_cannot_be_deleted_from_the_profile(): void
    {
        $this->seedRoles();
        $u = $this->makeUser($this->makeSchool(), Roles::STUDENT);
        $this->actingAs($u)->delete('/profile', ['password' => 'password'])->assertMethodNotAllowed();
        $this->assertNotNull($u->fresh());
    }
}
