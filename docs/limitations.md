# Limitations (honest list, Dec 25, 2026)

What Learn to Drive does **not** do yet, or only does in demo form.
Kept current so portfolio claims never outrun the product.

## Schools and bookings

- The live demo is practice mode: bookings, enrollments and payments
  are simulated. No real seat is reserved and no school is contacted.
- The 29 demo schools are **listed** directory entries compiled from
  public sources (see [driving-schools.md](driving-schools.md)), not
  partner schools. Nobody from those schools has claimed or confirmed
  their page; instructors, cars and package prices shown for them are
  demo data, labelled as such on the school page.
- Map pins are neighbourhood-accurate (area-centre coordinates), not
  door-accurate, until an admin verifies exact coordinates.
- 22 regional listings record the source name but no source URL (the
  URL was not kept when they were collected and none is invented).
- No real-school pilot has run yet, and merchant keys for eSewa/Khalti
  are not configured, so no real payment has ever been taken.
- School claim requests are reviewed manually by an admin; there is
  no automatic identity verification.

## Learning content

- Practice questions are a study aid, not the official exam. Official
  pool questions come from the DoTM 2082-83 collection; malformed
  extractions are held as Draft rather than published.
- The 210 corrected answer keys have not had independent human
  review (single reviewer), so they are not independently verified.
- AI study chat answers can be wrong. The frozen 40-prompt evaluation
  scored 36/40 (90%) on a real Gemini run (`gemini-3.5-flash-lite`,
  26 Dec 2026, refusals 8/8), but scoring is keyword matching, not
  human grading, and the 4 failures have not been human-rescored;
  see [gemini-scoring-packet.md](gemini-scoring-packet.md).

## Product and operations

- Premium is Rs 500 one-time in the demo configuration; online
  checkout is gated off until merchant credentials exist.
- Hosting is a small free-tier container (0.2 vCPU / 512 MB): latency
  figures in [quality.md](quality.md) are snapshots, not guarantees,
  and no load/stress test has been run.
- Flutter parity is partial: some flows (private-session requests,
  package split alternatives, staff management, map, gateway
  checkout) hand off to the responsive website.
- Physical-device checks (real Android/iOS, real-phone PWA install,
  camera flows) and moderated usability testing have not been done;
  accessibility checks so far are automated/markup-level plus
  Lighthouse, not screen-reader user testing.
- Screenshots in the README are a dated December 2026 snapshot; the
  live pages may have changed since.
