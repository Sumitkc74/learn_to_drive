(() => {
    const directory = document.querySelector('[data-school-directory]');
    if (!directory) return;

    // Mobile: secondary filters start collapsed (CSS hides them only
    // on small screens with JS on, so desktop and no-JS keep every
    // filter visible). Active filters start open from the server.
    const filtersToggle = directory.querySelector('[data-filters-toggle]');
    const filtersMore = document.getElementById('school-filters-more');
    if (filtersToggle && filtersMore) {
        filtersToggle.addEventListener('click', () => {
            const open = filtersMore.classList.toggle('is-open');
            filtersToggle.setAttribute('aria-expanded', String(open));
            const label = filtersToggle.querySelector('[data-filters-label]');
            if (label) label.textContent = open ? filtersToggle.dataset.hide : filtersToggle.dataset.show;
        });
    }

    // Copy a link to this exact search. Build it from the form so
    // filters the visitor just picked are included even before they
    // press Search; empty values and the default sort are left out.
    const copyButton = directory.querySelector('[data-copy-school-link]');
    const copyStatus = directory.querySelector('[data-copy-link-status]');
    const searchForm = directory.querySelector('[data-school-search-form]');
    if (!copyButton) return;
    copyButton.addEventListener('click', async () => {
        const url = new URL(window.location.pathname, window.location.origin);
        if (searchForm) {
            new FormData(searchForm).forEach((value, name) => {
                const text = String(value).trim();
                if (text === '' || (name === 'sort' && text === 'asc')) return;
                url.searchParams.set(name, text);
            });
        } else {
            url.search = window.location.search;
        }
        const link = url.toString();
        try {
            if (!navigator.clipboard?.writeText) throw new Error('clipboard unavailable');
            await navigator.clipboard.writeText(link);
            if (copyStatus) {
                copyStatus.textContent = copyButton.dataset.copied;
                copyStatus.classList.remove('visually-hidden');
            }
        } catch (error) {
            // Clipboard blocked (insecure page, permission): let the
            // visitor copy the link by hand instead of failing quietly.
            window.prompt(copyButton.dataset.copyPrompt || copyButton.textContent.trim(), link);
        }
    });
})();
