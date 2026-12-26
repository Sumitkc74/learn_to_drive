<?php

namespace Tests\Feature;

use Tests\TestCase;

class UiSpacingAuditTest extends TestCase
{
    public function test_learner_sibling_cards_and_button_clusters_have_gaps(): void
    {
        $css = file_get_contents(public_path('css/learner.css'));

        // Stacked cards outside a grid/stack must not render connected.
        $this->assertStringContainsString('.card + .card{margin-top:20px}', $css);
        $this->assertStringContainsString('.grid>.card+.card', $css);
        // Buttons in a plain paragraph (offline pack) wrap with a gap.
        $this->assertStringContainsString('p:has(>.button){display:flex;flex-wrap:wrap;gap:12px', $css);
        // Pagination pills and settings nav were 4px apart.
        $this->assertStringContainsString('.directory-pagination>div{gap:8px}', $css);
        $this->assertStringContainsString('.settings-nav{gap:8px}', $css);
        // Hamburger bars must be visible on the light header.
        $this->assertStringContainsString('html.js .nav-toggle span{background:currentColor}', $css);
        $this->assertStringContainsString('.settings-detail:not([open])>*:not(summary){display:none!important}', $css);
    }

    public function test_admin_gap_utilities_exist_for_bootstrap4(): void
    {
        $css = file_get_contents(public_path('dist/css/admin-theme.css'));

        // AdminLTE/Bootstrap 4 has no gap-* utilities; blades use them.
        $this->assertStringContainsString('.ltd-body .gap-2 { gap: 0.5rem; }', $css);
        $this->assertStringContainsString('.ltd-body .d-flex.flex-wrap { row-gap: 0.5rem; }', $css);
        $this->assertStringContainsString('.ltd-panel + .ltd-panel { margin-top: 1.25rem; }', $css);
        $this->assertStringContainsString('.ltd-body .btn + .btn { margin-left: 0.5rem; }', $css);
        // Small screens: content padding must not squeeze the page.
        $this->assertStringContainsString('.ltd-content { padding: 1rem; }', $css);
    }

    public function test_forgot_password_submit_row_wraps(): void
    {
        $blade = file_get_contents(resource_path('views/auth/passwords/email.blade.php'));

        $this->assertStringContainsString(".submit-row {\n            display: flex;\n            flex-wrap: wrap;", $blade);
    }
}
