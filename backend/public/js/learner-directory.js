(() => {
    document.addEventListener('click', async event => {
        const opener = event.target.closest?.('[data-open-dialog]');
        const closer = event.target.closest?.('[data-close-dialog]');
        const share = event.target.closest?.('[data-share-url]');
        if (opener) document.getElementById(opener.dataset.openDialog)?.showModal();
        if (closer) closer.closest('dialog')?.close();
        if (!share) return;

        const url = share.dataset.shareUrl;
        try {
            if (navigator.share) {
                await navigator.share({url});
                return;
            }
            await navigator.clipboard.writeText(url);
            const statusEl = share.closest('.school-profile, .notice-reading')?.querySelector('[role=status]'); if (statusEl) statusEl.textContent = share.dataset.copied;
        } catch (error) {
            if (error.name !== 'AbortError') window.prompt(share.getAttribute('aria-label') || share.textContent.trim(), url);
        }
    });

    const profile = new URLSearchParams(location.search).get('school');
    if (profile && /^\d+$/.test(profile)) window.openSchoolDialog?.(profile);
})();
