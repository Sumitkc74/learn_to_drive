# Engineering case study

Real problems hit while building and running Learn to Drive, and how
each was fixed. File references are to this repository; measured
numbers are in [quality.md](quality.md).

## Map tiles that "load" but show an error image

The school directory map (Leaflet) first used CARTO basemaps, then
the main OpenStreetMap tile host. Both failed silently: CARTO
returns HTTP 200 with an "API KEY REQUIRED" image and the main OSM
host returns a 403 blocked image in the browser, so Leaflet's
`tileerror` never fires and the map looks successfully loaded while
showing an error picture. The fix (`backend/public/js/school-map.js`)
uses the OpenStreetMap Germany tile server first, counts consecutive
tile errors, falls back once to Esri World Street Map after a run of
failures, and if that also fails hides the map and its toggle while
keeping the school list fully usable with a plain-English note. The
lesson: a tile layer "loading" is not proof the tiles are real.

## Apache's built-in /icons alias shadowed the PWA icons

The app serves its PWA icons from `public/icons/`, but Debian's
Apache ships a built-in `Alias /icons/ "/usr/share/apache2/icons/"`
that intercepts the path before Laravel sees it, so
`/icons/icon-192.png` 404'd from Apache itself even though the file
existed. The Docker image now deletes that one alias line at build
time and asserts it is gone (`backend/Dockerfile`). The lesson: when
a static file 404s in production but works locally, check what the
web server is doing before the framework.

## PostgreSQL folded camelCase columns and search returned 500

Library search worked on MySQL but returned 500 on the live
PostgreSQL database. Unquoted identifiers fold to lowercase in
PostgreSQL, so a raw ordering expression over a camelCase column
(`testNumber`) referenced a column that does not exist. The fix
quotes the column through the query grammar and casts before
`LOWER()` so the same expression is valid on both databases
(`LibraryController::searchGroups`). The post-deploy checklist now
calls this out explicitly: a 500 on search means check the log for
the exact column before changing code. The lesson: raw SQL is where
database portability quietly breaks; route identifiers through the
grammar.

## Demo activity must never look like revenue

The demo runs in practice mode with simulated payments, one-click
demo accounts, and practice bookings, all in the same tables as real
data. That makes every aggregate a correctness risk: simulated
Premium payments, demo-account purchases, and practice package
values would inflate the admin revenue figures. Revenue is therefore
computed only from completed (`Paid`), live payments by real
(non-demo, non-test) accounts, with booking gross split into
platform commission (revenue) and school payout (not revenue), and
the simulated total reported separately, labelled simulated
(`Admin/DashboardController::revenue`). A regression test asserts
revenue is exactly zero when only demo and simulated payments exist.
The lesson: if fake and real money share tables, the exclusion rule
belongs in one tested place, not in each report.

## Offline pack with embedded sign diagrams

Learners asked for study material that works without internet, but
traffic-sign questions are meaningless without their diagrams, and a
downloaded file cannot fetch images later. The offline pack embeds
sign diagrams as base64 data URIs in a deduped `images` dictionary
that questions and signs reference by key (the 99 seeded sign SVGs
total ~406 KB, ~544 KB encoded). Caps per diagram and for the whole
dictionary keep the file bounded; a diagram that cannot be embedded
excludes its question when the question needs the diagram, rather
than shipping an unanswerable question. The pack contains public
content only — no personal data — carries a content version and
generation date, and keeps quiz progress in the file's own browser
storage with manual export/import
(`Learner/OfflinePackController`). The lesson: offline means
deciding what to leave out, explicitly, per item.

## School images were full-size originals at card size

Lighthouse flagged school logo/gallery originals (~185 KiB each)
being displayed at card size on the directory page. Schools now get
smaller WebP variants for listing and detail (JPEG/PNG fallback if
the server lacks WebP support), generated on upload, with
`php artisan schools:optimize-images` (dry-run by default) to
backfill existing media; views reference a variant only once it
exists and fall back to the original (`DrivingSchool::registerMediaConversions`,
`OptimizeSchoolImages`). A related N+1 — eager-loaded media
lazy-loading its parent school during URL generation, 28 queries per
request — was fixed by pointing each loaded media item back at its
school. Together with OPcache this took the schools page from ~4.6s
to 0.57–0.88s server response on the small demo container. The
lesson: on free-tier hosting, image weight and query count are the
performance budget.
