# README screenshot refresh — inventory and shot list (28 Dec 2026)

Preparation only: no screenshots were taken or faked for this
document. Refreshing needs a browser session against the live demo
(or a local instance seeded to match it). Local rendering tooling
exists — Playwright with Chromium is installed for `e2e/` — but a
local scratch database has no real schools/content, so captures
from it would misrepresent the product and must not go in the
README.

## Current state

README.md shows 7 learner screenshots, captured 7 Dec 2026 at
1920 × 1000 from the live demo. The README already discloses that
pages changed since (admin analytics, backups status, several
learner pages reworked). Two newer admin captures (25 Dec 2026)
exist but are not shown in the README and are portrait 850 × 1100,
inconsistent with the 1920 × 1000 set.

Inventory of `docs/screenshots/` (28 Dec 2026):

| File | Size | Captured | In README |
| --- | --- | --- | --- |
| home.jpg | 1920 × 1000 | 7 Dec 2026 | yes |
| schools.jpg | 1920 × 1000 | 7 Dec 2026 | yes |
| library.jpg | 1920 × 1000 | 7 Dec 2026 | yes |
| practice.jpg | 1920 × 1000 | 7 Dec 2026 | yes |
| flashcards.jpg | 1920 × 1000 | 7 Dec 2026 | yes |
| tutorials.jpg | 1920 × 1000 | 7 Dec 2026 | yes |
| question-banks.jpg | 1920 × 1000 | 7 Dec 2026 | yes |
| admin-dashboard.jpg | 850 × 1100 | 25 Dec 2026 | no |
| admin-backups.jpg | 850 × 1100 | 25 Dec 2026 | no |
| 13 × *.png (home-light/dark, login, register, notices, practice, flashcards, tutorials, question-bank, library-traffic-signs, schools, schools-map, schools-with-listings) | 1280 × 800 (schools* 1280 × 1841) | 2 Nov 2026 | no — superseded, candidates for deletion in the same refresh commit |

No other document references `docs/screenshots/` (checked
README.md and docs/*.md, 28 Dec 2026).

## Shot list for the refresh

Capture all at 1920 × 1000 viewport, light theme, English,
against https://learn-to-drive.sumitkc74.com.np/ unless noted.
Overwrite the same filenames so README links do not change; update
the README capture date in the same commit. Wait for maps/images
to finish loading; no personal data in frame (demo accounts only).

| # | Filename | Page | Account | Notes |
| --- | --- | --- | --- | --- |
| 1 | home.jpg | `/` | guest | hero + three-step journey visible |
| 2 | schools.jpg | `/learn/schools` | guest | map tiles loaded, listings visible |
| 3 | library.jpg | `/learn/library` | guest | resource collections |
| 4 | practice.jpg | `/learn/practice` | demo student (via `/learn/demo`) | session setup; start a session only if setup alone looks empty |
| 5 | flashcards.jpg | `/learn/sign-flashcards` | guest | one sign card face visible |
| 6 | tutorials.jpg | `/learn/library/tutorial` | guest | |
| 7 | question-banks.jpg | `/learn/library/question-bank` | guest | |
| 8 | admin-dashboard.jpg | `/admin` | demo admin (via `/learn/demo`) | re-capture at 1920 × 1000 to match the set; add to README |
| 9 | admin-backups.jpg | `/admin/backups` | demo admin | schedule-status panel visible (added after 25 Dec capture); add to README |

Optional additions if the README grows an admin/school section:
`/admin/analytics` (demo admin), `/learn/driving-lessons`
(guest), `/learn/premium` (guest). Do not add them without a
matching README section.

After capture: verify each file's dimensions are 1920 × 1000,
update the dated-snapshot note in README.md, and delete the
superseded Nov 2026 PNGs listed above (nothing references them).
