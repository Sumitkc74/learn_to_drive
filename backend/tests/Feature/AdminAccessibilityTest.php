<?php

namespace Tests\Feature;

use App\Models\LearningContentImport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Structural accessibility invariants for the admin panel (WCAG 2.1 AA).
 *
 * These checks run on the server-rendered HTML of the most-used admin
 * pages: exactly one h1 in logical heading order, no duplicate ids, a skip
 * link and a breadcrumb on every page, labelled controls, scoped table
 * headers, alt text on images, and named buttons/links.
 */
class AdminAccessibilityTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): void
    {
        $admin = User::where('is_seed_admin', true)->firstOrFail();
        $this->actingAs($admin);
    }

    public static function adminPages(): array
    {
        return array_map(fn ($url) => [$url], [
            '/admin',
            '/admin/analytics',
            '/admin/questions',
            '/admin/notices',
            '/admin/learning-content',
            '/admin/government-notices',
            '/admin/schools',
            '/admin/lessons',
            '/admin/lesson-bookings',
            '/admin/users',
            '/admin/premium-payments',
            '/admin/support',
            '/admin/bulk-import',
            '/admin/media-library',
            '/admin/audit-logs',
            '/admin/settings',
            '/admin/content-readiness',
            '/admin/profile-settings',
            '/admin/search?q=test',
        ]);
    }

    #[DataProvider('adminPages')]
    public function test_admin_page_meets_structural_accessibility_invariants(string $url): void
    {
        $this->admin();

        $response = $this->get($url);
        $response->assertOk();
        $this->assertAccessibleHtml($response->getContent(), $url);
    }

    public function test_learning_content_review_page_meets_structural_accessibility_invariants(): void
    {
        $this->admin();

        $resource = LearningContentImport::create([
            'source_key' => 'test-source',
            'source_name' => 'Test Source',
            'source_url' => 'https://example.com/page',
            'asset_url' => 'https://example.com/file.pdf',
            'url_hash' => hash('sha256', 'https://example.com/file.pdf'),
            'kind' => 'question-bank-document',
            'title' => 'Test question bank',
            'fetched_at' => now(),
        ]);

        $response = $this->get(route('learningContent.show', $resource));
        $response->assertOk();
        $this->assertAccessibleHtml($response->getContent(), 'learning-content show');
    }

    public function test_admin_edit_pages_have_one_h1_and_linked_labels(): void
    {
        $this->admin();

        $editUser = User::factory()->create();
        $response = $this->get('/admin/edit-user/' . $editUser->id);
        $response->assertOk();
        $this->assertAccessibleHtml($response->getContent(), 'edit-user');
    }

    public function test_sidebar_brand_link_has_explicit_focus_visible_rule(): void
    {
        // Static stylesheet assertion only: it proves the rule exists in
        // the shipped CSS, not that a browser renders it. The global
        // .ltd-body :focus-visible rule should already cover the logo
        // link, but a live check found no visible outline on it, so the
        // brand gets its own explicit rule.
        $css = file_get_contents(public_path('dist/css/admin-theme.css'));
        $this->assertNotFalse($css, 'admin-theme.css could not be read');

        $this->assertMatchesRegularExpression(
            '/\.ltd-sidebar__brand:focus-visible\s*\{[^}]*outline\s*:/',
            $css,
            'admin-theme.css must give the sidebar logo link an explicit :focus-visible outline'
        );

        // The sidebar clips overflow and the brand sits flush against its
        // edges, so only the outline's bottom edge renders live. The inset
        // shadow is the ring that always renders, in both themes.
        $this->assertMatchesRegularExpression(
            '/\.ltd-sidebar__brand:focus-visible\s*\{[^}]*box-shadow\s*:\s*inset 0 0 0 3px var\(--yellow\)/',
            $css,
            'admin-theme.css must give the sidebar logo link an inset focus ring'
        );

        $this->assertMatchesRegularExpression(
            '/\.ltd-body\.ltd-theme-dark\s+\.ltd-sidebar__brand:focus-visible\s*\{[^}]*box-shadow\s*:\s*inset 0 0 0 3px #ffde17/',
            $css,
            'admin-theme.css must give the sidebar logo link an inset focus ring in the dark theme'
        );
    }

    public function test_dark_theme_form_card_intro_stays_readable(): void
    {
        // Regression: in the dark theme --charcoal-deep flips to
        // near-white, so the add-form intro gradient (built from
        // --charcoal-deep / --charcoal) turned near-white under its
        // hardcoded white text, and every yellow surface paired with
        // var(--charcoal-deep) rendered a near-white glyph on yellow
        // (~1.2:1). A live dark-theme check caught the intro on the
        // Add Question page; the shared form-card component is used by
        // every admin add-form, so all of them were affected.
        $css = file_get_contents(public_path('dist/css/admin-theme.css'));
        $this->assertNotFalse($css, 'admin-theme.css could not be read');

        // The intro keeps its dark gradient in the dark theme, using
        // fixed dark colors instead of the flipped variables.
        $this->assertMatchesRegularExpression(
            '/\.ltd-body\.ltd-theme-dark\s+\.ltd-form-card__intro\s*\{[^}]*background\s*:\s*linear-gradient\(135deg,\s*#2a2a2a,\s*#3b3b3b\)/',
            $css,
            'admin-theme.css must keep the add-form intro gradient dark in the dark theme'
        );

        // Every yellow surface that pairs with var(--charcoal-deep)
        // gets its dark glyph/text color back in the dark theme.
        foreach ([
            '\.ltd-topbar__theme-toggle:hover',
            '\.ltd-topbar__logout:hover',
            '\.ltd-stat-card__icon',
            '\.ltd-filter-panel__summary-meta strong',
            '\.ltd-creator__avatar',
            '\.ltd-form-card__intro i',
            '\.ltd-management-card__icon',
            '\.ltd-settings-card__heading > i',
            '\.ltd-quick-action:hover',
        ] as $selector) {
            $this->assertMatchesRegularExpression(
                '/\.ltd-body\.ltd-theme-dark\s+' . $selector . '[^{]*\{[^}]*color\s*:\s*#2a2a2a/',
                $css,
                "admin-theme.css must restore the dark glyph color for {$selector} in the dark theme"
            );
        }

        // The fixed colors themselves pass WCAG 2.1 AA: white intro
        // text on each gradient stop, the 72%-white subtitle blended
        // over the darkest stop (#c3c3c3), and the dark glyph on yellow.
        $this->assertGreaterThanOrEqual(4.5, self::contrastRatio('#ffffff', '#2a2a2a'));
        $this->assertGreaterThanOrEqual(4.5, self::contrastRatio('#ffffff', '#3b3b3b'));
        $this->assertGreaterThanOrEqual(4.5, self::contrastRatio('#c3c3c3', '#2a2a2a'));
        $this->assertGreaterThanOrEqual(4.5, self::contrastRatio('#2a2a2a', '#ffde17'));
    }


    public function test_landmarks_skip_link_first_and_no_duplicate_search(): void
    {
        $this->admin();

        $html = $this->get('/admin/users')->assertOk()->getContent();
        // Skip link is the first focusable element in the body.
        $this->assertLessThan(
            strpos($html, 'ltd-sidebar__brand'),
            strpos($html, 'ltd-skip-link'),
            'skip link must come before the sidebar in tab order'
        );
        foreach ([
            'role="banner"', 'role="contentinfo"',
            'aria-label="Admin sidebar"', 'aria-label="Admin sections"',
            'aria-label="Breadcrumb"', 'aria-label="Admin content"',
            // Table search is distinct from the global topbar search.
            'Search this list', 'aria-label="Search all sections"',
        ] as $needle) {
            $this->assertStringContainsString($needle, $html);
        }

        // The search page has exactly one search landmark (its own
        // form); the topbar duplicate is hidden there.
        $search = $this->get('/admin/search?q=test')->assertOk()->getContent();
        $this->assertSame(1, substr_count($search, 'role="search"'));
        $this->assertStringNotContainsString('ltd-topbar__search', $search);
    }

    public function test_users_actions_are_named_per_user_and_cells_wrap(): void
    {
        $this->admin();
        $user = User::factory()->create([
            'name' => 'A Very Long Named Learner',
            'email' => 'a.very.long.email.address.for.overflow@example.com',
        ]);

        $html = $this->get('/admin/users?search=' . urlencode($user->email))->assertOk()->getContent();
        foreach (['View A Very Long Named Learner', 'Edit A Very Long Named Learner', 'Delete A Very Long Named Learner'] as $label) {
            $this->assertStringContainsString('aria-label="' . $label . '"', $html);
        }
        $this->assertStringContainsString('ltd-users-table__wrap', $html);
        $this->assertStringContainsString('<caption class="ltd-visually-hidden">', $html);

        $css = file_get_contents(public_path('dist/css/admin-theme.css'));
        $this->assertMatchesRegularExpression('/\.ltd-users-table__wrap\s*\{[^}]*overflow-wrap:\s*anywhere/', $css);
        $this->assertMatchesRegularExpression('/\.ltd-body \.table-responsive\s*\{[^}]*overflow-x:\s*auto/', $css);
        // Live visual fixes: fixed 40px avatar, one-line action group,
        // and scroll clearance so the fixed AI Assistant toggle never
        // covers the last row.
        $this->assertStringContainsString('ltd-users-table__avatar', $html);
        $this->assertStringContainsString('ltd-users-table__action-group', $html);
        $this->assertMatchesRegularExpression('/\.ltd-users-table__avatar\s*\{[^}]*width:\s*40px[^}]*height:\s*40px/', $css);
        $this->assertMatchesRegularExpression('/\.ltd-users-table__action-group\s*\{[^}]*flex-wrap:\s*nowrap/', $css);
        $this->assertMatchesRegularExpression('/body:has\(\.admin-chat\) \.ltd-content\s*\{[^}]*padding-bottom:/', $css);
        // Sticky action column: the users table opts in and the last
        // column pins to the right of the scroll region, themed with
        // the surface variables so dark mode stays readable.
        $this->assertStringContainsString('ltd-table-sticky-actions', $html);
        $this->assertMatchesRegularExpression('/\.ltd-table-sticky-actions tbody td:last-child\s*\{[^}]*position:\s*sticky[^}]*right:\s*0/s', $css);
        $this->assertMatchesRegularExpression('/\.ltd-table-sticky-actions tbody td:last-child\s*\{[^}]*background:\s*var\(--surface\)/s', $css);
        $this->assertMatchesRegularExpression('/\.ltd-table-sticky-actions thead th:last-child\s*\{[^}]*z-index:\s*3/s', $css);
        // Card theming must target .ltd-content (the layout main), not
        // the never-present .content: the dead selector left Bootstrap
        // white cards under dark-theme near-white text (white-on-white
        // reviewer demo card).
        $this->assertMatchesRegularExpression('/\.ltd-body \.ltd-content \.card,/', $css);
        $this->assertDoesNotMatchRegularExpression('/\.ltd-body \.content \.card/', $css);
    }

    public function test_every_admin_table_scrolls_inside_its_own_region(): void
    {
        // A wide/long table must scroll inside its container on both
        // axes, never widen or lengthen the page. Scan every admin
        // template: each <table> must sit directly inside a labelled,
        // keyboard-focusable .table-responsive region.
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(resource_path('views/admin'))
        );
        $tables = 0;
        $wrapped = 0;
        foreach ($files as $file) {
            if (!$file->isFile() || !str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $blade = file_get_contents($file->getPathname());
            $count = preg_match_all('/<table\b/', $blade);
            if ($count === 0) {
                continue;
            }
            $tables += $count;
            $inRegion = preg_match_all(
                '/<div class="table-responsive[^"]*" tabindex="0" role="region" aria-label="[^"]+">\s*<table\b/',
                $blade
            );
            $wrapped += $inRegion;
            $this->assertSame(
                $count,
                $inRegion,
                $file->getFilename() . ' has a table outside a labelled scrollable region'
            );
        }
        // Guard against the scan silently matching nothing.
        $this->assertGreaterThanOrEqual(48, $tables);
        $this->assertSame($tables, $wrapped);

        // The region caps its height, scrolls both ways, keeps the
        // header visible, and flex/grid ancestors cannot be forced
        // wider than the page by table content.
        $css = file_get_contents(public_path('dist/css/admin-theme.css'));
        $this->assertMatchesRegularExpression(
            '/\.ltd-body \.table-responsive\s*\{[^}]*max-height:[^}]*overflow-x:\s*auto[^}]*overflow-y:\s*auto/s',
            $css
        );
        $this->assertMatchesRegularExpression(
            '/\.table-responsive \.table thead th\s*\{[^}]*position:\s*sticky[^}]*top:\s*0/s',
            $css
        );
        $this->assertMatchesRegularExpression('/body\.ltd-body\s*\{[^}]*overflow-x:\s*clip/', $css);
        $this->assertMatchesRegularExpression(
            '/\.ltd-content \.row > \*[^}]*min-width:\s*0/s',
            $css
        );

        // Rendered spot-checks, including a page whose tables used to
        // be bare (AI usage).
        $this->admin();
        foreach ([
            '/admin/users' => 'aria-label="Users table"',
            '/admin/ai-usage' => 'aria-label="Recent AI calls table"',
            '/admin/health' => 'aria-label="Recent errors table"',
        ] as $url => $needle) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString(
                'class="table-responsive" tabindex="0" role="region" ' . $needle,
                $html,
                "$url missing its scrollable table region"
            );
        }
    }

    public function test_admin_spacing_and_type_are_consistent(): void
    {
        // One spacing/type rhythm across admin pages: shared tokens,
        // a single heading scale (bare h1/h2 no longer fall back to
        // Bootstrap's 2.5rem/2rem beside 1rem panel titles), one gap
        // between blocks/tables/buttons, and no per-page inline
        // gap/font-size styles drifting from it.
        $css = file_get_contents(public_path('dist/css/admin-theme.css'));
        foreach ([
            '/--ltd-gap:\s*0\.65rem/',
            '/--ltd-space:\s*1rem/',
            '/body\.ltd-body\s*\{[^}]*font-family:\s*var\(--ltd-font\)[^}]*line-height:\s*1\.55/s',
            '/\.ltd-content h1\s*\{[^}]*font-size:\s*1\.7rem[^}]*font-weight:\s*800/s',
            '/\.ltd-content h2:not\(\.ltd-panel__title\)[^{]*\{[^}]*font-size:\s*1\.25rem/s',
            '/\.ltd-panel__title\s*\{[^}]*font-size:\s*1rem/s',
            '/\.ltd-content p\s*\{[^}]*margin:\s*0 0 var\(--ltd-space\)/s',
            '/\.ltd-content \.table-responsive\s*\{[^}]*margin-bottom:\s*var\(--ltd-space\)/s',
            '/\.ltd-content \.btn\s*\{[^}]*font-size:\s*0\.9rem[^}]*padding:\s*0\.5rem 1rem[^}]*border-radius:\s*8px/s',
            '/\.ltd-content \.btn-sm\s*\{[^}]*font-size:\s*0\.82rem/s',
            '/\.ltd-gap\s*\{[^}]*gap:\s*var\(--ltd-gap\)/s',
        ] as $pattern) {
            $this->assertMatchesRegularExpression($pattern, $css);
        }

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(resource_path('views/admin'))
        );
        foreach ($files as $file) {
            if (!$file->isFile() || !str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $blade = file_get_contents($file->getPathname());
            $this->assertDoesNotMatchRegularExpression(
                '/style="[^"]*(gap:|font-size)/',
                $blade,
                $file->getFilename() . ' has an inline gap/font-size style; use the shared .ltd-gap*/.ltd-value* classes'
            );
        }
    }

    public function test_repeated_row_actions_are_named_per_record(): void
    {
        // Every list page repeats the same visible action text per row
        // (Edit / Delete / Approve / ...). Without a per-record
        // aria-label a screen-reader link/button list is dozens of
        // identical names. Scan every admin template: any anchor or
        // button whose visible text is one of those repeated actions
        // must carry an aria-label naming its record.
        $repeated = [
            'Edit', 'Delete', 'View', 'Preview', 'PDF', 'Watch', 'Archive',
            'Restore as draft', 'Restore', 'Delete permanently',
            'Import as Draft', 'Reject', 'Approve', 'Refund', 'Download',
            'Verify again', 'Manage school', 'Cancel lesson',
            'Edit Question', 'Verify Answer', 'Edit Content', 'Open File',
            'Review', 'View review', 'Retry Unfinished Page',
            'Save', 'Restore version', 'Record completed refund',
            'Open official page', 'View proof', 'Include in revenue',
            'Exclude from revenue', 'Submit for review', 'Request changes',
            'Publish (approved only)', 'Open',
        ];
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator(resource_path('views/admin'))
        );
        $checked = 0;
        foreach ($files as $file) {
            if (!$file->isFile() || !str_ends_with($file->getFilename(), '.blade.php')) {
                continue;
            }
            $blade = file_get_contents($file->getPathname());
            $this->assertStringNotContainsString(
                "aria-label=\"{{ __('Select row') }}\"",
                $blade,
                $file->getFilename() . ' still has identical Select row checkboxes'
            );
            preg_match_all('/<(a|button)\b((?:\{\{.*?\}\}|[^>])*)>(.*?)<\/\1>/s', $blade, $matches, PREG_SET_ORDER);
            foreach ($matches as [, , $attrs, $inner]) {
                $text = trim(preg_replace('/\s+/', ' ', preg_replace(
                    ['/<[^>]+>/', '/\{\{.*?\}\}/s'],
                    ' ',
                    $inner
                )));
                // Blade-translated labels render as the English text.
                if (preg_match("/__\('([^']+)'\)/", $inner, $m)) {
                    $text = $m[1];
                }
                if (!in_array($text, $repeated, true)) {
                    continue;
                }
                $checked++;
                $this->assertStringContainsString(
                    'aria-label=',
                    $attrs,
                    $file->getFilename() . " has a bare repeated '$text' action with no per-record aria-label"
                );
            }
        }
        // Guard against the scan silently matching nothing.
        $this->assertGreaterThan(30, $checked);

        // Rendered spot-check with named records on each list.
        $this->admin();
        \App\Models\Question::create([
            'question' => 'Labelled action question?', 'option1' => 'A', 'option2' => 'B',
            'option3' => 'C', 'option4' => 'D', 'correctOption' => 'A',
            'category' => 'General', 'difficulty' => 'Easy', 'status' => 'Draft',
        ]);
        \App\Models\Notice::create([
            'title' => 'Labelled action notice', 'description' => 'Details',
            'nepaliTitle' => 'Notice', 'nepaliDescription' => 'Details',
        ]);
        \App\Models\DrivingSchool::create(['name' => 'Labelled Action School', 'status' => 'Approved']);
        foreach ([
            '/admin/questions?search=Labelled' => 'aria-label="Edit question Labelled action question?"',
            '/admin/notices?search=Labelled' => 'aria-label="Edit notice Labelled action notice"',
            '/admin/schools' => 'aria-label="Manage school Labelled Action School"',
        ] as $url => $needle) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString($needle, $html, "$url missing per-record action labels");
        }
    }

    public function test_settings_units_are_programmatically_associated(): void
    {
        $this->admin();
        $html = $this->get('/admin/settings')->assertOk()->getContent();

        foreach ([
            'exam_duration_minutes', 'exam_passing_score', 'exam_question_count',
            'otp_expiry_minutes', 'otp_resend_seconds', 'access_token_expiry_days',
            'image_upload_limit_mb', 'document_upload_limit_mb',
        ] as $field) {
            $this->assertStringContainsString('aria-describedby="' . $field . '-unit"', $html, "$field lacks unit description");
            $this->assertStringContainsString('id="' . $field . '-unit"', $html, "$field unit element missing");
        }
        $this->assertStringContainsString('id="otp_resend_seconds-unit">seconds</span>', $html);
    }

    public function test_analytics_chart_and_progress_bars_are_accessible(): void
    {
        $this->admin();
        $html = $this->get('/admin/analytics')->assertOk()->getContent();

        $this->assertStringContainsString('role="progressbar"', $html);
        $this->assertStringContainsString('aria-label="Published question coverage"', $html);
        // Chart line uses the contrast-passing gold, not brand yellow.
        $chart = file_get_contents(resource_path('views/admin/dashboard-components/signups-chart.blade.php'));
        $this->assertStringContainsString("read('--yellow-text'", $chart);
        $this->assertStringContainsString('aria-describedby="ltd-signups-data-summary"', $chart);
        $this->assertGreaterThanOrEqual(4.5, self::contrastRatio('#6d5c00', '#ffffff'));
    }

    public function test_button_and_focus_contrast_overrides_exist(): void
    {
        $css = file_get_contents(public_path('dist/css/admin-theme.css'));
        foreach ([
            '/\.ltd-body \.btn-info\s*\{[^}]*background-color:\s*#117a8b/',
            '/\.ltd-body \.btn-warning\s*\{[^}]*color:\s*#1f2d3d/',
            '/\.ltd-body\.ltd-theme-dark \.btn-primary\s*\{[^}]*background-color:\s*#0069d9/',
            '/\.ltd-body\.ltd-theme-dark \.btn-success[^{]*\{[^}]*background-color:\s*#1e7e34/',
            '/\.ltd-body\.ltd-theme-light :focus-visible\s*\{[^}]*outline-color:\s*#0056b3/',
            '/\.ltd-skip-link\s*\{[^}]*position:\s*fixed/',
        ] as $pattern) {
            $this->assertMatchesRegularExpression($pattern, $css);
        }
        // White text on each overridden button background passes AA.
        foreach (['#117a8b', '#c82333', '#5f6b7a', '#0069d9', '#1e7e34'] as $bg) {
            $this->assertGreaterThanOrEqual(4.5, self::contrastRatio('#ffffff', $bg), "white on $bg");
        }
        $this->assertGreaterThanOrEqual(4.5, self::contrastRatio('#1f2d3d', '#ffc107'));
        $this->assertGreaterThanOrEqual(3.0, self::contrastRatio('#0056b3', '#ffffff'));
    }

    private static function contrastRatio(string $foreground, string $background): float
    {
        $luminance = function (string $hex): float {
            $hex = ltrim($hex, '#');
            $channels = array_map(
                fn (string $pair) => hexdec($pair) / 255,
                str_split($hex, 2)
            );
            $linear = array_map(
                fn (float $c) => $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4,
                $channels
            );

            return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
        };

        $lighter = max($luminance($foreground), $luminance($background));
        $darker = min($luminance($foreground), $luminance($background));

        return ($lighter + 0.05) / ($darker + 0.05);
    }

    private function assertAccessibleHtml(string $html, string $page): void
    {
        // Exactly one h1, first heading on the page, levels never skipped.
        preg_match_all('/<h([1-6])[\s>]/', $html, $headings);
        $levels = array_map('intval', $headings[1]);
        $this->assertNotEmpty($levels, "[$page] has no headings");
        $this->assertSame(1, $levels[0], "[$page] first heading is not h1");
        $this->assertCount(1, array_filter($levels, fn ($level) => $level === 1), "[$page] must have exactly one h1");
        $previous = 0;
        foreach ($levels as $level) {
            $this->assertLessThanOrEqual($previous + 1, $level, "[$page] heading level skips from h{$previous} to h{$level}");
            $previous = $level;
        }

        // No duplicate ids.
        preg_match_all('/\bid="([^"]+)"/', $html, $ids);
        $duplicates = array_filter(array_count_values($ids[1]), fn ($count) => $count > 1);
        $this->assertSame([], $duplicates, "[$page] duplicate ids: " . implode(', ', array_keys($duplicates)));

        // Skip link, main landmark, and the shared breadcrumb.
        $this->assertStringContainsString('class="ltd-skip-link"', $html, "[$page] missing skip link");
        $this->assertStringContainsString('id="ltd-main-content"', $html, "[$page] missing main landmark id");
        $this->assertStringContainsString('aria-label="Breadcrumb"', $html, "[$page] missing breadcrumb");

        // aria-current must be a plain value, never Blade-escaped quotes
        // ({{ ... ? 'aria-current="page"' : '' }} renders &quot;).
        $this->assertStringNotContainsString('aria-current="&quot;', $html, "[$page] aria-current value is HTML-escaped");
        $this->assertStringNotContainsString('&quot;page&quot;', $html, "[$page] contains an escaped aria-current value");
        preg_match_all('/<a\b[^>]*ltd-nav__item is-active[^>]*>/', $html, $activeLinks);
        foreach ($activeLinks[0] as $link) {
            $this->assertStringContainsString('aria-current="page"', $link, "[$page] active nav link lacks aria-current=\"page\": $link");
        }

        // Every image carries alt text.
        preg_match_all('/<img\b[^>]*>/', $html, $images);
        foreach ($images[0] as $img) {
            $this->assertStringContainsString('alt=', $img, "[$page] image without alt: $img");
        }

        // Every header cell in a thead is scoped.
        preg_match_all('/<thead>.*?<\/thead>/s', $html, $heads);
        foreach ($heads[0] as $thead) {
            preg_match_all('/<th\b[^>]*>/', $thead, $ths);
            foreach ($ths[0] as $th) {
                $this->assertStringContainsString('scope="col"', $th, "[$page] th without scope: $th");
            }
        }

        // Labelled controls: every input/select/textarea that is not hidden
        // has an id matched by a label, an aria-label(lledby), or is wrapped
        // in a <label>.
        preg_match_all('/<label\b[^>]*>(.*?)<\/label>/s', $html, $labelBlocks, PREG_OFFSET_CAPTURE);
        $labelFors = [];
        preg_match_all('/<label\b[^>]*\bfor="([^"]+)"/', $html, $forMatches);
        $labelFors = $forMatches[1];
        // One label per input: a second <label for> on the same id is
        // valid HTML but leaves screen readers with an ambiguous name.
        $labelForCounts = array_count_values($labelFors);
        $labelDupes = array_filter($labelForCounts, fn ($count) => $count > 1);
        $this->assertSame([], $labelDupes, "[$page] input labelled more than once: " . implode(', ', array_keys($labelDupes)));
        $wrappedRanges = [];
        foreach ($labelBlocks[0] as $block) {
            $wrappedRanges[] = [$block[1], $block[1] + strlen($block[0])];
        }
        preg_match_all('/<(input|select|textarea)\b[^>]*>/', $html, $controls, PREG_OFFSET_CAPTURE);
        foreach ($controls[0] as [$tag, $offset]) {
            if (preg_match('/type="(hidden|submit|button)"/', $tag)) {
                continue;
            }
            if (str_contains($tag, 'aria-label') || str_contains($tag, 'aria-labelledby')) {
                continue;
            }
            if (preg_match('/\bid="([^"]+)"/', $tag, $idMatch) && in_array($idMatch[1], $labelFors, true)) {
                continue;
            }
            $wrapped = false;
            foreach ($wrappedRanges as [$start, $end]) {
                if ($offset >= $start && $offset <= $end) {
                    $wrapped = true;
                    break;
                }
            }
            $this->assertTrue($wrapped, "[$page] unlabelled control: $tag");
        }

        // Every button and link has an accessible name (text, aria-label,
        // or an image with alt text inside it).
        preg_match_all('/<button\b([^>]*)>(.*?)<\/button>/s', $html, $buttons);
        foreach ($buttons[0] as $index => $button) {
            $text = trim(strip_tags($buttons[2][$index]));
            $attrs = $buttons[1][$index];
            $this->assertTrue($text !== '' || str_contains($attrs, 'aria-label'), "[$page] button without a name: $button");
        }
        preg_match_all('/<a\b([^>]*)>(.*?)<\/a>/s', $html, $links);
        foreach ($links[0] as $index => $link) {
            $text = trim(strip_tags($links[2][$index]));
            $attrs = $links[1][$index];
            $hasImgAlt = (bool) preg_match('/<img\b[^>]*alt="[^"]+"/', $links[2][$index]);
            $this->assertTrue($text !== '' || str_contains($attrs, 'aria-label') || $hasImgAlt, "[$page] link without a name: $link");
        }
    }
}
