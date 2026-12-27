# Screen-reader / accessibility audit (Slice C)

Run 25 Dec 2026 against the learner web views and Flutter source,
local build only. **No screen reader was run** — no NVDA/JAWS/
VoiceOver/TalkBack session happened, and no disabled user tested
this. Findings are markup/semantics level: what a screen reader
would be given, checked in code. A real assistive-technology pass
remains human-blocked.

## Already in place (verified in source)

- Skip-to-content link, `main` landmark, labelled main nav,
  `aria-current="page"` on active nav, `lang` on `<html>` following
  the EN/NE switch, per-locale `lang` + `aria-pressed` on language
  buttons.
- Focus visible: 3px outline on links/buttons/inputs/selects/
  textareas/summaries; `prefers-reduced-motion` disables
  transitions/animations; touch targets ≥44px on coarse pointers
  (device-emulation audit).
- Live regions where they matter: flash success `role="status"`,
  errors `role="alert"`, practice draft/answer summary
  `role="status"`, countdown `role="timer"` (does not chatter),
  chat log `role="log" aria-live="polite"`, school result count and
  copy-link status `role="status"`.
- Dialogs use native `<dialog>` with `aria-labelledby`; repeated
  controls were disambiguated in the persona review (school name /
  question number in aria-labels, ✓/— given text meaning).
- All learner `<img>` carry `alt` (decorative logo `alt=""` beside
  the brand text); no `target="_blank"` without `rel="noopener"`.

## Findings fixed in this slice

1. **Payment-gateway selects had no label** (bookings page, receipt
   page ×2): a screen reader announced an unnamed combobox whose
   options are just "Khalti/eSewa". Added
   `aria-label="Payment method"` (translated; Nepali key added).
   Every other learner `<select>` was already wrapped in a
   `<label>` or aria-labelled — checked all of them.
2. **Unread-notification count was invisible to screen readers.**
   The bell `<summary aria-label="Notifications">` overrides its
   contents, so the badge number was never announced. The label now
   appends "— N unread notification(s)" (trans_choice, Nepali key
   added) when the count is above zero.
3. **Theme toggle state** was set by JS (`aria-pressed`) only after
   DOMContentLoaded; the initial HTML now carries
   `aria-pressed="false"` so the toggle state exists before/without
   the script running.
4. **Flutter icon buttons**: 10 of 17 had no tooltip (their
   screen-reader label). Fixed with translated tooltips — detail in
   [flutter-pwa-emulation-audit.md](flutter-pwa-emulation-audit.md).

## Not fixed / needs a human with assistive tech

- Actual NVDA/VoiceOver/TalkBack walkthroughs (heading order in
  practice, table reading in compare view, dialog focus return,
  drawer behaviour) — markup looks right; only a reader session
  proves the experience.
- Colour contrast was audited in earlier slices (muted text
  darkened to `#58616e`); no new contrast measurement was run here,
  and dark-theme pairs were not re-measured in this slice.
- Nepali screen-reader pronunciation/voice availability is a
  device/OS question no code change settles.
- Flutter live-region coverage (one `liveRegion` in the app) and
  large-text layout — listed in the Flutter audit, not claimed.

Tests: `SliceCValidationPacketTest` pins the gateway labels, bell
count label, theme `aria-pressed`, and the Flutter tooltip
invariant; existing `GuestReportOfflineA11yPwaTest`,
`PersonaUsabilityReviewTest` and `AdminAccessibilityTest` cover
the earlier a11y work.

## Rerun 26 Dec 2026 (markup substitute, no screen reader run)

New durable scanner `scripts/a11y-markup-audit.py` checks all
202 Blade files: image alt, link/button accessible names, form
control labels, video labels, positive tabindex, in-file heading
skips. First run found, and this slice fixed:

1. School partner page: decline-reason input was placeholder-only,
   learning-progress-privacy select unlabelled, gallery video
   unnamed — all now `aria-label` (Nepali keys added for the two
   new strings; native-speaker pass still owed).
2. Learner school carousel video unnamed — labelled.
3. Admin empty states (audit log, notices trash, questions trash)
   skipped h2→h4 — now `h3` with the `h4` class, same visual size.

After fixes: **202 files, 0 findings**. Pinned by
`PostgresProofA11yTest`. Still not proven: any NVDA/JAWS/
VoiceOver/TalkBack session, focus order/return in dialogs,
contrast re-measurement, Nepali voice pronunciation.

## Rerun 27 Dec 2026 (markup fixes, still no screen reader run)

Fixed in code, pinned by `ScreenReaderAuditTest`:

1. Flip cards: hidden face no longer leaks — JS sets `inert` +
   `aria-hidden` on the hidden face (answer stays reachable with JS
   off), card `tabindex` removed so the flip button is the only tab
   stop, buttons/alts numbered per card, focus moves to the
   now-visible flip button after flipping.
2. `aria-current="true"` on view/category chips is now
   `aria-current="page"`; language buttons use `aria-current`
   instead of `aria-pressed`; flashcard mark buttons carry
   `aria-pressed="false"` in initial HTML.
3. Schools: result count is a labelled live region the results
   region is described by; copy-link status is a persistent
   visually-hidden live region; map status is `aria-live="polite"`.
4. Learner layout header/footer carry explicit
   `role="banner"` / `role="contentinfo"`.
5. Notice list titles are `h3` headings under the date `h2`
   (library + notices pages); notice count is a live region.
6. Practice: flag/explain/report names include the question number
   and start with the visible label; answer summary is
   `aria-live="polite"`.
7. Auth dialogs: password/email/phone fields have explicit
   `label for` + unique per-dialog ids; help text moved out of the
   label (was polluting the accessible name, duplicate ids across
   the sign-in/sign-up dialogs).
8. Custom 404 page with a home-page link (was the framework
   default with no way back).

Still not proven: any NVDA/JAWS/VoiceOver/TalkBack session — that
remains a human session, not a markup claim.
