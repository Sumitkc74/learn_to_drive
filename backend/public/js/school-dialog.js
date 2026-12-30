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
        const opener = event.target.closest?.('[data-open-school-dialog]');
        if (opener) {
            event.preventDefault();
            openDialog(document.getElementById(opener.dataset.openSchoolDialog), opener);
            return;
        }
        // Section chips (Lessons / Contact) must scroll inside the
        // dialog, not navigate the page behind it.
        const chip = event.target.closest?.('.school-dialog a[href^="#school-"]');
        if (chip) {
            event.preventDefault();
            document.getElementById(chip.getAttribute('href').slice(1))?.scrollIntoView({behavior: 'smooth', block: 'start'});
            return;
        }
        const close = event.target.closest?.('[data-school-close]');
        if (close) {
            close.closest('dialog')?.close();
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
    // Delegated like the dialog handlers above, so it works on the
    // schools page dialogs and the school detail page alike, even
    // if this script ran before the carousel markup existed.
    const carouselGo = (carousel, next) => {
        const track = carousel.querySelector('.school-carousel-track');
        const slides = carousel.querySelectorAll('.school-carousel-slide');
        if (!track || slides.length < 2) return;
        const current = Number(carousel.dataset.carouselIndex || 0);
        slides[current]?.querySelector('video')?.pause();
        const index = (next + slides.length) % slides.length;
        slides.forEach((slide, i) => { slide.inert = i !== index; });
        carousel.dataset.carouselIndex = String(index);
        track.style.transform = 'translateX(-' + (index * 100) + '%)';
        carousel.querySelectorAll('[data-carousel-dot]').forEach((dot, i) => {
            dot.classList.toggle('is-active', i === index);
            if (i === index) dot.setAttribute('aria-current', 'true');
            else dot.removeAttribute('aria-current');
        });
    };
    const carouselStep = (carousel, delta) =>
        carouselGo(carousel, Number(carousel.dataset.carouselIndex || 0) + delta);

    document.addEventListener('click', (event) => {
        const prev = event.target.closest?.('[data-carousel-prev]');
        const next = event.target.closest?.('[data-carousel-next]');
        const dot = event.target.closest?.('[data-carousel-dot]');
        const control = prev || next || dot;
        if (!control) return;
        const carousel = control.closest('[data-school-carousel]');
        if (!carousel) return;
        if (prev) carouselStep(carousel, -1);
        else if (next) carouselStep(carousel, 1);
        else carouselGo(carousel, Number(dot.dataset.carouselDot));
    });
    document.addEventListener('keydown', (event) => {
        if (event.target.closest?.('video')) return;
        if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
        const viewport = event.target.closest?.('.school-carousel-viewport');
        const carousel = viewport?.closest('[data-school-carousel]');
        if (!carousel) return;
        event.preventDefault();
        carouselStep(carousel, event.key === 'ArrowLeft' ? -1 : 1);
    });
    // Swipe: pointer events, ignoring drags that start on controls
    // or video so buttons and video scrubbing keep working.
    let swipeStartX = null;
    let swipeCarousel = null;
    document.addEventListener('pointerdown', (event) => {
        const viewport = event.target.closest?.('.school-carousel-viewport');
        if (!viewport || event.target.closest?.('button, video')) return;
        swipeCarousel = viewport.closest('[data-school-carousel]');
        swipeStartX = event.clientX;
    });
    document.addEventListener('pointercancel', () => {
        swipeStartX = null;
        swipeCarousel = null;
    });
    document.addEventListener('pointerup', (event) => {
        if (swipeStartX === null || !swipeCarousel) return;
        const dx = event.clientX - swipeStartX;
        const carousel = swipeCarousel;
        swipeStartX = null;
        swipeCarousel = null;
        if (Math.abs(dx) > 40) carouselStep(carousel, dx < 0 ? 1 : -1);
    });
    // Stop the browser's native image drag eating the swipe.
    document.addEventListener('dragstart', (event) => {
        if (event.target.closest?.('[data-school-carousel]')) event.preventDefault();
    });
})();
