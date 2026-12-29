<?php

namespace Tests\Feature;

use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Admin partials: breadcrumb labels/aria, the global loading state
 * (progress bar + aria-busy + "Loading…" status), and signups-chart
 * accessibility (aria summary, data table, empty state, dark-mode
 * colour hooks). Browser behaviour itself is asserted through the
 * shipped JS/CSS hooks, the same way AdminAccessibilityTest asserts
 * stylesheet rules.
 */
class AdminBreadcrumbLoadingChartTest extends TestCase
{
    use RefreshDatabase;

    private function admin(array $attributes = []): User
    {
        $admin = User::factory()->create(array_merge(['role' => 'Admin'], $attributes));
        $this->actingAs($admin);

        return $admin;
    }

    /** Render only the breadcrumb partial for a given admin path. */
    private function breadcrumbFor(string $path): string
    {
        $this->app->instance('request', Request::create($path));

        return view('admin.partials.breadcrumb')->render();
    }

    public function test_breadcrumb_labels_and_aria_on_representative_pages(): void
    {
        $this->admin();

        // Pages whose segments were missing from the label map.
        $this->get('/admin/chat-evaluation')->assertOk()
            ->assertSee('<li aria-current="page">Chat Evaluation</li>', false)
            ->assertSee('<a href="/admin">Home</a>', false);
        $this->get('/admin/ai-usage')->assertOk()
            ->assertSee('<li aria-current="page">AI Usage</li>', false);
        $this->get('/admin/health')->assertOk()
            ->assertSee('<li aria-current="page">Health</li>', false);

        // Edit page with a numeric ID: the ID is not a crumb and the
        // current page is not a link.
        $editUser = User::factory()->create();
        $html = $this->get('/admin/edit-user/' . $editUser->id)->assertOk()->getContent();
        $this->assertStringContainsString('<li aria-current="page">Edit User</li>', $html);
        $this->assertStringNotContainsString('>' . $editUser->id . '</li>', $html);
        $this->assertStringNotContainsString('<a href="/admin/edit-user/' . $editUser->id . '">', $html);
    }

    public function test_breadcrumb_handles_id_segments_and_unknown_segments(): void
    {
        // Nested record edit: intermediate link keeps the collection,
        // the ID never appears as a crumb.
        $html = $this->breadcrumbFor('/admin/schools/42/edit');
        $this->assertStringContainsString('<a href="/admin/schools">Driving Schools</a>', $html);
        $this->assertStringContainsString('<li aria-current="page">Edit</li>', $html);
        $this->assertStringNotContainsString('>42<', $html);

        // Trailing record ID gets a generic current crumb.
        $html = $this->breadcrumbFor('/admin/users/42');
        $this->assertStringContainsString('<a href="/admin/users">Users</a>', $html);
        $this->assertStringContainsString('<li aria-current="page">Details</li>', $html);

        // UUID run segment is skipped, deeper crumb link keeps the UUID.
        $uuid = '123e4567-e89b-12d3-a456-426614174000';
        $html = $this->breadcrumbFor('/admin/chat-evaluation/' . $uuid . '/status');
        $this->assertStringContainsString('<a href="/admin/chat-evaluation">Chat Evaluation</a>', $html);
        $this->assertStringContainsString('<li aria-current="page">Run Status</li>', $html);
        $this->assertStringNotContainsString('>' . $uuid . '<', $html);

        // Long hash segment (email verification link) is skipped too.
        $html = $this->breadcrumbFor('/admin/profile-settings/email/verify/7/' . str_repeat('a1', 20));
        $this->assertStringNotContainsString(str_repeat('a1', 20) . '</li>', $html);

        // Unknown segments fall back to a title-cased label, not raw slug.
        $html = $this->breadcrumbFor('/admin/some-new-tool');
        $this->assertStringContainsString('<li aria-current="page">Some New Tool</li>', $html);

        // Dynamic segment values are labelled (settings section,
        // bulk-import type, trash lists).
        $this->assertStringContainsString(
            '<li aria-current="page">Question Bank Settings</li>',
            $this->breadcrumbFor('/admin/settings/question-bank')
        );
        $this->assertStringContainsString(
            '<li aria-current="page">Questions Trash</li>',
            $this->breadcrumbFor('/admin/questions-trash')
        );
    }

    public function test_loading_markup_and_hooks_are_on_admin_pages(): void
    {
        $this->admin();

        $html = $this->get('/admin')->assertOk()->getContent();
        $this->assertStringContainsString('id="ltd-loading-bar"', $html);
        $this->assertStringContainsString('id="ltd-loading-status"', $html);
        $this->assertStringContainsString('role="status"', $html);
        $this->assertStringContainsString('js/admin-loading.js', $html);
        // The AJAX admin chat opts out of the page-loading state.
        $this->assertStringContainsString('id="adminChatForm" data-no-loading', $html);
        // Theme toggle announces itself for theme-aware widgets.
        $this->assertStringContainsString("new CustomEvent('ltd-theme-change'", $html);

        // Shipped JS hooks: aria-busy, plain-English status, spinner +
        // disabled submitter, confirm-modal hand-off, opt-outs, and
        // bfcache restore.
        $js = file_get_contents(public_path('js/admin-loading.js'));
        foreach ([
            "setAttribute('aria-busy', 'true')",
            "status.textContent = 'Loading…'",
            'ltd-loading-spinner',
            'data-no-loading',
            'data-confirm-accept',
            'pendingConfirm',
            "window.addEventListener('pageshow', stop)",
            'isDownloadPath',
        ] as $hook) {
            $this->assertStringContainsString($hook, $js, "admin-loading.js is missing: {$hook}");
        }

        // Shipped CSS hooks: silent breadcrumb separator, wrapping
        // trail, fixed (no-layout-shift) bar, reduced-motion rules.
        $css = file_get_contents(public_path('dist/css/admin-theme.css'));
        $this->assertMatchesRegularExpression('/\.ltd-breadcrumb li:not\(:last-child\)::after\s*\{[^}]*content:\s*"\/" \/ ""/', $css);
        $this->assertMatchesRegularExpression('/\.ltd-breadcrumb\s*\{[^}]*flex-wrap:\s*wrap/', $css);
        $this->assertMatchesRegularExpression('/\.ltd-loading-bar\s*\{[^}]*position:\s*fixed/', $css);
        $this->assertMatchesRegularExpression('/@media \(prefers-reduced-motion: reduce\)\s*\{[^}]*\.ltd-loading-bar/', $css);
    }

    public function test_signups_chart_has_aria_summary_data_table_and_dark_hooks(): void
    {
        $this->admin();
        // Age every pre-existing account (the seeded admin included)
        // out of the range so only the users below are counted.
        User::query()->update(['created_at' => now()->subYears(2)]);
        // Real-looking identities: factory safeEmail() addresses are
        // @example.* and analytics correctly excludes test accounts.
        User::factory()->create(['role' => 'User', 'name' => 'Bikash Rai', 'email' => 'bikash.rai@gmail.com']);
        User::factory()->create(['role' => 'User', 'name' => 'Sunita Chaudhary', 'email' => 'sunita.chaudhary@gmail.com']);
        $older = Carbon::now('Asia/Kathmandu')->startOfMonth()->subMonths(2)->addDays(2);
        User::factory()->create(['role' => 'User', 'name' => 'Deepak Bista', 'email' => 'deepak.bista@gmail.com', 'created_at' => $older->copy()->utc()]);

        $html = $this->get(route('adminAnalytics'))->assertOk()->getContent();

        // Canvas is an image with a spoken summary: total, peak
        // period/value, latest period/value.
        $this->assertMatchesRegularExpression('/<canvas id="ltdSignupsChart"[^>]*role="img"[^>]*aria-label="[^"]*"/', $html);
        $this->assertStringContainsString('3 new users in total', $html);
        $this->assertStringContainsString(
            'The busiest month was ' . Carbon::now('Asia/Kathmandu')->format('M Y') . ' with 2',
            $html
        );
        $this->assertStringContainsString('had 2. The full numbers are in the data table', $html);

        // Every label + count is in the data table, headers scoped.
        $this->assertStringContainsString('Signups data table', $html);
        $this->assertStringContainsString('<th scope="col">Month</th>', $html);
        $this->assertStringContainsString('<th scope="row">' . $older->format('M Y') . '</th>', $html);
        $this->assertMatchesRegularExpression(
            '/<th scope="row">' . preg_quote($older->format('M Y'), '/') . '<\/th>\s*<td>1<\/td>/',
            $html
        );

        // Dark-mode + reduced-motion hooks in the rendered script:
        // theme variables for ticks/grid/points, recolour on toggle,
        // animation off under prefers-reduced-motion (Chart.js v2 API).
        foreach ([
            "getPropertyValue(name)",
            "'--text-muted'",
            "'--border'",
            "'--charcoal'",
            'fontColor: colors.tick',
            'gridLines: { color: colors.grid',
            "addEventListener('ltd-theme-change'",
            'prefers-reduced-motion: reduce',
            'animation: { duration: reducedMotion.matches ? 0 : 1000 }',
            'yAxes:',
            'xAxes:',
        ] as $hook) {
            $this->assertStringContainsString($hook, $html, "analytics HTML is missing chart hook: {$hook}");
        }
    }

    public function test_signups_chart_empty_state_is_words_not_a_blank_chart(): void
    {
        // Every account (seeded admin included) older than the range:
        // zero signups.
        $this->admin(['created_at' => now()->subYears(2)]);
        User::query()->update(['created_at' => now()->subYears(2)]);

        $html = $this->get(route('adminAnalytics'))->assertOk()->getContent();
        $this->assertStringContainsString('No new users signed up in this range yet.', $html);
        $this->assertStringNotContainsString('id="ltdSignupsChart"', $html);
        // The data table still lists every period with its zero.
        $this->assertStringContainsString('Signups data table', $html);
    }
}
