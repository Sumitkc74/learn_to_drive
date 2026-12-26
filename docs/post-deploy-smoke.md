# Post-deploy smoke checks

Run these after every deploy (Northflank auto-deploys on push; wait for the
deploy to finish first). They are read-only: no sign-in, no bookings, no
payments.

## 1. End-to-end page checks (any machine with Node)

```bash
node scripts/e2e-smoke.mjs https://learn-to-drive.sumitkc74.com.np
```

Checks HTTP 200 and a marker string on: `/healthz` (app + database), home, schools, lessons calendar,
practice, library, library search (`?q=stop` — exercises every collection,
including vision tests), premium, demo, offline page, and the PWA manifest.
Exit code is non-zero if any check fails.

## 2. School directory checks (needs PHP)

```bash
php scripts/smoke-school-directory.php
```

Waits for the app to respond (up to about 2 minutes, so the wake-up window
does not cause a false failure; pass `--no-wait` to skip), then checks that
`/learn/schools` returns HTTP 200, that A–Z and Z–A sorting return opposite
orders, and that search handles both a match and an empty result.

## 3. Manual spot checks (2 minutes, browser)

- Home loads and the traffic-sign count matches the library
  (`/learn/library/traffic-sign`).
- Library search for a sign name and for a vision-test number both return
  results (no 500).
- Schools page: location filter groups areas under their city; the
  14-day package price fieldset filters by minimum and maximum.
- Offline page shows the pack version, generation date and counts;
  downloading the HTML pack and opening it shows the same version.
- Premium page as a guest shows the plan comparison once (no duplicate
  table or repeated price).
- Demo page gallery images load.

## If a check fails

- 503 during the first minutes usually means the deploy is still running;
  wait and re-run once.
- A 500 on library search or notices: check the application log for the
  exact query/column before changing code (PostgreSQL folds unquoted
  camelCase column names to lowercase).
- Do not re-deploy blindly: note the failing URL, status and marker, fix,
  then re-run the full list.
