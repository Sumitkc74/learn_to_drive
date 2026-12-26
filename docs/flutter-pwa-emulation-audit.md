# Flutter / PWA emulation audit (Slice C)

Run 25 Dec 2026, local build only. This is the **emulation/static**
counterpart to the physical checklists
([flutter-physical-device-checklist.md](flutter-physical-device-checklist.md),
[pwa-offline-physical-checklist.md](pwa-offline-physical-checklist.md))
and the browser device-emulation run in
[device-emulation-audit.md](device-emulation-audit.md). No physical
Android/iOS device, no macOS/Xcode host and no Flutter SDK were
available in this VM (`flutter`/`dart` not installed), so nothing
here is a device result.

## PWA (web) — verified in source + existing emulation

- Manifest `backend/public/manifest.webmanifest`: name/short name
  "Learn to Drive", `id`/`start_url`/`scope` `/`, `display:
  standalone`, theme/background `#292929`, `lang: en`, icons
  192/512/maskable-512 PNG + SVG. Learner layout adds
  `viewport-fit=cover`, mobile/apple web-app-capable meta,
  apple-touch-icon 180×180, theme-color, and registers `/sw.js`.
- Service worker cache `learn-to-drive-v4`; precaches learner CSS,
  logo, `/learn/offline`; network-first navigations; only
  `/learn/practice`, `/learn/library`, `/learn/sign-flashcards` and
  `/learn/offline-pack.json` may be stored, and only with no
  signed-in markers, so personal HTML is never cached. The
  clone-after-read bug that left every cacheable page uncached was
  found by emulation and fixed (see device-emulation audit);
  `e2e/tests/device-emulation.spec.ts` (360/390px, touch, offline)
  plus `PwaOfflinePackTest`, `GuestReportOfflineA11yPwaTest` and
  `PwaOfflineSliceDTest` pin the behaviour.
- Not proven by emulation: install prompt (did not fire in headless
  Chromium), installed launch, maskable cropping, iOS Safari
  install/cache eviction/push, storage-pressure behaviour. All stay
  on the physical checklist — **human-blocked on a real phone**.

## Flutter — static audit (no SDK, so no analyze/test run here)

Audited `mobile/lib` source directly:

- **Icon-button labels (fixed).** 17 `IconButton`s; 10 had no
  `tooltip`, which is the button's screen-reader label in Flutter —
  TalkBack/VoiceOver would announce only "button". Added translated
  tooltips: Open PDF (exam information, reading materials), Try
  again (mock-exam answers), Search (parity + 2 in resources),
  Download (PDF reader), Notifications, Back (app bar), and a
  state-aware Show/Hide password on the password field (which also
  needed the missing `get` import for `.tr`). New Nepali keys added
  to `mobile/assets/i18n/ne.json` (Back, Download, Open PDF, Try
  again, Show/Hide password — draft translations, native-speaker
  review pending like the rest).
- **Live regions:** exactly one `Semantics(liveRegion: true)` in the
  app (practice status). Loading/error states elsewhere are visual
  only; a screen-reader pass on device should check whether
  spinners and error text announce. Not changed blind — needs
  TalkBack/VoiceOver to judge, so it is listed, not claimed fixed.
- **Text scaling:** no `textScaler`/`TextScaler` overrides in
  `mobile/lib` (good: system font size is respected by default),
  but fixed-height layouts at 1.3–2.0× scale are unproven without
  running the app; `mobile/test/responsive_layout_test.dart` covers
  widths, not font scale. Physical/emulator check remains.
- Existing `mobile/test/` (11 files) could not be re-run here (no
  Flutter SDK); last recorded run is in
  [mobile-toolchain.md](mobile-toolchain.md) and ages. A PHP test
  (`SliceCValidationPacketTest`) now pins the tooltip invariant
  statically so a new unlabeled `IconButton` fails CI even where
  Flutter is absent — a source check, not a substitute for
  `flutter analyze`/`flutter test` on a machine with the SDK.

## Blocked / not claimed

Physical Android run, iOS build, store submission, PWA install on
hardware, TalkBack/VoiceOver passes, large-font layout proof.
Emulation + static audit found and fixed real defects (offline
cache, unlabeled buttons); they do not prove what a phone does.
