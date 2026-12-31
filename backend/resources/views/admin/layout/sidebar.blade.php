<!-- Custom Sidebar -->
<aside class="ltd-sidebar" id="ltdSidebar" aria-label="Admin sidebar">
    <a href="/admin" class="ltd-sidebar__brand">
        <img src="{{ asset('dist/img/logo.svg') }}" alt="Learn To Drive Logo">
        <span>Learn To Drive</span>
    </a>

    @php
        $sidebarUser = Auth::user();
        $sidebarUserName = $sidebarUser?->name ?? 'Guest';
        $sidebarUserRole = $sidebarUser?->role ?? 'Admin';

        // Waiting-work counts for nav badges. The sidebar renders on
        // every admin page, so the seven counts are cached for a
        // minute instead of re-queried per page; a badge can lag a
        // just-cleared queue by up to that minute. Each count is still
        // guarded on its own so a missing table degrades to "no
        // badge", never a broken sidebar — and a failed count is not
        // cached, so it retries on the next page instead of sticking.
        // Demo admin badges describe the visitor's demo copy only,
        // matching the dashboard: content review queues have no
        // visitor-copy equivalent, so they show no count instead of
        // the real queue size. Never read or write the shared cache
        // here — it holds real-admin counts.
        $demoAdminBadges = \App\Support\DemoPrivacy::isDemoAdmin();
        $navBadges = $demoAdminBadges ? null : \Illuminate\Support\Facades\Cache::get('admin:nav-badges:v1');
        if ($demoAdminBadges) {
            $navBadge = function (callable $count): ?int {
                try {
                    $value = (int) $count();
                    return $value > 0 ? $value : null;
                } catch (\Throwable) {
                    return null;
                }
            };
            $navBadges = [
                'review' => null,
                'learning' => null,
                'readiness' => null,
                'government' => null,
                'support' => $navBadge(fn () => \App\Models\SupportTicket::where('status', 'New')->whereIn('user_id', \App\Support\DemoPrivacy::visitorUserIds())->count()),
                'schools' => $navBadge(fn () => \App\Support\DemoPrivacy::visitorSchools()->where('status', 'Pending')->count()),
                'premium' => $navBadge(fn () => \App\Models\PremiumPayment::where('status', 'Pending')->where('gateway', 'manual')->whereIn('user_id', \App\Support\DemoPrivacy::visitorUserIds())->count()),
            ];
        } elseif (! is_array($navBadges)) {
            $navBadgeFailed = false;
            $navBadge = function (callable $count) use (&$navBadgeFailed): ?int {
                try {
                    $value = (int) $count();
                    return $value > 0 ? $value : null;
                } catch (\Throwable) {
                    $navBadgeFailed = true;
                    return null;
                }
            };
            $navBadges = [
                'review' => $navBadge(fn () => \App\Models\PdfQuestionImport::where('status', 'Pending')->count()),
                'learning' => $navBadge(fn () => \App\Models\LearningContentImport::where('status', 'Pending')->count()),
                'readiness' => $navBadge(fn () => \App\Models\Question::where('status', 'Draft')->count()),
                'government' => $navBadge(fn () => \App\Models\GovernmentNoticeImport::where('status', 'Pending')->count()),
                'support' => $navBadge(fn () => \App\Models\SupportTicket::where('status', 'New')->count()),
                'schools' => $navBadge(fn () => \App\Models\DrivingSchool::where('status', 'Pending')->count()),
                'premium' => $navBadge(fn () => \App\Models\PremiumPayment::where('status', 'Pending')->where('gateway', 'manual')->count()),
            ];
            if (! $navBadgeFailed) {
                \Illuminate\Support\Facades\Cache::put('admin:nav-badges:v1', $navBadges, 60);
            }
        }

        // Logical groups, urgent work near the top. Each item:
        // [label, url, icon, active path patterns, badge key|null]
        $navGroups = [
            ['overview', 'Overview', 'fa-th-large', true, [
                ['Dashboard', route('adminDashboard'), 'fa-th-large', ['admin'], null],
                ['Analytics', route('adminAnalytics'), 'fa-chart-bar', ['admin/analytics*'], null],
            ]],
            ['review', 'Review Queue', 'fa-tasks', false, [
                ['Review Operations', route('reviewOperations'), 'fa-tasks', ['admin/review-operations*'], 'review'],
                ['Learning Content', route('learningContent'), 'fa-book-reader', ['admin/learning-content*', 'admin/website-import*', 'admin/pdf-questions*', 'admin/pdf-translations*', 'admin/extraction-runs*'], 'learning'],
                ['Content Readiness', route('contentReadiness'), 'fa-clipboard-check', ['admin/content-readiness*'], 'readiness'],
                ['Government Notices', route('governmentNotices'), 'fa-landmark', ['admin/government-notices*'], 'government'],
                ['Support & Feedback', route('support.index'), 'fa-comments', ['admin/support*'], 'support'],
            ]],
            ['content', 'Content', 'fa-layer-group', false, [
                ['Questions', route('allQuestion'), 'fa-question-circle', ['admin/questions*', 'admin/add-question', 'admin/edit-question/*'], null],
                ['Question Banks', route('allExamPaper'), 'fa-file-alt', ['admin/exam-papers*', 'admin/add-exam-paper', 'admin/edit-exam-paper/*'], null],
                ['Traffic Signs', route('allTrafficSign'), 'fa-map-signs', ['admin/traffic-signs*', 'admin/add-traffic-sign', 'admin/edit-traffic-sign/*'], null],
                ['Vision Tests', route('allVisionTest'), 'fa-eye', ['admin/vision-tests*', 'admin/add-vision-test', 'admin/edit-vision-test/*'], null],
                ['Exam Information', route('allExamInformation'), 'fa-info-circle', ['admin/exam-information*', 'admin/add-exam-information', 'admin/edit-exam-information/*'], null],
                ['Tutorials', route('allTutorial'), 'fa-desktop', ['admin/tutorials*', 'admin/add-tutorial', 'admin/edit-tutorial/*'], null],
                ['Notices', route('allNotice'), 'fa-bell', ['admin/notices*', 'admin/add-notice', 'admin/edit-notice/*'], null],
                ['Media Library', route('mediaLibrary'), 'fa-photo-video', ['admin/media-library*'], null],
                ['CSV / Excel Imports', route('bulkImport'), 'fa-file-import', ['admin/bulk-import*'], null],
                ['Import Progress', route('importProgress'), 'fa-tasks', ['admin/import-progress*'], null],
                ['Import History', route('importHistory'), 'fa-history', ['admin/import-history*'], null],
            ]],
            ['people', 'People & Schools', 'fa-users', false, [
                ['Driving Schools', route('admin.schools.index'), 'fa-school', ['admin/schools*'], 'schools'],
                ['Lessons', route('admin.lessons.index'), 'fa-calendar-alt', ['admin/lessons*'], null],
                ['Lesson bookings', route('admin.lesson-bookings.index'), 'fa-calendar-check', ['admin/lesson-bookings*'], null],
                ['Users', route('allUser'), 'fa-users', ['admin/users*', 'admin/add-user', 'admin/edit-user/*'], null],
            ]],
            ['payments', 'Payments', 'fa-credit-card', false, [
                ['Premium Payments', route('admin.premium-payments.index'), 'fa-credit-card', ['admin/premium-payments*'], 'premium'],
                ['School Payments', route('admin.school-payments'), 'fa-money-bill', ['admin/school-payments*'], null],
            ]],
            ['system', 'System', 'fa-cog', false, [
                ['Health', route('admin.health'), 'fa-heartbeat', ['admin/health*'], null],
                ['AI Usage', route('admin.ai-usage'), 'fa-robot', ['admin/ai-usage*'], null],
                ['Chat Evaluation', route('admin.chat-evaluation'), 'fa-robot', ['admin/chat-evaluation*'], null],
                ['Scraping Sources', route('scrapingSources'), 'fa-cog', ['admin/scraping-sources*'], null],
                ['Backups', route('backups'), 'fa-database', ['admin/backups*'], null],
                ['Audit Log', route('auditLogs'), 'fa-history', ['admin/audit-logs*'], null],
                ['Application Settings', route('appSettings'), 'fa-sliders-h', ['admin/settings*'], null],
            ]],
            ['account', 'Account', 'fa-user-cog', false, [
                ['Profile Settings', route('profileSettings'), 'fa-user-cog', ['admin/profile-settings*'], null],
            ]],
        ];
    @endphp

    <div class="ltd-sidebar__user">
        <img src="{{ $sidebarUser?->avatar_url ?? asset('dist/img/avatar.png') }}" alt="{{ $sidebarUserName }} profile photo">
        <div>
            <span class="ltd-sidebar__user-name">{{ $sidebarUserName }}</span>
            <small>{{ $sidebarUserRole }}</small>
        </div>
    </div>

    <nav aria-label="Admin sections">
    <ul class="ltd-nav">
        @foreach($navGroups as [$groupKey, $groupLabel, $groupIcon, $defaultOpen, $items])
            @php
                $groupActive = collect($items)->contains(fn ($item) => Request::is(...$item[3]));
                $groupBadge = collect($items)->sum(fn ($item) => $item[4] ? ($navBadges[$item[4]] ?? 0) : 0);
                $groupOpen = $groupActive || $defaultOpen;
            @endphp
            <li>
                <button type="button" class="ltd-nav__item ltd-nav__toggle {{ $groupOpen ? 'is-open' : '' }} {{ $groupActive ? 'has-active' : '' }}"
                        id="{{ $groupKey === 'content' ? 'contentNavToggle' : $groupKey.'NavToggle' }}"
                        data-nav-toggle="{{ $groupKey }}" data-default-open="{{ $defaultOpen ? '1' : '0' }}"
                        aria-expanded="{{ $groupOpen ? 'true' : 'false' }}"
                        aria-controls="{{ $groupKey === 'content' ? 'contentNavItems' : $groupKey.'NavItems' }}">
                    <i class="fas {{ $groupIcon }}" aria-hidden="true"></i><span class="ltd-nav__label">{{ $groupLabel }}</span>
                    <i class="fas fa-chevron-down ltd-nav__toggle-icon" aria-hidden="true"></i>
                    @if($groupBadge > 0)<span class="ltd-nav__badge" aria-label="{{ $groupBadge }} waiting">{{ $groupBadge > 99 ? '99+' : $groupBadge }}</span>@endif
                </button>
                <ul class="ltd-nav__submenu {{ $groupOpen ? 'is-open' : '' }}" id="{{ $groupKey === 'content' ? 'contentNavItems' : $groupKey.'NavItems' }}">
                    @foreach($items as [$label, $url, $icon, $patterns, $badgeKey])
                        @php($itemActive = Request::is(...$patterns))
                        <li><a href="{{ $url }}" class="ltd-nav__item {{ $itemActive ? 'is-active' : '' }}" @if($itemActive) aria-current="page" @endif><i class="fas {{ $icon }}" aria-hidden="true"></i><span class="ltd-nav__label">{{ $label }}</span>@if($badgeKey && ($navBadges[$badgeKey] ?? null))<span class="ltd-nav__badge" aria-label="{{ $navBadges[$badgeKey] }} waiting">{{ $navBadges[$badgeKey] > 99 ? '99+' : $navBadges[$badgeKey] }}</span>@endif</a></li>
                    @endforeach
                </ul>
            </li>
        @endforeach
    </ul>
    </nav>

    <div class="ltd-sidebar__footer">
        &copy; {{ now('Asia/Kathmandu')->format('Y') }} Learn To Drive
    </div>
</aside>
