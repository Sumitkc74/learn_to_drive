(() => {
    const flip = card => {
        const flipped = card.classList.toggle('flipped');
        card.querySelectorAll('[data-flip-card]').forEach(b => b.setAttribute('aria-pressed', String(flipped)));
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
    document.addEventListener('keydown', event => {
        if (event.key !== 'Enter' && event.key !== ' ') return;
        const card = event.target.closest ? event.target.closest('.flip-card') : null;
        // Only when the card itself is focused; the button keeps its
        // native Enter/Space behaviour (its click flips once).
        if (!card || event.target !== card) return;
        event.preventDefault();
        flip(card);
    });
})();
