<?php

namespace Tests\Feature;

use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_first_page_opens_on_an_empty_site(): void
    {
        $this->seed(RoleSeeder::class);
        $this->get('/')->assertOk();
    }
}
