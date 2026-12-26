<?php

namespace Tests\Feature\Auth;

use App\Models\SchoolRequest;
use App\Models\Theme;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\BuildsSchool;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use BuildsSchool, RefreshDatabase;

    public function test_registration_screen_can_be_rendered(): void
    {
        $this->get('/register')->assertOk();
        $this->get('/register/student')->assertOk();
        $this->get('/register/school')->assertOk();
    }

    public function test_a_child_registers_with_the_class_code(): void
    {
        $this->seedRoles();
        [, $classroom] = $this->makeClass($this->makeSchool());
        $theme = Theme::firstOrCreate(['key' => 'stars'], ['name' => 'ستاره', 'emoji' => '⭐', 'is_active' => true, 'skin' => [], 'narrative' => []]);
        $form = ['first_name' => 'سارا', 'last_name' => 'محمدی', 'phone' => '09121112233', 'parent_phone' => '09121112244',
            'password' => 'secret12', 'password_confirmation' => 'secret12', 'classroom_id' => $classroom->id, 'theme_id' => $theme->id];

        $this->post('/register/student', $form + ['join_code' => 'WRONG'])->assertSessionHasErrors('join_code');
        $this->assertGuest();

        $this->post('/register/student', $form + ['join_code' => $classroom->join_code])->assertSessionHasNoErrors()->assertRedirect();
        $student = User::where('phone', '09121112233')->firstOrFail();
        $this->assertAuthenticatedAs($student);
        $this->assertTrue($classroom->students()->whereKey($student->id)->exists());
    }

    public function test_a_school_sends_a_request(): void
    {
        $this->post('/register/school', ['school_name' => 'دبستانِ نمونه', 'manager_name' => 'مدیر نمونه', 'manager_phone' => '09121112255', 'level' => 'دبستان', 'classes_count' => 6, 'plan_key' => null])
            ->assertSessionHasNoErrors()->assertRedirect(route('register.thanks'));
        $this->assertSame('pending', SchoolRequest::firstOrFail()->fresh()->status);
    }
}
