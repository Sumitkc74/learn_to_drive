// Adds a show/hide eye button to every password field on the page.
// Drawn SVG icons: open eye = show, slashed eye = hide.
(function () {
    var EYE_OPEN = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>';
    var EYE_CLOSED = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><path d="M9.9 9.9a3 3 0 0 0 4.2 4.2"/><path d="M4 4l16 16"/></svg>';
    var ne = document.documentElement.lang === 'ne';
    var SHOW = ne ? 'पासवर्ड देखाउनुहोस्' : 'Show password';
    var HIDE = ne ? 'पासवर्ड लुकाउनुहोस्' : 'Hide password';
    function enhance(input) {
        if (input.dataset.passwordToggle) return;
        input.dataset.passwordToggle = '1';
        var wrap = document.createElement('span');
        wrap.className = 'password-field';
        input.parentNode.insertBefore(wrap, input);
        wrap.appendChild(input);
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'password-toggle';
        button.setAttribute('aria-label', SHOW);
        button.setAttribute('aria-pressed', 'false');
        button.innerHTML = EYE_OPEN;
        button.addEventListener('click', function () {
            var show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            button.setAttribute('aria-label', show ? HIDE : SHOW);
            button.setAttribute('aria-pressed', show ? 'true' : 'false');
            button.classList.toggle('is-visible', show);
            button.innerHTML = show ? EYE_CLOSED : EYE_OPEN;
            input.focus();
        });
        wrap.appendChild(button);
    }
    function scan() {
        document.querySelectorAll('input[type="password"]').forEach(enhance);
    }
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', scan);
    } else {
        scan();
    }
})();
