# Human sessions — ready-to-run checklists (26 Dec 2026)

One page to run from. Detail behind each session:
[PWA physical](pwa-offline-physical-checklist.md),
[Flutter physical](flutter-physical-device-checklist.md),
[screen-reader audit](screen-reader-a11y-audit.md),
[usability pilot plan](usability-pilot-plan.md). None of these
sessions has happened yet; emulation/markup/persona substitutes do
not tick any box here. Tick only with device, OS, date recorded.
Use a disposable learner account, never admin, on shared devices.

## Recording header (copy per session)

```text
Session: ___  Date/time (Nepal): ___  Tester: ___
Device: ___  OS/browser or reader+version: ___
Site build/commit or app version: ___  Network: ___
Result: pass / pass with findings / fail   Findings filed: ___
```

## 1. Physical phone — PWA (~30 min, Android Chrome; repeat iOS Safari)

- [ ] Install (prompt or ⋮ → Install app / Share → Add to Home
      Screen); opens standalone, correct icon/name/theme.
- [ ] Online: visit practice, library, flashcards; download offline
      pack. Aeroplane mode: cached pages open; unvisited page shows
      "You are offline."; pack quiz/signs/diagrams work; progress
      survives close/reopen; export → import continues.
- [ ] Sign in → practice → sign out → offline: cached practice is
      the guest version, nothing personal visible.
- [ ] Push: subscribe, receive, tap → right page, window reused.
      (iOS: only from installed PWA, iOS 16.4+.)
- [ ] After a deploy: reopening picks up new pages, no stale shell.
- [ ] iOS only: note what survives a day + reboot (cache eviction),
      and how the downloaded HTML pack opens in Files/Safari.

## 2. Physical phone — Flutter app (~45 min Android; iOS needs Mac/Xcode)

Full list: [flutter-physical-device-checklist.md](flutter-physical-device-checklist.md).
Minimum pass: install/launch, cold+warm start, session survives
restart and dies on sign-out, wrong password + 401 → login,
`learntodrive://return` resumes, gallery photo allow/deny,
practice/mock/flashcards/schools/notices, aeroplane-mode offline
quiz, Nepali + large font + dark mode + rotation, slow-network
plain-English errors, release build rejects HTTP API URL.
iOS extra: photo-permission prompt wording, safe areas, Dynamic Type.

## 3. Screen reader (~45 min per reader: NVDA+Chrome, VoiceOver+Safari, TalkBack+Chrome)

Keyboard/reader only, no mouse. Note every place focus is lost,
unnamed, or announced wrongly; verbatim announcement beats summary.

- [ ] Home → practice: headings/landmarks in order, skip link works.
- [ ] Start practice, answer 3 questions: question, options, correct/
      wrong result, and score all announced; timer does not chatter.
- [ ] Mock exam: countdown, submit, Pass/Not yet verdict announced.
- [ ] Schools: search, result count announced, open a school, map
      alternative (address/list) usable without the map.
- [ ] Sign in (wrong password first): error announced and reachable;
      password show/hide named with state.
- [ ] Notifications bell: unread count announced; dialog open/close
      returns focus to the control that opened it.
- [ ] Premium page: price, one-time/lifetime, practice-mode wording
      readable in order; payment select named "Payment method".
- [ ] Nepali switch: `lang` changes; note voice/pronunciation quality
      as a device finding, not an app pass/fail.
- [ ] 200% zoom + large text: no clipped controls on practice/schools.

## 4. Usability — 5 learners (~30 min each, their own phones)

Recruit/consent/stop rules: [usability-pilot-plan.md](usability-pilot-plan.md).
Say the goal, never the clicks. Per task record: alone / hint /
failed, time, one verbatim quote.

1. Practise for the licence exam in Nepali.
2. Sample questions without an account, then create a free account.
3. Category B practice, 3 questions — "How do you know if you are right?"
4. Find a school near you — "Is the price real? Can you book a real
   seat here?" (A "yes, real booking" answer = critical finding;
   fix copy before any pilot/promotion.)
5. "What does Premium cost and how would you pay?" (No real payment.)
6. Download questions for offline practice.

After: what was confusing / what would you use again / what is
missing. Report "3 of 5", never percentages of learners in general.
Pilot/demo accounts never count as real users or revenue.
