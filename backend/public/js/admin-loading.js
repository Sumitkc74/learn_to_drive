// Global loading state for the admin panel: a top progress bar, an
// aria-busy main region, and a plain-English "Loading…" status for
// screen readers whenever the admin follows a same-origin link or
// submits a form (GET filter forms included). Submit buttons get a
// spinner and are disabled so a double-click cannot send a form twice.
//
// What is deliberately skipped, because the page does not unload and
// the bar would otherwise stick forever:
//   - links/forms marked data-no-loading (the opt-out), target=_blank,
//     download links, and file-download paths (…/download, …/template,
//     …-export, …/screenshot);
//   - hash-only, mailto:/tel:/javascript: and cross-origin links, and
//     modified clicks (new tab/window);
//   - submits another script already held with preventDefault — the
//     AJAX admin chat, and confirm-modal.js while its dialog is open.
//     A confirm-held form is remembered: clicking Confirm starts the
//     loading state (confirm-modal then calls form.submit(), which
//     fires no submit event), cancelling leaves the page untouched.
// Restoring from the back/forward cache (pageshow) clears everything,
// so Back never lands on a stuck bar or disabled buttons.
(function () {
    'use strict';

    var bar = document.getElementById('ltd-loading-bar');
    var status = document.getElementById('ltd-loading-status');
    var main = document.getElementById('ltd-main-content');
    if (!bar || !status) return;

    var active = false;
    var skeletonTimer = null;
    var skeletonOverlay = null;
    var pendingConfirm = null; // {form, submitter} held by confirm-modal
    var disabledButtons = [];
    var mirrorInputs = [];

    function isDownloadPath(pathname) {
        return /\/(download|template|screenshot|export)$/.test(pathname)
            || /-export$/.test(pathname);
    }

    function optedOut(element) {
        return element.closest && element.closest('[data-no-loading]') !== null;
    }

    // Skeleton overlay shaped like an admin page (title, stat
    // cards, table rows), shown shortly after a navigation starts
    // so a slow page opens as a skeleton, not only a spinning
    // favicon. It is an overlay: the submitting form stays in the
    // DOM and Back (pageshow) removes it.
    function showSkeleton() {
        if (skeletonOverlay) return;
        var rows = '';
        for (var i = 0; i < 6; i++) {
            rows += '<span class="ltd-skeleton-bar ltd-skeleton-row"></span>';
        }
        skeletonOverlay = document.createElement('div');
        skeletonOverlay.className = 'ltd-skeleton-overlay';
        skeletonOverlay.id = 'ltd-skeleton-overlay';
        skeletonOverlay.setAttribute('aria-hidden', 'true');
        skeletonOverlay.innerHTML = '<div class="ltd-skeleton-page">'
            + '<span class="ltd-skeleton-bar ltd-skeleton-title"></span>'
            + '<div class="ltd-skeleton-cards">'
            + '<span class="ltd-skeleton-bar ltd-skeleton-card"></span>'.repeat(4)
            + '</div><div class="ltd-skeleton-table">' + rows + '</div></div>';
        document.body.appendChild(skeletonOverlay);
    }

    function start() {
        if (active) return;
        active = true;
        bar.classList.add('is-active');
        bar.removeAttribute('aria-hidden');
        if (main) main.setAttribute('aria-busy', 'true');
        status.textContent = 'Loading…';
        skeletonTimer = setTimeout(showSkeleton, 120);
    }

    function stop() {
        active = false;
        if (skeletonTimer) { clearTimeout(skeletonTimer); skeletonTimer = null; }
        if (skeletonOverlay) { skeletonOverlay.remove(); skeletonOverlay = null; }
        pendingConfirm = null;
        bar.classList.remove('is-active');
        bar.setAttribute('aria-hidden', 'true');
        if (main) main.removeAttribute('aria-busy');
        status.textContent = '';
        disabledButtons.forEach(function (button) {
            button.disabled = false;
            var spinner = button.querySelector('.ltd-loading-spinner');
            if (spinner) spinner.remove();
            button.classList.remove('is-loading');
        });
        disabledButtons = [];
        mirrorInputs.forEach(function (input) { input.remove(); });
        mirrorInputs = [];
    }

    // Spinner + disabled on the submitter (every other submit button in
    // the form is disabled too, so a second action cannot race the
    // first). A button another script already disabled/relabelled
    // (add-form "Saving…", the OCR form) is left exactly as it is.
    function markSubmitting(form, submitter) {
        var buttons = form.querySelectorAll(
            'button[type="submit"], button:not([type]), input[type="submit"]');
        buttons.forEach(function (button) {
            if (button.disabled) return;
            button.disabled = true;
            disabledButtons.push(button);
        });
        var target = submitter && submitter.tagName === 'BUTTON' ? submitter : null;
        if (target && disabledButtons.indexOf(target) !== -1
            && !target.querySelector('.ltd-loading-spinner, .fa-spinner')) {
            var spinner = document.createElement('span');
            spinner.className = 'ltd-loading-spinner';
            spinner.setAttribute('aria-hidden', 'true');
            target.insertBefore(spinner, target.firstChild);
            target.classList.add('is-loading');
        }
        // Disabling the submitter must not drop its name/value (several
        // forms branch on it, e.g. action=approve): mirror it in a
        // hidden field with the same value.
        if (submitter && submitter.name) {
            var mirror = document.createElement('input');
            mirror.type = 'hidden';
            mirror.name = submitter.name;
            mirror.value = submitter.value || '';
            form.appendChild(mirror);
            mirrorInputs.push(mirror);
        }
    }

    document.addEventListener('click', function (event) {
        // Confirm-modal's Confirm button: the held form is about to
        // submit via form.submit() (no submit event), so start here.
        var accept = event.target.closest
            ? event.target.closest('[data-confirm-accept]') : null;
        if (accept) {
            if (pendingConfirm) {
                start();
                markSubmitting(pendingConfirm.form, pendingConfirm.submitter);
                pendingConfirm = null;
            }
            return;
        }
        if (event.target.closest && event.target.closest('[data-confirm-cancel]')) {
            pendingConfirm = null;
            return;
        }

        if (event.defaultPrevented || event.button !== 0
            || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        var link = event.target.closest ? event.target.closest('a[href]') : null;
        if (!link || optedOut(link)) return;
        if (link.target === '_blank' || link.hasAttribute('download')) return;
        if (link.hasAttribute('data-toggle') || link.hasAttribute('data-bs-toggle')) return;
        var href = link.getAttribute('href') || '';
        if (href === '' || href.charAt(0) === '#'
            || /^(javascript|mailto|tel):/i.test(href)) return;
        var url;
        try { url = new URL(link.href, window.location.href); } catch (e) { return; }
        if (url.origin !== window.location.origin) return;
        if (isDownloadPath(url.pathname)) return;
        // Same page, hash-only change: no navigation happens.
        if (url.pathname === window.location.pathname
            && url.search === window.location.search) return;
        start();
    });

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement) || optedOut(form)) return;
        if (form.target === '_blank') return;
        var submitter = event.submitter || null;
        if (submitter && optedOut(submitter)) return;

        if (event.defaultPrevented) {
            // Held by confirm-modal: remember it so Confirm can start
            // the loading state. Anything else (the AJAX admin chat)
            // is not a page navigation and is left alone.
            var confirmText = (submitter && submitter.dataset.confirm)
                || form.dataset.confirm;
            if (confirmText && form.dataset.confirmApproved !== '1') {
                pendingConfirm = { form: form, submitter: submitter };
            }
            return;
        }

        var action = form.getAttribute('action') || window.location.pathname;
        var url;
        try { url = new URL(action, window.location.href); } catch (e) { return; }
        if (url.origin !== window.location.origin) return;
        if (isDownloadPath(url.pathname)) return;

        start();
        markSubmitting(form, submitter);
    });

    // Back/forward-cache restore (and any fresh show): never leave a
    // stuck bar, aria-busy, or disabled submit buttons behind.
    window.addEventListener('pageshow', stop);
})();
