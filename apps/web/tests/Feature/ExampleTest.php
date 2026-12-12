<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
 | Sprint 04 — W-200: the starter kit's "the welcome page answers 200" example no longer describes the
 | product. `/` is the door: a guest is redirected to the login, a signed-in user to the shell.
 */
class ExampleTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_root_sends_a_guest_to_the_login(): void
    {
        $this->get('/')->assertRedirect('/login');
    }

    public function test_the_root_sends_a_signed_in_user_to_the_shell(): void
    {
        $this->actingAs(User::factory()->create())->get('/')->assertRedirect('/os');
    }
}
