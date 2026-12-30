(() => {
  'use strict';

  // Progressive enhancement for sign flashcards: every link and form
  // below works as a normal page load without this script. With it,
  // next/previous/category/mode swap just the card (the server
  // returns the card partial for X-Flashcard-Fragment requests) and
  // the reverse-mode answer is checked in place.
  const live = document.querySelector('[data-flashcard-live]');
  const cache = new Map();
  let navigating = false;

  const readMarks = () => {
    try { return JSON.parse(localStorage.getItem('flashcardMarks') || '{}'); } catch { return {}; }
  };
  const stateOf = (value) => (typeof value === 'string' ? value : value?.state);

  function bindMarks(card) {
    const box = card.querySelector('[data-flashcard-mark]');
    if (!box) return;
    const id = box.dataset.flashcardMark;
    const summary = box.querySelector('[data-mark-summary]');
    const render = () => {
      const marks = readMarks();
      const values = Object.values(marks);
      const known = values.filter((v) => stateOf(v) === 'known').length;
      const learning = values.filter((v) => stateOf(v) === 'learning').length;
      const due = values.filter((v) => v && typeof v === 'object' && v.due <= Date.now()).length;
      if (summary) {
        summary.textContent = known + learning
          ? summary.dataset.knownTemplate.replace(':count', known) + ' · '
            + summary.dataset.learningTemplate.replace(':count', learning)
            + (due ? ' · ' + summary.dataset.dueTemplate.replace(':count', due) : '')
          : '';
      }
      box.querySelectorAll('[data-mark]').forEach((button) => {
        button.setAttribute('aria-pressed', stateOf(marks[id]) === button.dataset.mark ? 'true' : 'false');
      });
    };
    box.querySelectorAll('[data-mark]').forEach((button) => button.addEventListener('click', () => {
      const marks = readMarks();
      const prev = marks[id] && typeof marks[id] === 'object' ? marks[id] : { interval: 1 };
      const interval = button.dataset.mark === 'known' ? Math.min(30, (prev.interval || 1) * 2) : 1;
      marks[id] = { state: button.dataset.mark, interval, due: Date.now() + interval * 86400000 };
      try { localStorage.setItem('flashcardMarks', JSON.stringify(marks)); } catch { /* private mode */ }
      render();
    }));
    render();

    const revise = card.querySelector('[data-revise-learning]');
    const learningIds = Object.entries(readMarks())
      .filter(([, v]) => stateOf(v) === 'learning' || (v && typeof v === 'object' && v.due <= Date.now()))
      .map(([key]) => key);
    if (revise && learningIds.length && !new URLSearchParams(location.search).has('ids')) {
      const params = new URLSearchParams({ ids: learningIds.join(',') });
      const mode = new URLSearchParams(location.search).get('mode');
      if (mode) params.set('mode', mode);
      revise.href = location.pathname + '?' + params.toString();
      revise.hidden = false;
    }

    const summaryEl = card.querySelector('[data-flashcard-summary]');
    if (summaryEl && summary) {
      const marks = readMarks();
      const known = Object.values(marks).filter((v) => stateOf(v) === 'known').length;
      const learning = Object.values(marks).filter((v) => stateOf(v) === 'learning').length;
      if (known + learning) {
        summaryEl.textContent += ' ' + summary.dataset.knownTemplate.replace(':count', known)
          + ' · ' + summary.dataset.learningTemplate.replace(':count', learning) + '.';
      }
    }
  }

  function bindReverse(card) {
    const form = card.querySelector('[data-reverse-form]');
    if (!form) return;
    form.addEventListener('submit', (event) => {
      const picked = form.querySelector('input[name="choice"]:checked');
      if (!picked) return; // native required validation still runs
      event.preventDefault();
      const correctId = form.dataset.correctId;
      let correctName = '';
      form.querySelectorAll('.flashcard-choice').forEach((label) => {
        const input = label.querySelector('input[name="choice"]');
        const isCorrect = input.value === correctId;
        if (isCorrect) correctName = label.querySelector('span')?.textContent.trim() || '';
        label.classList.toggle('correct', isCorrect);
        label.classList.toggle('incorrect', input.checked && !isCorrect);
      });
      const feedback = form.querySelector('[data-reverse-feedback]');
      if (feedback) {
        const template = picked.value === correctId ? form.dataset.correctTemplate : form.dataset.wrongTemplate;
        feedback.textContent = template.replace(':name', correctName);
        feedback.hidden = false;
      }
      // Keep the checked answer in the URL so a reload or shared
      // link shows the same feedback the no-JS submit would.
      const url = new URL(location.href);
      url.searchParams.set('choice', picked.value);
      history.replaceState(null, '', url);
    });
  }

  function fetchCard(url) {
    if (!cache.has(url)) {
      cache.set(url, fetch(url, {
        headers: { 'X-Flashcard-Fragment': '1' },
        credentials: 'same-origin',
      }).then(async (response) => {
        if (!response.ok) throw new Error('flashcard fetch failed');
        return { html: await response.text(), finalUrl: response.url || url };
      }));
      // A failed prefetch must not poison the click that follows.
      cache.get(url).catch(() => cache.delete(url));
    }
    return cache.get(url);
  }

  async function go(url, push) {
    if (navigating) return;
    navigating = true;
    const current = document.querySelector('[data-flashcard-card]');
    try {
      // Shuffle redirects to a random card: never serve it from the
      // prefetch cache or the same "random" card repeats.
      const isShuffle = new URL(url, location.href).searchParams.has('shuffle');
      const { html, finalUrl } = isShuffle
        ? await fetch(url, { headers: { 'X-Flashcard-Fragment': '1' }, credentials: 'same-origin' })
          .then(async (response) => {
            if (!response.ok) throw new Error('flashcard fetch failed');
            return { html: await response.text(), finalUrl: response.url || url };
          })
        : await fetchCard(url);
      const next = new DOMParser().parseFromString(html, 'text/html')
        .querySelector('[data-flashcard-card]');
      if (!next || !current) throw new Error('no card in response');
      current.replaceWith(document.importNode(next, true));
      const card = document.querySelector('[data-flashcard-card]');
      bind(card);
      if (push) history.pushState(null, '', finalUrl);
      if (live) live.textContent = card.querySelector('[data-flashcard-position]')?.textContent.trim() || '';
      card.focus({ preventScroll: true });
    } catch {
      // Any failure falls back to the plain page load the link
      // would have done without JS.
      location.assign(url);
    } finally {
      navigating = false;
    }
  }

  function bindNav(card) {
    card.querySelectorAll('[data-flashcard-nav]').forEach((link) => {
      link.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0
          || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const url = new URL(link.href, location.href);
        if (url.origin !== location.origin) return;
        event.preventDefault();
        go(url.href, true);
      });
    });
    // Prefetch the next card so "Next sign" swaps instantly.
    const nextLink = [...card.querySelectorAll('[data-flashcard-nav]')]
      .find((link) => new URL(link.href, location.href).searchParams.get('page')
        && Number(new URL(link.href, location.href).searchParams.get('page'))
          > Number(new URLSearchParams(location.search).get('page') || 1));
    if (nextLink) {
      const prefetch = () => fetchCard(nextLink.href).catch(() => {});
      if ('requestIdleCallback' in window) requestIdleCallback(prefetch);
      else setTimeout(prefetch, 300);
    }
  }

  function bind(card) {
    if (!card || card.dataset.flashcardBound) return;
    card.dataset.flashcardBound = '1';
    bindMarks(card);
    bindReverse(card);
    bindNav(card);
  }

  bind(document.querySelector('[data-flashcard-card]'));
  window.addEventListener('popstate', () => {
    if (document.querySelector('[data-flashcard-card]')) go(location.href, false);
  });
})();
