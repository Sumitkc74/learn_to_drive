// Skeleton loading for slow server-rendered pages.
//
// The schools page can take seconds to first byte on the small
// production instance, and until the response arrives the browser
// keeps showing the previous page with no feedback. When a visitor
// follows a link to the schools list or a school page (or submits
// the directory search), swap the main content for a skeleton in
// the same layout immediately; the real page replaces it when it
// loads. Restored from the back/forward cache, the original
// content comes back (pageshow), so Back never lands on a skeleton.
(function () {
    'use strict';

    var main = document.getElementById('main');
    if (!main) return;

    function isSchoolPath(pathname) {
        return pathname === '/learn/schools' || pathname.indexOf('/learn/schools/') === 0;
    }

    function bar(cls) {
        return '<span class="skeleton-bar ' + cls + '"></span>';
    }

    function card() {
        return '<div class="skeleton-card"><span class="skeleton-photo"></span><span class="skeleton-lines">'
            + bar('w-60') + bar('w-40') + bar('w-80') + '</span></div>';
    }

    function showSkeleton(detail) {
        if (main.dataset.skeletonShown) return;
        main.dataset.skeletonShown = '1';
        main.setAttribute('aria-busy', 'true');
        var html = '<section class="directory skeleton-page" role="status" aria-label="Loading">'
            + bar('skeleton-title') + bar('skeleton-subtitle');
        if (detail) {
            html += '<div class="skeleton-detail"><span class="skeleton-photo skeleton-photo-large"></span>'
                + '<span class="skeleton-lines">' + bar('w-60') + bar('w-40') + bar('w-80') + bar('w-60') + '</span></div>';
        } else {
            html += '<div class="skeleton-search"></div>';
            for (var i = 0; i < 4; i++) html += card();
        }
        html += '</section>';
        // Keep the original nodes so a bfcache restore can put the
        // real page back exactly as it was.
        var stash = document.createElement('div');
        stash.hidden = true;
        stash.id = 'skeleton-stash';
        while (main.firstChild) stash.appendChild(main.firstChild);
        main.innerHTML = html;
        main.appendChild(stash);
        window.scrollTo(0, 0);
    }

    function hideSkeleton() {
        var stash = document.getElementById('skeleton-stash');
        if (!stash) return;
        delete main.dataset.skeletonShown;
        main.removeAttribute('aria-busy');
        main.innerHTML = '';
        while (stash.firstChild) main.appendChild(stash.firstChild);
        stash.remove();
    }

    document.addEventListener('click', function (event) {
        if (event.defaultPrevented || event.button !== 0
            || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        var link = event.target.closest ? event.target.closest('a[href]') : null;
        if (!link || link.target === '_blank' || link.hasAttribute('download')) return;
        var url;
        try { url = new URL(link.href, window.location.href); } catch (e) { return; }
        if (url.origin !== window.location.origin || !isSchoolPath(url.pathname)) return;
        // Same page, hash-only change: no navigation happens.
        if (url.pathname === window.location.pathname && url.search === window.location.search) return;
        showSkeleton(url.pathname !== '/learn/schools');
    });

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form || (form.method || 'get').toLowerCase() !== 'get') return;
        var action = form.getAttribute('action') || window.location.pathname;
        var url;
        try { url = new URL(action, window.location.href); } catch (e) { return; }
        if (url.origin === window.location.origin && isSchoolPath(url.pathname)) {
            showSkeleton(false);
        }
    });

    window.addEventListener('pageshow', function (event) {
        if (event.persisted) hideSkeleton();
    });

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
