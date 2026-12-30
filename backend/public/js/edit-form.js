// Only record editors opt in. Searches, payments and timed practice have
// different navigation and submission rules.
(() => {
    const forms = document.querySelectorAll('form[data-edit-form], form[data-add-form]');
    const dirty = new Set();
    const warn = event => {
        event.preventDefault();
        event.returnValue = true;
    };
    const update = (form, changed) => {
        if (changed) dirty.add(form);
        else dirty.delete(form);
        if (dirty.size) window.addEventListener('beforeunload', warn);
        else window.removeEventListener('beforeunload', warn);
    };
    const value = field => {
        if (field.type === 'checkbox' || field.type === 'radio') return field.checked;
        if (field.type === 'file') return field.files.length;
        if (field.selectedOptions && field.multiple) return JSON.stringify([...field.selectedOptions].map(o => o.value));
        return field.value;
    };

    forms.forEach(form => {
        const fields = [...form.querySelectorAll('input:not([type=hidden]), select, textarea')];
        fields.forEach(field => {
            if (!field.willValidate || !field.required) return;
            const label = field.labels?.[0];
            if (label && !label.querySelector('.required-mark') && !label.textContent.includes('*')) {
                const mark = document.createElement('span');
                mark.className = 'required-mark';
                mark.setAttribute('aria-hidden', 'true');
                mark.textContent = '* ';
                label.prepend(mark);
            }
        });
        const initial = new Map(fields.map(field => [field, value(field)]));
        const check = () => update(form, fields.some(field => initial.get(field) !== value(field)));
        form.addEventListener('input', check);
        form.addEventListener('change', check);
        form.addEventListener('reset', () => queueMicrotask(check));
        window.addEventListener('submit', event => {
            if (event.target !== form) return;
            // Let validation and confirmation handlers finish first.
            queueMicrotask(() => {
                if (!event.defaultPrevented) update(form, false);
            });
        });
        window.addEventListener('pageshow', check);
    });
})();
