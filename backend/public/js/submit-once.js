// UX extra for duplicate-submission safety: a form marked
// data-submit-once disables its submit buttons after the first
// submit, so a double-click cannot send it twice. The server-side
// idempotency checks remain the real guard (retry after a slow
// response still returns the existing record).
document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form.hasAttribute || !form.hasAttribute('data-submit-once')) return;
    if (form.dataset.submitted) {
        event.preventDefault();
        return;
    }
    form.dataset.submitted = '1';
    form.querySelectorAll('button[type="submit"], button:not([type]), input[type="submit"]')
        .forEach(function (button) { button.disabled = true; });
});
