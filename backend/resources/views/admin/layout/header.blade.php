<!-- Custom Topbar -->
<header class="ltd-topbar" role="banner">
    <div class="ltd-topbar__left">
        <button class="ltd-topbar__toggle" id="ltdSidebarToggle" type="button" aria-label="Toggle menu" aria-controls="ltdSidebar" aria-expanded="false">
            <i class="fas fa-bars" aria-hidden="true"></i>
        </button>

        {{-- Hidden on the search page itself: that page has its own
             search form, and two identical search landmarks/labels
             confuse keyboard and screen-reader users. --}}
        @unless(request()->routeIs('adminSearch'))
        <form class="ltd-topbar__search" action="{{ route('adminSearch') }}" method="GET" role="search" aria-label="Search all sections">
            <button type="submit" aria-label="Submit search"><i class="fas fa-search" aria-hidden="true"></i></button>
            <input id="ltd-global-search" type="search" name="q" maxlength="100" placeholder="Search all sections..." aria-label="Search all sections">
        </form>
        @endunless
    </div>

    <div class="ltd-topbar__right">
        <button type="button" class="ltd-topbar__theme-toggle" id="ltdThemeToggle" aria-label="Toggle light and dark mode" aria-pressed="false">
            <i class="fas fa-moon" aria-hidden="true"></i>
            <span>Dark mode</span>
        </button>

        <a href="#" class="ltd-topbar__icon-btn" data-widget="fullscreen" role="button" aria-label="Toggle fullscreen">
            <i class="fas fa-expand-arrows-alt" aria-hidden="true"></i>
        </a>

        <form id="logout-form" action="{{ route('logout') }}" method="POST">
            @csrf
            <button type="submit" class="ltd-topbar__logout">
                <i class="fas fa-sign-out-alt" aria-hidden="true"></i> Logout
            </button>
        </form>
    </div>
</header>
