@auth
<script>
// Spaced review sync: signed-in flashcard marks also go to the
// server queue (1/3/7 days). Guests keep the browser-only marks.
(() => {
  const token = @json(csrf_token());
  const post = (url, body) => fetch(url, {
    method: 'POST', credentials: 'same-origin',
    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': token },
    body: JSON.stringify(body),
  }).catch(() => {});
  document.addEventListener('click', (event) => {
    const button = event.target.closest('[data-mark]');
    const box = button && button.closest('[data-flashcard-mark]');
    if (box) post(@json(route('learn.review.sign', 0)).replace(/0$/, box.dataset.flashcardMark), { state: button.dataset.mark });
  });
  try {
    if (!sessionStorage.getItem('reviewMarksImported')) {
      const marks = JSON.parse(localStorage.getItem('flashcardMarks') || '{}');
      const learning = Object.entries(marks)
        .map(([id, v]) => ({ id: Number(id), state: typeof v === 'string' ? v : v?.state, due: v && typeof v === 'object' ? v.due : null }))
        .filter((m) => m.state === 'learning' && m.id > 0).slice(0, 200);
      if (learning.length) post(@json(route('learn.review.signs.import')), { marks: learning });
      sessionStorage.setItem('reviewMarksImported', '1');
    }
  } catch { /* private mode: server marks still work */ }
})();
</script>
@endauth
