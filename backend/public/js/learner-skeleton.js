// Skeleton loading for slow server-rendered pages, on every page.
//
// The production instance is small, so a navigation (following a
// link, submitting a form, entering a demo role) can take seconds
// to first byte. Until the response arrives the browser would keep
// showing the previous page with only the favicon spinner as a
// clue. Instead, shortly after a same-origin navigation starts,
// cover the page with a skeleton in the same layout; the real page
// replaces it when it loads.
//
// The skeleton is an overlay, never a swap of the main content:
// the submitting form stays in the DOM, so its submission is never
// disturbed, and a back/forward-cache restore just removes the
// overlay (pageshow), so Back never lands on a skeleton.
//
// Skipped, because no page load follows: hash-only, mailto:/tel:/
// javascript:, cross-origin, target=_blank and download links,
// modified clicks, anything another script already held with
// preventDefault (auth dialogs, flashcards, school dialog, chat),
// and anything marked data-no-loading. A short delay keeps fast
// navigations from flashing a skeleton.
(function () {
    'use strict';

    var main = document.getElementById('main');
    if (!main) return;

    var DELAY_MS = 120;
    var timer = null;
    var overlay = null;

    function bar(cls) {
        return '<span class="skeleton-bar ' + cls + '"></span>';
    }

    function card() {
        return '<div class="skeleton-card"><span class="skeleton-photo"></span><span class="skeleton-lines">'
            + bar('w-60') + bar('w-40') + bar('w-80') + '</span></div>';
    }

    function genericCard() {
        return '<div class="skeleton-generic-card"><span class="skeleton-lines">'
            + bar('w-60') + bar('w-80') + bar('w-40') + '</span></div>';
    }

    // Pick a skeleton shaped like the destination: the schools list
    // and a school page keep their directory layout, the admin
    // dashboard (demo admin entry) gets stat cards, everything else
    // gets a title, lines and a card grid.
    function skeletonHtml(pathname) {
        var html = bar('skeleton-title') + bar('skeleton-subtitle');
        if (pathname === '/learn/schools') {
            html += '<div class="skeleton-search"></div>';
            for (var i = 0; i < 4; i++) html += card();
        } else if (pathname.indexOf('/learn/schools/') === 0) {
            html += '<div class="skeleton-detail"><span class="skeleton-photo skeleton-photo-large"></span>'
                + '<span class="skeleton-lines">' + bar('w-60') + bar('w-40') + bar('w-80') + bar('w-60') + '</span></div>';
        } else {
            html += '<div class="skeleton-grid">';
            for (var j = 0; j < 6; j++) html += genericCard();
            html += '</div>';
        }
        return html;
    }

    function showSkeleton(pathname, label) {
        if (overlay) return;
        main.setAttribute('aria-busy', 'true');
        overlay = document.createElement('div');
        overlay.className = 'skeleton-overlay';
        overlay.id = 'skeleton-overlay';
        overlay.setAttribute('role', 'status');
        overlay.setAttribute('aria-label', label || 'Loading');
        overlay.innerHTML = '<div class="container skeleton-page" aria-hidden="true">'
            + skeletonHtml(pathname) + '</div>';
        document.body.appendChild(overlay);
        document.body.classList.add('skeleton-open');
    }

    function hideSkeleton() {
        if (timer) { clearTimeout(timer); timer = null; }
        if (overlay) { overlay.remove(); overlay = null; }
        document.body.classList.remove('skeleton-open');
        main.removeAttribute('aria-busy');
    }

    function schedule(pathname, label) {
        if (timer || overlay) return;
        main.setAttribute('aria-busy', 'true');
        timer = setTimeout(function () {
            timer = null;
            showSkeleton(pathname, label);
        }, DELAY_MS);
    }

    function optedOut(element) {
        return element.closest && element.closest('[data-no-loading]') !== null;
    }

    function isDownloadPath(pathname) {
        return /\/(download|template|screenshot|export)$/.test(pathname)
            || /-export$/.test(pathname)
            || /\.(pdf|zip|csv|xlsx|json|xml)$/i.test(pathname);
    }

    document.addEventListener('click', function (event) {
        if (event.defaultPrevented || event.button !== 0
            || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        var link = event.target.closest ? event.target.closest('a[href]') : null;
        if (!link || optedOut(link) || link.target === '_blank' || link.hasAttribute('download')) return;
        if (link.hasAttribute('data-auth-open') || link.hasAttribute('data-toggle')
            || link.hasAttribute('data-bs-toggle')) return;
        var href = link.getAttribute('href') || '';
        if (href === '' || href.charAt(0) === '#'
            || /^(javascript|mailto|tel):/i.test(href)) return;
        var url;
        try { url = new URL(link.href, window.location.href); } catch (e) { return; }
        if (url.origin !== window.location.origin || isDownloadPath(url.pathname)) return;
        // Same page, hash-only change: no navigation happens.
        if (url.pathname === window.location.pathname && url.search === window.location.search) return;
        schedule(url.pathname, link.dataset.loadingLabel);
    });

    document.addEventListener('submit', function (event) {
        // Another script held this submit (chat, flashcards, a
        // confirm dialog): no navigation, no skeleton.
        if (event.defaultPrevented) return;
        var form = event.target;
        if (!(form instanceof HTMLFormElement) || optedOut(form)) return;
        if (form.target === '_blank') return;
        var submitter = event.submitter || null;
        if (submitter && optedOut(submitter)) return;
        var action = form.getAttribute('action') || window.location.pathname;
        var url;
        try { url = new URL(action, window.location.href); } catch (e) { return; }
        if (url.origin !== window.location.origin || isDownloadPath(url.pathname)) return;
        // Demo role entry and other slow posts can name what is
        // loading for screen readers; default stays plain.
        var label = form.dataset.loadingLabel
            || (submitter && submitter.dataset ? submitter.dataset.loadingLabel : null);
        schedule(url.pathname, label);
    });

    // Back/forward-cache restore: never leave a stuck skeleton.
    window.addEventListener('pageshow', hideSkeleton);

    // Images (school photos, carousel slides) shimmer in their
    // reserved box until loaded, instead of a blank grey block.
    document.querySelectorAll('.school-photo img, .school-carousel-slide img').forEach(function (img) {
        if (img.complete && img.naturalWidth > 0) return;
        img.classList.add('skeleton-img');
        var done = function () { img.classList.remove('skeleton-img'); };
        img.addEventListener('load', done, { once: true });
        img.addEventListener('error', done, { once: true });
    });
})();
