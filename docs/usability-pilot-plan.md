# Usability + school pilot plan (Slice C)

Written 25 Dec 2026, local build only. **No pilot has run and no
real learner or school has been recruited.** The persona review
([persona-usability-review.md](persona-usability-review.md)) is a
synthetic substitute; this plan is the smallest honest step from
that to real evidence. Everything below that needs people is
human-blocked until Sumit recruits them — the plan exists so the
first session needs no further design work.

## A. Learner usability sessions (5 people, ~30 min each)

Recruit: 5 Nepali licence candidates who have never used the site —
mix Kathmandu/outside-valley, at least 2 Nepali-first, at least 1
on a low-end Android phone with prepaid data. Their own phones, not
a lab device. Consent in plain language (Nepali if preferred):
what is recorded (notes only, no video unless they agree), that
they can stop anytime, that wrong taps are the site's fault.

Tasks (say the goal, never the clicks; note success, time, and
where they hesitated):

1. "You want to practise for the licence exam in Nepali." (Language
   discovery — the persona review's main hypothesis.)
2. "Try some sample questions without an account, then create a
   free account."
3. "Start a practice session for Category B and answer 3 questions.
   How do you know if you are right?"
4. "Find a driving school near you. Is the price real? Can you book
   a real seat here?" (Practice-mode understanding — the other main
   hypothesis; a "yes, real booking" answer is a critical finding.)
5. "What does Premium cost and how would you pay?" (Manual-payment
   comprehension; no real payment is taken in the pilot.)
6. "Download the questions so you can practise without internet."
   (Offline pack discovery on their phone.)

After: 3 questions — what was confusing, what would you use again,
what is missing. Record per task: completed alone / completed with
a hint / failed, plus one verbatim quote. Five users will not give
statistics; they will surface the worst blockers. Report counts as
"3 of 5", never as percentages of learners in general.

Stop rules: if task 4 shows learners believe practice bookings are
real, fix that copy before any school pilot or promotion.

## B. One-school pilot (deferred by Sumit, plan only)

Prerequisite decisions only Sumit/a school can make: which school,
real prices/times, who answers join requests, and whether bookings
stay simulated or go real (merchant keys are not configured, so a
first pilot should stay practice-mode with the school confirming by
phone — say so in the pilot agreement).

Shape: 2 weeks, one school, its real instructors/cars listed,
learners from that school only. Measure: join requests sent vs
approved, package bookings started vs completed, support tickets,
and a 10-minute debrief with the school owner. Success = the school
can run its side without developer help; failure modes to watch:
stale availability, learners expecting a reserved seat, Nepali copy
misunderstood by staff.

Do not count pilot/demo accounts as real users or revenue in any
reported number (standing rule); label pilot numbers as pilot.

## Status

Plan: done. Recruitment, sessions, school agreement: **blocked on
people**. Until then, usability claims stay at "persona review +
automated checks", and the pilot stays deferred.
