# Persona usability review — synthetic substitute, not real users

> **This is not user research.** No real learners were recruited, observed, or
> interviewed. The personas below are invented by the reviewer and the flows
> were walked in code and local tests only. Treat every finding as a
> hypothesis to check with real Nepali learners before claiming usability
> evidence. New Nepali strings from this review still need a native-speaker
> editorial pass (see `docs/learner-language.md`).

Date: 2026-12-25 (local build only; not pushed/deployed by this review).

## Personas (invented)

1. **First-time learner, Kathmandu** — Nepali-first, low-end Android phone,
   prepaid data, has never used the site. Goal: try sample questions, create
   a free account, start practice for Category B.
2. **First-time learner, Pokhara** — Nepali-first, low-end phone. Goal: find
   a nearby driving school, compare two, understand whether a booking/price
   is real, then look at Premium manual payment.
3. **Screen-reader / low-vision learner** — Nepali or English. Goal: complete
   the same flows using control labels alone (repeated buttons must say which
   school/question they act on).

## Flows walked (code + local tests, EN and NE)

Home → language switch → practice start (guest samples, mock exam) →
register/sign-in → practice session → flashcards → find schools → school
page (practice-mode warnings, claim form) → compare schools → Premium /
manual payment → settings → support. Translation coverage was also scanned
mechanically: every `__()` string in learner views/controllers was checked
against `backend/lang/ne.json`.

## Findings fixed

| # | Persona | Finding | Fix |
|---|---------|---------|-----|
| 1 | Pokhara | Practice-mode warnings ("demo prices, no real seat reserved", demo instructors/cars), school-claim text and claim flash messages, empty school search, and compare caption had **no Nepali translation** — they stayed English in Nepali mode, exactly where a learner could mistake a simulated booking for a real one. | Added Nepali strings to `lang/ne.json` (29 keys total in this review). Mechanical scan now leaves only `Wikimedia Commons` (proper noun) and `validation.unique` (framework key). |
| 2 | Kathmandu | Language switch is an icon-only globe; a Nepali-first visitor landing on the English default has no visible cue that नेपाली exists. | English home now shows a one-line Nepali signpost ("नेपालीमा प्रयोग गर्न माथि दायाँतिरको भाषा बटन थिचेर ‘नेपाली’ छान्नुहोस्।"); switch aria-label/title is bilingual (`App language: English / नेपाली`). A visible labelled pill in the header still needs CSS work (separate slice) — not done here. |
| 3 | Kathmandu | Register form gave no phone-format or password-length hint before a submit error (settings already had both hints). | Visible field help + `aria-describedby`, reusing existing translated strings. |
| 4 | Both | Hardcoded English in JavaScript survived Nepali mode: practice "x / y answered · z flagged", flashcard "known / still learning / due", and the show/hide-password aria-label. | Strings now come from translated `data-*` templates / `html lang`. |
| 5 | Screen reader | Repeated controls were indistinguishable: every school card had "Compare", "View details", a bare phone number; every question had "Flag for review" / "Report an issue". Premium comparison ✓/— cells had no text meaning. Settings nav aria-label and the disabled Google button title were hardcoded English. | Aria-labels now include the school name / question number; ✓ = "Included", — = "Not included" (translated); hardcoded labels wrapped in `__()`. |
| 6 | Pokhara | School-claim proof box required 20+ characters with no hint. | "At least 20 characters." help text + `aria-describedby`. |
| 7 | Pokhara | "Practice bookings (simulated)" was translated with नक्कली ("fake"), which can read as a scam warning rather than "not real yet". | Changed to अभ्यास बुकिङ (वास्तविक होइन) — "practice booking (not real)". |

## Not fixed / still needs real people or other slices

- **Real-user validation**: none. Recruit Nepali learners (Kathmandu +
  outside the valley), watch first-visit language discovery and the
  practice-booking understanding on a low-end phone.
- **Native-speaker review** of all Nepali copy, including the 29 keys added
  here — they are plain-English-faithful drafts, not editorially approved.
- **Visible language pill** in the header (CSS/layout slice) and any
  low-end-device performance measurement — not assessed in this review.
- Question/answer and sign-description content keeps its stored language by
  design; a Nepali interface does not translate question text. The practice
  language picker is the control for that, and it should be checked with
  real learners for discoverability.

## Tests

`backend/tests/Feature/PersonaUsabilityReviewTest.php` (7 tests) pins the
signpost, register hints, Nepali school labels/empty state, practice-mode
warnings, JS string templates, Premium tick labels, and password-toggle /
settings labels. Related suites re-run: `LearnerLanguageTest`,
`SchoolMapTest`, `LearnerPremiumTest`, `GuestReportOfflineA11yPwaTest`.

## Rerun 26 Dec 2026 (persona substitute, not real users)

Same three invented personas, local seeded instance only.
Guest flows home → practice → schools → premium → flashcards all
returned 200 at phone widths (device-emulation spec 5/5);
practice page carries the practice-mode wording and the Nepali
signpost is present. Persona/a11y/concurrency/device test slice:
20/20. Touch-target fixes from the emulation rerun (report links,
Shuffle) directly help the low-end-phone personas. Nothing here
is evidence from real Nepali learners: recruitment, observed
first-visit language discovery, practice-booking comprehension
and native-speaker Nepali review remain blocked on real people.
