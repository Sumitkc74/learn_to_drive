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

    public function test_toggle_uses_drawn_open_and_closed_eye_svgs(): void
    {
        $script = file_get_contents(public_path('js/password-toggle.js'));
        // Drawn open eye (outline + iris) and closed eye (slash), swapped on toggle.
        $this->assertStringContainsString('EYE_OPEN', $script);
        $this->assertStringContainsString('<circle cx="12" cy="12" r="3"/>', $script);
        $this->assertStringContainsString('EYE_CLOSED', $script);
        $this->assertStringContainsString('<path d="M4 4l16 16"/>', $script);
        $this->assertStringContainsString('stroke="currentColor"', $script);
        $this->assertStringContainsString('button.innerHTML = show ? EYE_CLOSED : EYE_OPEN', $script);
        // No emoji eye, and no line-through fake slash in either style copy.
        $this->assertStringNotContainsString('👁', $script);
        $this->assertStringNotContainsString(
            'line-through',
            file_get_contents(public_path('css/password-toggle.css'))
        );
        $this->assertStringContainsString(
            '.password-toggle svg{display:block;width:1.25rem;height:1.25rem}',
            file_get_contents(public_path('css/password-toggle.css'))
        );
    }
}
