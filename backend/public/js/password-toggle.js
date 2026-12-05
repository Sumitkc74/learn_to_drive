// Adds a show/hide eye button to every password field on the page.
(function () {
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
        button.setAttribute('aria-label', 'Show password');
        button.setAttribute('aria-pressed', 'false');
        button.textContent = '👁';
        button.addEventListener('click', function () {
            var show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            button.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            button.setAttribute('aria-pressed', show ? 'true' : 'false');
            button.classList.toggle('is-visible', show);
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
