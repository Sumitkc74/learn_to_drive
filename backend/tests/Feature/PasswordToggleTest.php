<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PasswordToggleTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_page_loads_password_toggle_assets(): void
    {
        $this->get('/learn/login')
            ->assertOk()
            ->assertSee('css/password-toggle.css', false)
            ->assertSee('js/password-toggle.js', false);
    }

    public function test_toggle_script_and_styles_exist(): void
    {
        $this->assertFileExists(public_path('js/password-toggle.js'));
        $this->assertFileExists(public_path('css/password-toggle.css'));
        $this->assertStringContainsString(
            'input[type="password"]',
            file_get_contents(public_path('js/password-toggle.js'))
        );
    }
}
