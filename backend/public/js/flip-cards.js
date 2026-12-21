(() => {
    document.addEventListener('click', event => {
        const button = event.target.closest('[data-flip-card]');
        if (!button) return;
        const card = button.closest('.flip-card');
        if (!card) return;
        const flipped = card.classList.toggle('flipped');
        card.querySelectorAll('[data-flip-card]').forEach(b => b.setAttribute('aria-pressed', String(flipped)));
    });
})();
