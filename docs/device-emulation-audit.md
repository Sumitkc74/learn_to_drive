# Small-screen device-emulation audit (Slice 1)

Run 25 Dec 2026 against a local seeded instance (SQLite, demo data:
2 schools, no published practice questions) in Chromium device
emulation as a phone substitute. This does **not** replace the
physical-device checklist in
[pwa-offline-physical-checklist.md](pwa-offline-physical-checklist.md).

## Setup

- Viewports 360×740 (DSF 2, Android UA) and 390×844 (DSF 3, iPhone
  UA), `isMobile` + `hasTouch`, touchscreen taps for the nav drawer.
- 13 guest pages per width: home, practice, library, question bank,
  sign flashcards, schools, driving lessons, premium, login,
  register, offline, demo, support.
- Checks: HTTP status, horizontal overflow, visible touch targets
  under 44px, input font size under 16px (iOS focus zoom), viewport
  / theme / manifest / apple-touch meta, manifest + icon fetches,
  service-worker registration and cache contents, offline reload of
  visited cacheable pages vs unvisited pages, drawer tap.
- Durable rerun: `e2e/tests/device-emulation.spec.ts` (11 pages ×
  2 widths + drawer/header + PWA/offline) and
  `backend/tests/Feature/DeviceEmulationAuditTest.php`.

## Findings fixed

1. **Offline cache never populated (serious).** `cacheIfGuestSafe`
   in `backend/public/sw.js` read a clone's text, then cloned the
   original response again for `cache.put`. By then the page was
   consuming the original body, the clone threw "body already
   used", and nothing was stored: after visiting practice, library
   and flashcards online, all three served the offline fallback
   page when offline. Fixed by cloning for the cache before reading
   the body and passing a fresh clone in from the fetch handler;
   cache bumped `learn-to-drive-v3` → `learn-to-drive-v4`. After the
   fix the three pages are in the cache and serve their real
   content offline; unvisited pages (premium, home, schools) still
   show "You are offline."
2. **Nav drawer links invisible in light theme.** The drawer
   background is `#292929` and link colour computed to the same
   `#292929` at both widths; only the yellow Sign in button showed.
   Drawer text is now `#f5f5f5`, and the open-state hamburger (which
   sits over the drawer) is white.
3. **360px header clipped.** Brand text rendered "Learn to Driv"
   and the theme toggle shrank to 35px wide. At ≤380px the logo
   mark yields (wordmark remains) and header controls keep full
   size; at ≤412px header gaps tighten so the 44px bell target does
   not squeeze the brand at 390px (it clipped by 3px). Brand fits
   unclipped at 360/375/390/412px after the fix.
4. **Touch targets under 44px** (both widths): brand 34px tall,
   `.text-link` 23px, directory pills 40px, breadcrumb links 23px,
   school sort link 26px, compare label 23px, terms labels 21/42px,
   bell summary ~32px, checkboxes 13–18px. All now ≥44px tall under
   `@media (pointer:coarse)`; checkboxes/radios are 20px inside
   their 44px labels (the label is the tap target). After the fix,
   zero non-inline sub-44px targets remain on the 13 pages × 2
   widths except the checkbox inputs themselves inside those labels.
5. **PWA install meta gaps.** Added `viewport-fit=cover`,
   `mobile-web-app-capable`, `apple-mobile-web-app-capable`,
   `apple-mobile-web-app-status-bar-style` and
   `apple-mobile-web-app-title`; header respects safe-area insets
   on coarse pointers.

## Verified good

- No horizontal overflow on any of the 13 pages at either width
  (the one off-screen element is the closed language menu's ghost
  layout box in Chromium; it is not visible or tappable).
- No input/select/textarea under 16px font size (no iOS focus zoom).
- Manifest parses with name/short name, `start_url`/`scope` `/`,
  `display: standalone`, theme/background `#292929`; icons
  192/512/maskable-512 are real PNGs of the declared size and fetch
  200; apple-touch-icon is 180×180. Service worker registers,
  activates, controls the page, scope `/`.
- Drawer opens by touchscreen tap (`aria-expanded` flips), links
  48px tall.

## Limits — not proven by emulation

- `beforeinstallprompt` did not fire in headless Chromium despite
  the install criteria above being met (engagement heuristics /
  headless). Install prompt, installed-app launch, maskable-icon
  cropping and home-screen name truncation remain physical-device
  checks. `short_name` "Learn to Drive" (14 chars) may truncate on
  some launchers; left unchanged pending a device check.
- iPhone UA in Chromium is not Safari: iOS install (Share → Add to
  Home Screen), service-worker cache eviction, standalone status
  bar and iOS push are unproven.
- Offline pack JSON caching: the route returns 200 and the SW
  treats it as cacheable, but the first local server (PHP built-in
  without a router) 404'd `.json` paths as static files; with a
  router the pack fetches 200. Its offline serving was not
  separately asserted in the e2e spec.
- Guest pages only, demo seed data: signed-in, premium, booking,
  checkout, chat and admin small-screen layouts were not audited;
  practice had no published questions locally, so the question/
  answer layout at 360px is unproven here.
- Real-device concerns emulation cannot show: notch/gesture-bar
  overlap beyond `viewport-fit=cover`, font rendering of Nepali
  text, touch latency, and behaviour under storage pressure.

## Rerun 26 Dec 2026 (emulation substitute, not physical)

Local seeded SQLite copy, Chromium emulation, durable spec
`e2e/tests/device-emulation.spec.ts` at 360/390px: **5/5 passed**
after two fixes the seeded sample questions exposed (the 25 Dec
seed had no published practice questions, so these were unproven):

1. Practice "Report an issue with this question" links were 20px
   tall (5 on the page). `.report-link` now gets a 44px coarse-
   pointer target, same pattern as `.text-link`.
2. Flashcards "Shuffle" badge link was 26px. `a.badge` likewise.

The PWA test's one-shot service-worker state check flaked on the
transient `activating` state; it now polls for `activated`
(10s), same assertion. Physical Android/iOS install, Safari,
push and cache eviction remain unproven — see limits above.
