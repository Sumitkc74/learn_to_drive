// Sign-in/register dialogs at the end of the page. Native showModal()
// already traps focus inside the dialog and closes on Esc; this adds
// the pieces it leaves to us: closed dialogs are inert (markup ships
// them that way), focus starts on the first field instead of the
// close button, and closing returns focus to the link that opened
// the dialog even when it was clicked with a mouse (which does not
// focus it in every browser) or after switching sign-in <-> register.
const authReturnFocus = new WeakMap();

document.querySelectorAll('.auth-dialog').forEach((dialog) => {
    dialog.addEventListener('close', () => {
        dialog.setAttribute('inert', '');
        const target = authReturnFocus.get(dialog);
        authReturnFocus.delete(dialog);
        if (target && target.isConnected && !target.closest('dialog:not([open])')) {
            target.focus();
        }
    });
});

document.addEventListener('click', (event) => {
    const opener = event.target.closest?.('[data-auth-open]');
    if (opener) {
        const dialog = document.getElementById('auth-' + opener.dataset.authOpen);
        if (!dialog || typeof dialog.showModal !== 'function') return;
        event.preventDefault();
        // Switching dialogs from a link inside the open one keeps the
        // original page link as the place focus returns to.
        const previous = opener.closest('.auth-dialog');
        const returnTo = previous ? authReturnFocus.get(previous) : opener;
        document.querySelectorAll('.auth-dialog[open]').forEach(open => open.close());
        if (returnTo) authReturnFocus.set(dialog, returnTo);
        syncPremiumFlag(dialog, opener);
        dialog.removeAttribute('inert');
        dialog.showModal();
        dialog.querySelector('form input:not([type="hidden"])')?.focus();
    }
    const close = event.target.closest?.('[data-auth-close]');
    if (close) close.closest('dialog')?.close();
});

// Carry a `premium` query param from the clicked link into the dialog's
// form, so signing up from a page that asked to offer Premium (e.g. the
// Premium page) still shows the offer after the modal submit. Without this
// the modal would drop the flag: its form only carries the page's own
// `premium` param, which is normally absent, and the link itself is never
// navigated to because the click is intercepted above.
function syncPremiumFlag(dialog, opener) {
    const form = dialog.querySelector('form');
    if (!form) return;
    let premium = null;
    try {
        premium = new URL(opener.getAttribute('href') || '', window.location.origin).searchParams.get('premium');
    } catch (e) {
        premium = null;
    }
    const input = form.querySelector('input[name="premium"]');
    if (premium) {
        if (input) {
            input.value = premium;
        } else {
            const created = document.createElement('input');
            created.type = 'hidden';
            created.name = 'premium';
            created.value = premium;
            form.prepend(created);
        }
    } else if (input) {
        input.remove();
    }
}
