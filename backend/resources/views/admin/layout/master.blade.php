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
    </head>

    <body class="ltd-body">
        <a class="ltd-skip-link" href="#ltd-main-content">Skip to main content</a>
        <div class="ltd-app">

            @include('admin.layout.sidebar')

            <div class="ltd-main">

                @include('admin.layout.header')

                <main class="ltd-content" id="ltd-main-content" tabindex="-1">
                    @include('admin.partials.breadcrumb')
                    @include('admin.layout.flash')
                    @yield('content')
                </main>

                @include('admin.layout.footer')
            </div>
        </div>

        @include('admin.layout.script')
        @include('admin.partials.confirm-modal')
        @include('admin.layout.ai-chat')
        <script src="{{ asset('js/admin-chat.js') }}" defer></script>
        <script src="{{ asset('js/upload-dropzone.js') }}" defer></script>
        <script src="{{ asset('js/bulk-delete.js') }}" defer></script>
        <script src="{{ asset('js/confirm-modal.js') }}" defer></script>

        <script>
            (function () {
                const body = document.body;
                const sidebar = document.getElementById('ltdSidebar');
                const toggleButton = document.getElementById('ltdSidebarToggle');
                const themeButton = document.getElementById('ltdThemeToggle');
                const storageKey = 'ltd-theme';
                const contentToggle = document.getElementById('contentNavToggle');
                const contentItems = document.getElementById('contentNavItems');
                if (contentToggle && contentItems) {
                    const setContentOpen = (open) => {
                        contentToggle.classList.toggle('is-open', open);
                        contentItems.classList.toggle('is-open', open);
                        contentToggle.setAttribute('aria-expanded', String(open));
                    };
                    let rememberedOpen = false;
                    try { rememberedOpen = localStorage.getItem('ltd-content-open') === 'true'; } catch (_) {}
                    setContentOpen(contentItems.querySelector('.is-active') !== null || rememberedOpen);
                    contentToggle.addEventListener('click', () => {
                        const open = !contentItems.classList.contains('is-open');
                        setContentOpen(open);
                        try { localStorage.setItem('ltd-content-open', String(open)); } catch (_) {}
                    });
                }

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
                };

                const savedTheme = localStorage.getItem(storageKey);
                const preferredTheme = savedTheme || (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light');
                applyTheme(preferredTheme);

                themeButton?.addEventListener('click', function () {
                    const nextTheme = body.classList.contains('ltd-theme-dark') ? 'light' : 'dark';
                    localStorage.setItem(storageKey, nextTheme);
                    applyTheme(nextTheme);
                });
            })();
        </script>

        @yield('page-script')
        @stack('scripts')
    <link rel="stylesheet" href="{{ asset('css/password-toggle.css').'?v='.filemtime(public_path('css/password-toggle.css')) }}"><script src="{{ asset('js/password-toggle.js').'?v='.filemtime(public_path('js/password-toggle.js')) }}" defer></script></body>
</html>
