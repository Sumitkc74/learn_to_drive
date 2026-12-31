<?php

namespace Tests\Feature;

use Tests\TestCase;

class AdminDemoBarOverlapTest extends TestCase
{
    public function test_demo_bars_do_not_stick_over_admin_topbar_search(): void
    {
        $css = file_get_contents(public_path('dist/css/admin-theme.css'));

        // Both demo bars render above the sticky topbar; sticky bars at
        // top:0 with a higher z-index covered the search pill on scroll.
        $this->assertStringContainsString('.ltd-main > .demo-bar', $css);
        $this->assertStringContainsString('.ltd-main > .ltd-demo-banner { position: static; }', $css);
    }
    public function test_sidebar_group_badge_sits_at_right_edge(): void
    {
        $sidebar = file_get_contents(resource_path('views/admin/layout/sidebar.blade.php'));
        // Badge after the chevron = rightmost element in the toggle row.
        $this->assertLessThan(strpos($sidebar, 'ltd-nav__badge'), strpos($sidebar, 'ltd-nav__toggle-icon'));
        $css = file_get_contents(public_path('dist/css/admin-theme.css'));
        $this->assertStringContainsString(".ltd-nav__toggle .ltd-nav__badge {\n    margin-left: auto;\n}", $css);
    }
    public function test_sidebar_nav_wrapper_can_shrink_and_scroll(): void
    {
        $css = file_get_contents(public_path('dist/css/admin-theme.css'));
        $this->assertStringContainsString('.ltd-sidebar > nav { display: flex; flex-direction: column; flex: 1 1 auto; min-height: 0; }', $css);
    }
}
