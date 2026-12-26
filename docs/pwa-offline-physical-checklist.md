# PWA / offline physical-device checklist (item 12)

Status: server-side behaviour is tested; **install and offline
behaviour on a real phone is blocked** — no physical Android/iOS
device was available (checked 25 Dec 2026). Work this list on a real
phone against the HTTPS production site (service workers and install
prompts require a secure context; localhost is the only exception).

## What the code does (verified in source)

- Manifest: `backend/public/manifest.webmanifest` — name/short name,
  `start_url` and `scope` `/`, `display: standalone`, theme/background
  `#292929`, PNG icons 192/512 plus a maskable 512, `lang: en`.
  The learner layout links the manifest, theme-color and the 180×180
  apple-touch-icon, and registers `/sw.js` on window load.
- Service worker: `backend/public/sw.js`, cache `learn-to-drive-v4`.
  Precaches `/css/learner.css`, `/dist/img/logo.svg`, `/learn/offline`.
  Network-first for navigations; only `/learn/practice`,
  `/learn/library`, `/learn/sign-flashcards` and
  `/learn/offline-pack.json` may be stored, and only when the response
  shows no signed-in markers (`Sign out`, `My account`, `demo-student`,
  `@example`), so personal HTML is never cached. Same-origin GET only.
  Offline navigation falls back to the cached page, else
  `/learn/offline`. Static assets are cache-first. Old caches are
  deleted on activate. Push notifications open the payload URL
  (default `/learn/notifications`).
- Offline pack: `Learner\OfflinePackController` — public content only
  (published questions, signs, notices; same file for guests and
  signed-in learners), content version + generation date, sign
  diagrams embedded as deduped base64 data URIs with size caps,
  image-dependent questions excluded when their diagram cannot embed.
  The HTML pack is self-contained (no external requests), keeps quiz
  progress in its own browser storage keyed by pack version, and
  exports/imports progress as a small JSON file. Signed-in progress
  sync endpoints exist under `/learn/offline-progress` (auth required).

Device-emulation evidence (360/390px, touch, offline) is in
[device-emulation-audit.md](device-emulation-audit.md); it found and
fixed a clone-after-read bug that had left every cacheable page
uncached. It is a phone substitute, not hardware proof.

## Automated tests covering this

- `PwaOfflinePackTest` — manifest installability fields, real icon
  files/sizes, Apache `/icons/` alias guard, SW registration, pack
  no-personal-data, imageless-question exclusion, diagram dedupe and
  exclusion.
- `GuestReportOfflineA11yPwaTest` — pack loads no external resources,
  apple-touch-icon, SW activate/skipWaiting/clients.claim, same-origin
  GET guard, offline fallback precached and served, cache versioning.
- `PwaOfflineSliceDTest` (added 25 Dec 2026) — exact SW cache lists,
  guest-safety markers present in the guard, cacheable pages serve
  marker-free guest HTML while the signed-in page carries a marker,
  push/notificationclick handlers, offline page version/counts and
  both download links, pack progress tools (export/import/restart,
  version-keyed storage, plain-English rejection of foreign files),
  manifest identity consistency.

## Physical checklist — Android (Chrome)

- [ ] Record device, Android and Chrome versions, site URL, date.
- [ ] Install prompt appears (or ⋮ → Install app); installed app
      opens standalone with the correct icon (check maskable cropping)
      and theme colour; no browser chrome.
- [ ] Visit practice, library, flashcards and download the offline
      pack while online; enable aeroplane mode; each cached page
      still opens; an unvisited page shows "You are offline." with
      the pack download section.
- [ ] Sign in, visit practice, sign out, go offline: the cached
      practice page must be the guest version (no account details).
      Repeat on a shared-device basis: nothing personal visible.
- [ ] Downloaded HTML pack opens from Files/Downloads with no
      internet; quiz, signs and notices render with diagrams;
      progress survives closing and reopening the file; export then
      import on a second device/browser continues the quiz.
- [ ] Update flow: after a deploy that bumps the SW cache version,
      reopening the installed app picks up new pages (no stale shell).
- [ ] Push: subscribe, receive a notification, tap it — the right
      page opens and an already-open window is reused.
- [ ] Storage pressure: browser site-data usage is reasonable; clearing
      site data removes the cache and the app still works online.

## Physical checklist — iOS (Safari)

- [ ] Record device, iOS and Safari versions, site URL, date.
- [ ] Share → Add to Home Screen; icon is the apple-touch-icon (not a
      screenshot), name is "Learn to Drive", opens standalone.
- [ ] Same offline pass as Android. Note iOS evicts service-worker
      caches more aggressively and historically limits background
      behaviour: record what actually survives a day and a reboot.
- [ ] Downloaded HTML pack: confirm how iOS Files/Safari opens it and
      whether progress storage persists there; if not, the JSON pack
      plus in-app practice is the fallback — record the real result,
      do not assume parity with Android.
- [ ] Push on iOS requires the installed PWA (iOS 16.4+): subscribe
      from the installed app, receive and tap a notification.

## Blocked / not claimed

- Installability prompts, cache eviction, push delivery and the
  downloaded-file experience are **not verified on hardware**. The
  tests prove what the server sends and what the SW code says; only a
  phone proves what the browser does with it.
