# Driving school implementation

## Public school map

Learner navigation → Find schools (`/learn/schools`) is available to guests and
signed-in users. Search approved schools by name/address. Each page lists up to
24 schools; its map contains only those results with saved coordinates. Schools
without coordinates remain in the list. School names, addresses and phone numbers
are public; emails, owners and memberships are not included in this directory.

In Admin → Driving Schools → Manage school, enter latitude and longitude together
and save. Clear both to remove a map marker. Only approved schools are published.
Coordinates must be verified by the admin; no sample locations or automatic
geocoding are used. Existing schools start without coordinates.

The web map uses [Leaflet 1.9.4](https://leafletjs.com/examples/quick-start/)
self-hosted from `backend/public/vendor/leaflet/` (no CDN copy, so no
Subresource Integrity hash applies), with attributed OpenStreetMap
Germany tiles and an Esri World Street Map fallback. The list and external
directions links remain available if external map services cannot load. No API
key or automatic user-location permission is needed. For production traffic,
follow the [OSM tile policy](https://operations.osmfoundation.org/policies/tiles/);
public tiles are best-effort, not a guaranteed hosted service. Native Flutter map
integration is not included in this web feature.

## School partner workflows (October 2026)

Account → **School centre** is available to all learners on web and Flutter.

1. A learner submits a school application with its contact details. The account
   becomes its Owner, but the school stays Pending. Admin → People → Driving
   Schools reviews the application and approves or suspends it. Contact and
   instructor credentials must be checked by the administrator; submission is
   not automatic verification.
2. Owners invite existing active accounts as Manager, Instructor or Student.
   Managers invite Instructors and Students. Invitations expire after seven days;
   the recipient must accept before membership is created. Invitations cannot
   silently change an existing member's role.
3. Owners explicitly change roles or transfer ownership to an existing Manager.
   Staff access is always scoped to approved schools. Removing membership does
   not delete the person's account or personal learning history.
4. Managers create courses and dated, capacity-limited batches with an eligible
   instructor. Students join batches in their school centre. Closing enrollment
   stops new joins; existing classes can still be scheduled.
5. Managers or the assigned instructor schedule classes in Nepal time. Choose
   one occurrence or a weekly series of up to 12 occurrences. The entire series
   is rejected if any date is outside the batch or conflicts with a booking or
   class. Storage uses UTC. Class cancellation notifies enrolled learners.
6. After a class starts, its instructor or school manager records Present,
   Absent or Excused. Students see only their own attendance. Staff cannot change
   another school's records.
7. Students explicitly opt in to sharing their completed-practice count. No
   answers, chatbot conversations or individual test records are shared. They
   can withdraw consent at any time.

School centre contains in-app notifications for invitations, class changes,
bookings and payment/refund events. No email, push or SMS delivery is configured.
Class history and notification history are paginated.

## Mobile and web

Flutter Account → School centre has native school memberships, applications,
invitation acceptance, batch enrollment, class/attendance viewing, notifications
and progress privacy controls. Staff management, the map, private lesson booking,
and gateway checkout open the responsive web interface using the existing
short-lived, single-use browser handoff. The same account and language are
preserved; the native screen refreshes when the app resumes. These management
and checkout screens are browser-assisted, not native Flutter forms.

The shared `/api/school-centre` endpoints require an active authenticated account.
They reuse web authorization and workflow code. School roles never grant Admin
or Premium platform privileges. English and Nepali labels are included.

## Lesson payments and refunds

See [private lessons](private-driving-lessons.md). Online lesson payment uses a
separate invoice ledger and never grants Premium access. The platform's configured
merchant collects payment; automatic school payouts/commission settlement are
not implemented. Arrange school settlements outside this application.

## Seeded directory validation (29 schools)

The demo directory is seeded by `DemoScenarioSeeder`: 22 regional
schools found in public listings (school sites/Facebook pages,
hamronepal.co guides, nearif.com and drivingnepal.com listings,
first checked Dec 23, 2026) plus the 7 original Kathmandu schools
(AutomobileHive's Kathmandu list for six, Babal.Review for Nepal
Driving Center). On Dec 25, 2026 every one of the 22 regional
schools was matched again by name plus its listed phone and/or
address on a genuine public listing, and that listing's URL is now
recorded per row as `source_url` alongside `source_name`, with
`last_verified_at` 2026-12-25; no URL was guessed from a domain.
Two honest caveats: Dahal Driving and Training Center (Birgunj)
matched on drivingnepal.com's training-centres list page rather
than an individual page, and four schools (MW Nepalgunj,
Makawanpur Hetauda, Karnali Surkhet, Gadtoula Birtamod) matched on
the school's own Facebook/Instagram page or post — social URLs rot
faster than directory listings, so re-check those first. The seeder
never overwrites an admin-set source URL, and only pairs the new
source name/date onto rows still on the Dec 23 seeded check, so a
later admin verification is preserved. Practice bookings stay
simulated; instructors and cars are demo staff.

Sanity-check the seed data without booting Laravel:

```powershell
php scripts/validate-schools.php --strict
php scripts/validate-schools.php --list
```

It checks all 29 rows for missing name/address/phone/source, missing,
zero or swapped coordinates, coordinates outside Nepal's bounding box
(lat 26.35–30.45, lng 80.05–88.20 — a sanity box, not the border),
and duplicate names, phones or exact coordinates. Warnings cover
rounded (area-centre) coordinates, schools under 500 m apart, and
unusual phone shapes. A missing or non-http(s) source URL is now an
error, not a warning, since all 29 seeded schools carry one.
`--strict` exits non-zero on errors only.

Result on Dec 25, 2026 (after the source-URL pass): **29 schools
checked (22 regional, 7 Kathmandu), 0 errors, 8 warnings** — every
coordinate is inside Nepal, with no duplicate name, phone or exact
point and no pair under 500 m apart, and every school has a source
name and http(s) source URL. The warnings are precision gaps, not
wrong places: 8 regional
schools carry rounded area-centre coordinates (Mayalu Butwal, MW
Nepalgunj, Falgunanda Damak, Karnali Surkhet, Buddha Tulsipur, Buda
Mahakal Banepa, Suzuki Lalitpur, Shree Kanyadevi Tansen). The 7
Kathmandu coordinates are also area centres by design (4-decimal,
from the address area), so map pins are neighbourhood-accurate, not
door-accurate, until an admin verifies exact coordinates. The live
schools list showed 24 + 5 = 29 schools on Dec 25, 2026, matching the
seeders; the script checks seed data only, so an admin edit in the
live database is outside what it can see.

## Setup and verification

From `backend/` run `php artisan migrate`. This creates the school, lesson,
invitation, course, batch, attendance, notification and payment tables. No demo
users, schools or bookings are inserted. Restart Flutter to load the new Account
menu entry. No new package or map API key is required.

```powershell
php -d extension=gd -d extension=zip vendor/phpunit/phpunit/phpunit --filter="School|PrivateDrivingLesson"
```

Tests cover approval, school and role boundaries, invitation acceptance and
expiry, capacity, recurring-schedule rollback, attendance ownership, opt-in
progress privacy, bookings and payment/refund handling. Flutter tests cover
invitation acceptance and Nepal time display. Merchant verification is tested
with fake responses; live payments and production database concurrency still
require deployment verification.

## Partner vs listed, verification freshness, and claiming (Dec 25, 2026)

Every public school page and card now carries two plain-text labels
(not colour-only, so they work in dark mode and for screen readers):

- **Partner school** — real (non-demo) Owner/Manager staff manage the
  page here. **Listed school** — a directory entry compiled from a
  public source; the school has not claimed it, so details may be out
  of date. Seeded demo instructors never make a school a partner
  (`DrivingSchool::isPartner()`).
- **Details checked / Check is out of date / Not checked yet** — from
  `last_verified_at` against the re-verification window
  (`SCHOOL_REVERIFICATION_DAYS`, default 180 days). The source line
  shows the source name, an "Open source" link when a source URL is
  recorded, the last-checked date, and the next re-check due date.
  Stale listings stay visible and labelled; they are not hidden.

Re-verification schedule: re-check each listed school against its
source at least every 180 days (sooner when a learner reports wrong
information via "Report incorrect school information"), and update
`source_name`/`source_url`/`last_verified_at` in Admin. All 29
seeded schools were checked Dec 25, 2026, so the first re-check
round falls due around Jun 2027.

The same labels travel with the data: the mobile API school list,
compare and detail payloads carry `is_partner`, `listing_type`
(`partner`/`listed`), `verification_state`, `source_name`,
`source_url` (http/https only — anything else is sent as null, never
as a tappable link), `last_verified_at` and
`next_reverification_due`; Admin → Schools shows a Partner/Listed
column. `SliceBSchoolsBookingTest` pins all of this.

Practice-mode schools label their demo data where it appears:
instructors ("demo staff"), vehicles ("demo vehicles") and package
prices ("demo prices, payment simulated") on the detail page, and
the compare table repeats the demo-price note plus Listing / Details
checked / Listing source rows.

### Claiming a listed school

A signed-in, non-demo user who runs a listed school can claim it from
the school page ("Is this your school?"): role, contact phone, and
how an admin can verify them. Claiming grants nothing by itself — it
opens a `School claim` ticket in Admin → Support. The admin verifies
(call the listed phone and/or check registration documents), then
assigns the Owner role through the existing admin school management;
only then does the label flip to Partner school. Partner schools
cannot be claimed, duplicate open claims are rejected, and claims
are throttled (3/hour).

## Booking concurrency (Dec 25, 2026)

Every booking path now takes row locks in one canonical order —
**user row(s) first (in id order when two users are involved), then
the school/lesson/request row** — so two racing requests cannot
deadlock each other or both pass a "learner is free" check:

- Lesson booking, waitlist join and reschedule lock the learner,
  then the lesson(s); the unique `lesson_bookings.active_lesson_id`
  claim is the backstop if two transactions race one seat.
- Package booking locks the learner before the school, so the same
  learner cannot double-book overlapping packages at two schools
  (the school lock alone only serializes seat capacity).
- Private-lesson requests lock learner + instructor before the
  school; accepting a proposed price locks both users before the
  request row, then re-checks overlaps.
- Batch join locks the student before the school, matching the
  order above (it previously took the school first).

SQLite has no row locks, so the automated tests pin the lock order
in source plus every invariant sequentially (second racer rejected,
exactly one winner, retries idempotent) in
`SliceBSchoolsBookingTest`. True parallel behaviour still needs
judging on PostgreSQL (staging/CI), as noted in
load-and-e2e-testing.md. Known residual: a few non-booking school
actions (join-approve, batch-session scheduling) still lock the
school before other users' rows; they cannot race a learner's own
booking for a seat, but a staff action racing a student's booking
could still deadlock and surface as a retryable error on Postgres.
