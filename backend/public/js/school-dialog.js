(() => {
    // School detail dialogs on Find Schools. Follows the same delegated
    // pattern as learner-auth.js: a name button opens its dialog, the
    // close button closes it. Esc is native to <dialog>. Backdrop clicks
    // close too, and focus returns to the name that opened the dialog.
    let lastOpener = null;

    const openDialog = (dialog, opener) => {
        if (!dialog || typeof dialog.showModal !== 'function') return false;
        document.querySelectorAll('.school-dialog[open]').forEach(open => open.close());
        lastOpener = opener || null;
        dialog.showModal();
        return true;
    };

    // Called from map marker popups so a marker opens the same dialog.
    window.openSchoolDialog = (schoolId) => {
        const opener = document.querySelector('[data-open-school-dialog="school-' + schoolId + '"]');
        return openDialog(document.getElementById('school-' + schoolId), opener);
    };

    document.addEventListener('click', (event) => {
        const opener = event.target.closest('[data-open-school-dialog]');
        if (opener) {
            event.preventDefault();
            openDialog(document.getElementById(opener.dataset.openSchoolDialog), opener);
            return;
        }
        // Section chips (Lessons / Contact) must scroll inside the
        // dialog, not navigate the page behind it.
        const chip = event.target.closest('.school-dialog a[href^="#school-"]');
        if (chip) {
            event.preventDefault();
            document.getElementById(chip.getAttribute('href').slice(1))?.scrollIntoView({behavior: 'smooth', block: 'start'});
            return;
        }
        const close = event.target.closest('[data-school-close]');
        if (close) {
            close.closest('dialog').close();
            return;
        }
        // Backdrop click: the click target is the dialog element itself.
        if (event.target instanceof HTMLDialogElement && event.target.classList.contains('school-dialog')) {
            event.target.close();
        }
    });

    // The close event does not bubble, so listen in capture phase.
    document.addEventListener('close', (event) => {
        if (event.target instanceof HTMLDialogElement && event.target.classList.contains('school-dialog') && lastOpener) {
            lastOpener.focus();
            lastOpener = null;
        }
    }, true);

    // School photo carousel: one picture at a time, arrows + dots
    // (chosen dot stretched), keyboard and swipe. Main photo first.
    document.querySelectorAll('[data-school-carousel]').forEach((carousel) => {
        const track = carousel.querySelector('.school-carousel-track');
        const slides = carousel.querySelectorAll('.school-carousel-slide');
        const dots = carousel.querySelectorAll('[data-carousel-dot]');
        if (!track || slides.length < 2) return;
        let index = 0;
        const go = (next) => {
            slides[index].querySelector('video')?.pause();
            index = (next + slides.length) % slides.length;
            track.style.transform = 'translateX(-' + (index * 100) + '%)';
            dots.forEach((dot, i) => {
                dot.classList.toggle('is-active', i === index);
                if (i === index) dot.setAttribute('aria-current', 'true');
                else dot.removeAttribute('aria-current');
            });
        };
        carousel.querySelector('[data-carousel-prev]')?.addEventListener('click', () => go(index - 1));
        carousel.querySelector('[data-carousel-next]')?.addEventListener('click', () => go(index + 1));
        dots.forEach((dot) => dot.addEventListener('click', () => go(Number(dot.dataset.carouselDot))));
        const viewport = carousel.querySelector('.school-carousel-viewport');
        viewport?.addEventListener('keydown', (event) => {
            if (event.key === 'ArrowLeft') { event.preventDefault(); go(index - 1); }
            if (event.key === 'ArrowRight') { event.preventDefault(); go(index + 1); }
        });
        let startX = null;
        viewport?.addEventListener('pointerdown', (event) => { startX = event.clientX; });
        viewport?.addEventListener('pointerup', (event) => {
            if (startX === null) return;
            const dx = event.clientX - startX;
            startX = null;
            if (Math.abs(dx) > 40) go(index + (dx < 0 ? 1 : -1));
        });
    });
})();
