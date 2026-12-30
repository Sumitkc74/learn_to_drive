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

    public function test_admin_table_search_sidebar_and_alerts_layout_rules(): void
    {
        $css = file_get_contents(public_path('dist/css/admin-theme.css'));

        // Table search icon padding must out-specify the later
        // `.ltd-content .form-control` padding shorthand, or the
        // placeholder renders under the icon.
        $this->assertStringContainsString('.ltd-content .ltd-search-input .form-control', $css);
        // Sidebar badge must not flex (it stretched and wrapped the
        // "Review Queue" group label beside it).
        $this->assertMatchesRegularExpression('/\.ltd-nav__badge\s*\{[^}]*flex:\s*0 0 auto/', $css);
        $this->assertMatchesRegularExpression('/\.ltd-nav__toggle\s*\{[^}]*gap:\s*0\.5rem/', $css);
        $this->assertStringNotContainsString('.ltd-nav__toggle span', $css);
        // Users table: fixed layout with explicit columns; short
        // fields (ID, role "User") never wrap mid-word.
        $this->assertMatchesRegularExpression('/\.ltd-users-table\s*\{[^}]*table-layout:\s*fixed/', $css);
        $this->assertStringContainsString('.ltd-users-table__col-role', $css);
        $this->assertMatchesRegularExpression('/\.ltd-users-table__nowrap\s*\{[^}]*white-space:\s*nowrap/', $css);
        // Compact dashboard import alerts.
        $this->assertStringContainsString('.ltd-content .ltd-import-alerts', $css);

        $sidebar = file_get_contents(resource_path('views/admin/layout/sidebar.blade.php'));
        $this->assertStringContainsString('<span class="ltd-nav__label">{{ $groupLabel }}</span>', $sidebar);

        $users = file_get_contents(resource_path('views/admin/crud/users/showUser.blade.php'));
        $this->assertStringContainsString('<col class="ltd-users-table__col-id">', $users);
        $this->assertStringContainsString('<td class="ltd-users-table__nowrap">{{ $row->role }}</td>', $users);

        // Dashboard alert actions describe their destination instead
        // of a generic "Open"; clear checks collapse to a summary.
        $alerts = file_get_contents(resource_path('views/admin/dashboard-components/import-alerts.blade.php'));
        $this->assertStringNotContainsString('>Open</a>', $alerts);
        $this->assertStringContainsString("'View failed sources'", $alerts);
        $this->assertStringContainsString('$attentionRows', $alerts);
    }

    public function test_learner_plain_container_buttons_are_spaced(): void
    {
        $css = file_get_contents(public_path('css/learner.css'));

        // Round 2: buttons next to each other in a plain container
        // (article/card/form) touched, including when they wrapped.
        $this->assertMatchesRegularExpression(
            '/\.button \+ \.button, \.button \+ \.directory-pill,\s*\.directory-pill \+ \.button, \.directory-pill \+ \.directory-pill \{\s*margin-left: 10px; margin-top: 10px;/',
            $css
        );
        // Gap containers must not double-space their children.
        $this->assertStringContainsString(
            '> :is(.button, .directory-pill) + :is(.button, .directory-pill),',
            $css
        );
        $this->assertStringContainsString('p:has(> .button) > .button + .button {', $css);
        // Dialog footers and the study-chat form row had no gap.
        $this->assertStringContainsString(
            '.directory-dialog footer { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }',
            $css
        );
        $this->assertStringContainsString(
            '.study-chat-panel form > div { gap: 12px; flex-wrap: wrap; }',
            $css
        );
    }

    public function test_admin_form_wrapped_and_plain_container_buttons_are_spaced(): void
    {
        $css = file_get_contents(public_path('dist/css/admin-theme.css'));

        // Round 2: Edit link next to Archive/Delete inline forms,
        // and wrapped plain rows, still touched after round 1.
        $this->assertStringContainsString('.ltd-body .btn + form.d-inline,', $css);
        $this->assertStringContainsString('.ltd-body form.d-inline + .btn,', $css);
        $this->assertStringContainsString('.ltd-body form.d-inline + form.d-inline {', $css);
        $this->assertStringContainsString('.ltd-body .btn + .btn { margin-top: 0.5rem; }', $css);
        // Plain action containers are wrapping flex rows with a gap.
        $this->assertMatchesRegularExpression('/\.ltd-body \.ltd-actions \{\s*display: flex;\s*flex-wrap: wrap;\s*gap: 0\.5rem;/', $css);
        $this->assertMatchesRegularExpression('/\.ltd-body \.card-footer,\s*\.ltd-body \.ltd-settings-card__actions \{\s*display: flex;/', $css);
        $this->assertStringContainsString('.ltd-body .ltd-page-header > div:has(> .btn, > form.d-inline) {', $css);
        $this->assertStringContainsString('.ltd-body .modal-footer { gap: 0.5rem; }', $css);
        $this->assertStringContainsString('.ltd-body .modal-footer > * { margin: 0; }', $css);
        // Sibling margins are reset inside gap/flex containers and
        // segmented controls stay connected on purpose.
        $this->assertStringContainsString(
            '> :is(.btn, form.d-inline) + :is(.btn, form.d-inline) {',
            $css
        );
        $this->assertStringContainsString('.btn-group, .btn-toolbar,', $css);
    }

    public function test_forgot_password_submit_row_wraps(): void
    {
        $blade = file_get_contents(resource_path('views/auth/passwords/email.blade.php'));

        $this->assertStringContainsString(".submit-row {\n            display: flex;\n            flex-wrap: wrap;", $blade);
    }
}
