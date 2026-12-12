<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/*
 | Sprint 04 — W-200 (ADR-0029). The owner types the domain and must not land on a marketing page:
 | a guest is redirected to the MEME OS login, a signed-in user to the shell.
 */
class HomeRedirectTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_guest_is_sent_from_root_to_the_login_page(): void
    {
        $this->get('/')->assertRedirect('/login');
    }

    public function test_a_signed_in_user_is_sent_from_root_to_the_shell(): void
    {
        $this->actingAs(User::factory()->create())
            ->get('/')
            ->assertRedirect('/os');
    }

    public function test_the_starter_kit_welcome_page_is_gone(): void
    {
        $this->assertFileDoesNotExist(base_path('resources/js/pages/Welcome.vue'));
    }
}
