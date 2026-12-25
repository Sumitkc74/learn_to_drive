(() => {
    const menus = [...document.querySelectorAll('.language-switch, .account-menu')];
    document.addEventListener('click', event => {
        menus.forEach(menu => { if (!menu.contains(event.target)) menu.open = false; });
    });
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        menus.forEach(menu => {
            if (menu.open) {
                const restore = menu.contains(document.activeElement);
                menu.open = false;
                if (restore) menu.querySelector('summary').focus();
            }
        });
    });

    // Collapsible sidebar drawer on smaller screens.
    const toggle = document.querySelector('[data-nav-toggle]');
    const overlay = document.querySelector('[data-nav-overlay]');
    const nav = document.getElementById('main-nav');
    if (!toggle || !overlay || !nav) return;

    const setOpen = open => {
        document.body.classList.toggle('nav-open', open);
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        toggle.setAttribute('aria-label', open ? toggle.dataset.closeLabel : toggle.dataset.openLabel);
        overlay.hidden = !open;
    };
    const isOpen = () => document.body.classList.contains('nav-open');

    toggle.addEventListener('click', () => setOpen(!isOpen()));
    overlay.addEventListener('click', () => setOpen(false));
    nav.addEventListener('click', event => {
        if (event.target.closest?.('a')) setOpen(false);
    });
    document.addEventListener('keydown', event => {
        if (event.key === 'Escape' && isOpen()) {
            setOpen(false);
            toggle.focus();
        }
    });
    window.matchMedia('(min-width: 901px)').addEventListener('change', event => {
        if (event.matches) setOpen(false);
    });
})();
