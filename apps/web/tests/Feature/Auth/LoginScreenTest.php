<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/*
 | Sprint 04 — F-200 (ADR-0029): the login screen belongs to the product. The one-click buttons are
 | rendered only when the server says the demo door is open — with the flag off the page is a plain form.
 */
class LoginScreenTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_login_screen_speaks_the_product_language(): void
    {
        $response = $this->get('/login');

        $response->assertOk();
        $response->assertInertia(fn (Assert $page) => $page
            ->component('auth/Login')
            ->has('demoRoles', 5)
            ->where('demoRoles.1.role', 'analyst')
        );

        $html = $response->getContent();
        $this->assertStringContainsString('MEME OS', $html);
        $this->assertStringNotContainsString('Starter Kit', $html);
        $this->assertStringNotContainsString('Laravel', $html);
    }

    public function test_the_buttons_are_absent_without_the_flag(): void
    {
        config(['memeos.demo_login' => false]);

        $this->get('/login')->assertInertia(fn (Assert $page) => $page
            ->component('auth/Login')
            ->has('demoRoles', 0)
        );
    }
}
