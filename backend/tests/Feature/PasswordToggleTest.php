<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PasswordToggleTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_page_loads_password_toggle_assets(): void
    {
        $response = $this->get('/learn/login')->assertOk();
        // The learner layout inlines the toggle styles in <head>
        // (no extra stylesheet request) and cache-busts the script.
        $response->assertSee('.password-toggle{position:absolute', false);
        $this->assertMatchesRegularExpression(
            '/js\/password-toggle\.js\?v=\d+/',
            $response->getContent()
        );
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
