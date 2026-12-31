@php($demoAdmin = \App\Support\DemoPrivacy::isDemoAdmin())
<!DOCTYPE html>
<html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>@yield('title', 'Dashboard') &middot; Learn To Drive Admin</title>

        @include('admin.layout.css')
        <!-- Custom theme (built from scratch) -->
        <link rel="stylesheet" href="{{ asset('dist/css/admin-theme.css') }}">
        <link rel="stylesheet" href="{{ asset('css/upload.css') }}">
        <link rel="stylesheet" href="{{ asset('css/admin-chat.css') }}">
        <link rel="stylesheet" href="{{ asset('css/confirm-modal.css') }}">
        @yield('page-style')
        @if($demoAdmin)
        {{-- Demo admin is read-only (DemoReadOnly enforces it server-side):
             hide every write control so nothing looks clickable, and keep
             a persistent banner on every admin page. Search/filter GET
             forms and signing out stay available. --}}
        <style>
            .ltd-demo-banner{position:sticky;top:0;z-index:1050;margin:0;padding:.6rem 1rem;background:#fff3cd;color:#664d03;border-bottom:1px solid #ffecb5;font-weight:600}
            body.ltd-theme-dark .ltd-demo-banner{background:#3a2f04;color:#ffe69c;border-bottom-color:#664d03}
            body.ltd-demo-readonly form[method="post" i]:not(#logout-form):not(.demo-bar form),
            body.ltd-demo-readonly a[href*="/admin/add-"],
            body.ltd-demo-readonly a[href*="/admin/edit-"],
            body.ltd-demo-readonly a[href*="/edit"],
            body.ltd-demo-readonly a[href*="/delete"],
            body.ltd-demo-readonly a[href*="-import"],
            body.ltd-demo-readonly a[href*="/import"]:not([href*="import-history"]):not([href*="import-progress"]),
            body.ltd-demo-readonly a[href*="/create"],
            body.ltd-demo-readonly a[href*="/backups/"][href*="/download"],
            body.ltd-demo-readonly [data-toggle="modal"],
            body.ltd-demo-readonly button[data-confirm],
            body.ltd-demo-readonly #runReal, body.ltd-demo-readonly #runStub, body.ltd-demo-readonly #resumeRun{display:none !important}
        </style>
        @endif
    </head>

    <body class="ltd-body{{ $demoAdmin ? ' ltd-demo-readonly' : '' }}">
        {{-- Global loading state (admin-loading.js): fixed top progress
             bar, so showing it never shifts the layout, plus a
             visually-hidden status screen readers announce. --}}
        <a class="ltd-skip-link" href="#ltd-main-content">Skip to main content</a>
        <div class="ltd-loading-bar" id="ltd-loading-bar" aria-hidden="true"><span class="ltd-loading-bar__fill"></span></div>
        <p class="ltd-visually-hidden" id="ltd-loading-status" role="status" aria-live="polite"></p>
        <div class="ltd-app">

            @include('admin.layout.sidebar')

            <div class="ltd-main">

                @include('learner.demo-bar')@include('admin.layout.header')

                @if($demoAdmin)
                <p class="ltd-demo-banner" role="status">Demo admin &mdash; read-only. Dashboard, search and users show your own demo copy; other lists mask personal details, and changes are disabled.</p>
                @endif

                <main class="ltd-content" id="ltd-main-content" tabindex="-1" aria-label="Admin content">
                    @include('admin.partials.breadcrumb')
                    @include('admin.layout.flash')
                    @yield('content')
                </main>

                @include('admin.layout.footer')
            </div>
        </div>

        @include('admin.layout.script')
        @include('admin.partials.confirm-modal')
        @unless($demoAdmin)
        @include('admin.layout.ai-chat')
        <script src="{{ asset('js/admin-chat.js') }}" defer></script>
        @endunless
        <script src="{{ asset('js/upload-dropzone.js') }}" defer></script>
        <script src="{{ asset('js/bulk-delete.js') }}" defer></script>
        <script src="{{ asset('js/confirm-modal.js') }}" defer></script>
        {{-- After confirm-modal.js on purpose: its submit handler runs
             first, so admin-loading.js can tell a confirm-held submit
             (event.defaultPrevented) from a real navigation. --}}
        <script src="{{ asset('js/admin-loading.js') }}" defer></script>

        <script>
            (function () {
                const body = document.body;
                const sidebar = document.getElementById('ltdSidebar');
                const toggleButton = document.getElementById('ltdSidebarToggle');
                const themeButton = document.getElementById('ltdThemeToggle');
                const storageKey = 'ltd-theme';
                // Collapsible sidebar groups. A group opens when it
                // contains the current page, when it is a default-open
                // group, or when the admin left it open last time; the
                // active page always wins over a remembered closed state.
                document.querySelectorAll('[data-nav-toggle]').forEach((toggle) => {
                    const items = document.getElementById(toggle.getAttribute('aria-controls'));
                    if (!items) return;
                    const key = 'ltd-nav-' + toggle.dataset.navToggle + '-open';
                    const setOpen = (open) => {
                        toggle.classList.toggle('is-open', open);
                        items.classList.toggle('is-open', open);
                        toggle.setAttribute('aria-expanded', String(open));
                    };
                    let remembered = null;
                    try { remembered = localStorage.getItem(key); } catch (_) {}
                    if (items.querySelector('.is-active')) {
                        setOpen(true);
                    } else if (remembered !== null) {
                        setOpen(remembered === 'true');
                    } else {
                        setOpen(toggle.dataset.defaultOpen === '1');
                    }
                    toggle.addEventListener('click', () => {
                        const open = !items.classList.contains('is-open');
                        setOpen(open);
                        try { localStorage.setItem(key, String(open)); } catch (_) {}
                    });
                });

                // Custom sidebar toggle (mobile) — independent of AdminLTE's pushmenu widget.
                // Below the 992px breakpoint the sidebar is off-canvas when closed, so
                // mark it inert (its links are not reachable) and keep aria-expanded
                // in sync for screen readers. On desktop the sidebar is always visible.
                const sidebarMedia = window.matchMedia('(max-width: 992px)');
                const syncSidebar = () => {
                    const open = sidebar?.classList.contains('is-open') ?? false;
                    toggleButton?.setAttribute('aria-expanded', String(open));
                    if (sidebar) sidebar.inert = sidebarMedia.matches && !open;
                };
                toggleButton?.addEventListener('click', function () {
                    sidebar?.classList.toggle('is-open');
                    syncSidebar();
                });
                sidebarMedia.addEventListener?.('change', syncSidebar);
                syncSidebar();

                const applyTheme = (theme) => {
                    const isDark = theme === 'dark';
                    body.classList.toggle('ltd-theme-dark', isDark);
                    body.classList.toggle('ltd-theme-light', !isDark);

                    if (themeButton) {
                        themeButton.setAttribute('aria-pressed', String(isDark));
                        const icon = themeButton.querySelector('i');
                        const label = themeButton.querySelector('span');

                        if (icon) {
                            icon.className = isDark ? 'fas fa-sun' : 'fas fa-moon';
                        }

                        if (label) {
                            label.textContent = isDark ? 'Light mode' : 'Dark mode';
                        }
                    }

                    // Let theme-aware widgets (the signups chart) recolour
                    // themselves; detail.theme is 'dark' or 'light'.
                    document.dispatchEvent(new CustomEvent('ltd-theme-change', {
                        detail: { theme: isDark ? 'dark' : 'light' },
                    }));
                };

                const savedTheme = localStorage.getItem(storageKey);
                const preferredTheme = savedTheme || (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
                applyTheme(preferredTheme);

                themeButton?.addEventListener('click', function () {
                    const nextTheme = body.classList.contains('ltd-theme-dark') ? 'light' : 'dark';
                    localStorage.setItem(storageKey, nextTheme);
                    applyTheme(nextTheme);
                });

                // Header fullscreen toggle, natively: this was the only
                // AdminLTE JS widget in use, so the whole adminlte.js
                // bundle no longer loads for it.
                document.querySelector('[data-widget="fullscreen"]')?.addEventListener('click', function (event) {
                    event.preventDefault();
                    if (document.fullscreenElement) {
                        document.exitFullscreen?.().catch(() => {});
                    } else {
                        document.documentElement.requestFullscreen?.().catch(() => {});
                    }
                });
            })();
        </script>

        @if($demoAdmin)
        <script>
            // Remove (not just hide) mutating forms and write links so
            // they are unreachable by keyboard or screen reader too.
            // Signing out and GET search/filter forms stay.
            document.querySelectorAll('form').forEach(function (form) {
                if (form.id !== 'logout-form' && (form.method || 'get').toLowerCase() !== 'get') form.remove();
            });
            document.querySelectorAll('a[href]').forEach(function (link) {
                var href = link.getAttribute('href');
                if (/\/(add|edit|create|delete)([-\/?#]|$)/.test(href)
                    || (/import/.test(href) && !/import-(history|progress)/.test(href))) link.remove();
            });
        </script>
        @endif

        @yield('page-script')
        @stack('scripts')
    <link rel="stylesheet" href="{{ asset('css/password-toggle.css').'?v='.filemtime(public_path('css/password-toggle.css')) }}"><script src="{{ asset('js/password-toggle.js').'?v='.filemtime(public_path('js/password-toggle.js')) }}" defer></script></body>
</html>
