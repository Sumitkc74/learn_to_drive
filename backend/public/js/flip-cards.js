(() => {
    // The hidden face must not leak to screen readers or keyboard:
    // it is inert + aria-hidden until the card is flipped. Set from
    // JS so the answer stays reachable when JS is off. The flip
    // button is the card's only tab stop.
    const sync = card => {
        const flipped = card.classList.contains('flipped');
        const front = card.querySelector('.flip-front');
        const back = card.querySelector('.flip-back');
        if (front) {
            front.toggleAttribute('inert', flipped);
            if (flipped) front.setAttribute('aria-hidden', 'true');
            else front.removeAttribute('aria-hidden');
        }
        if (back) {
            back.toggleAttribute('inert', !flipped);
            if (!flipped) back.setAttribute('aria-hidden', 'true');
            else back.removeAttribute('aria-hidden');
        }
        card.querySelectorAll('[data-flip-card]').forEach(b => b.setAttribute('aria-pressed', String(flipped)));
    };
    document.querySelectorAll('.flip-card').forEach(sync);

    const flip = card => {
        const hadFocus = card.contains(document.activeElement);
        card.classList.toggle('flipped');
        sync(card);
        // Keep focus on the now-visible flip button instead of
        // dropping it to the page when its face becomes inert.
        if (hadFocus) {
            const visible = card.classList.contains('flipped')
                ? card.querySelector('.flip-back [data-flip-card]')
                : card.querySelector('.flip-front [data-flip-card]');
            visible?.focus();
        }
    };
    document.addEventListener('click', event => {
        const card = event.target.closest('.flip-card');
        if (!card) return;
        // Clicking anywhere on the card flips it, except other interactive
        // elements inside it (the flip button itself still flips).
        if (event.target.closest('a, input, select, textarea, summary, details')) return;
        if (event.target.closest('button') && !event.target.closest('[data-flip-card]')) return;
        if (window.getSelection && String(window.getSelection())) return;
        flip(card);
    });
})();
