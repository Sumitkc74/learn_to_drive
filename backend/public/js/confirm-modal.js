// In-page confirmation modal for admin actions, replacing the browser's
// native confirm() popup. A form or its submit button carries
// data-confirm="message" (optionally data-confirm-label="Delete"); the
// submit is held until the admin clicks Confirm in the dialog. Cancel,
// Esc, and backdrop clicks abandon the submit and return focus to the
// button that started it. Without JavaScript the form submits directly,
// so the server-side validation still applies.
(function () {
    var dialog = document.getElementById('ltd-confirm-modal');
    if (!dialog || typeof dialog.showModal !== 'function') return;

    var message = dialog.querySelector('.ltd-confirm-modal__message');
    var accept = dialog.querySelector('[data-confirm-accept]');
    var cancel = dialog.querySelector('[data-confirm-cancel]');
    var pendingForm = null;
    var lastOpener = null;

    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!(form instanceof HTMLFormElement)) return;
        if (form.dataset.confirmApproved === '1') return;

        var submitter = event.submitter || null;
        var text = (submitter && submitter.dataset.confirm) || form.dataset.confirm;
        if (!text) return;

        event.preventDefault();
        pendingForm = form;
        lastOpener = submitter;
        message.textContent = text;
        accept.textContent = (submitter && submitter.dataset.confirmLabel)
            || form.dataset.confirmLabel
            || accept.dataset.defaultLabel
            || 'Confirm';
        dialog.showModal();
        cancel.focus();
    });

    accept.addEventListener('click', function () {
        var form = pendingForm;
        pendingForm = null;
        dialog.close();
        if (form) {
            form.dataset.confirmApproved = '1';
            form.submit();
        }
    });

    cancel.addEventListener('click', function () {
        dialog.close();
    });

    // Backdrop click: the click target is the dialog element itself.
    dialog.addEventListener('click', function (event) {
        if (event.target === dialog) dialog.close();
    });

    dialog.addEventListener('close', function () {
        pendingForm = null;
        if (lastOpener) {
            lastOpener.focus();
            lastOpener = null;
        }
    });
})();
