# Rollback

Production is the Northflank Sandbox service auto-deploying `master`
(learn-to-drive.sumitkc74.com.np) with Aiven PostgreSQL and R2.
Rollback is a code revert + redeploy; there is no blue/green on the
free tier, so expect a short restart window.

## Decide first: code, data, or config?

- **Bad deploy, data fine** → revert code (below). Most cases.
- **Bad migration / corrupted data** → restore backup
  (docs/backup-restore.md), then deploy code matching that schema.
  Restoring loses everything since the backup (RPO in
  docs/backup-restore-drill.md) — say so before doing it.
- **Bad config/secret** → fix the Northflank env var and restart;
  no code change. Never paste secret values into chat or commits.

## Code rollback

1. Identify the last good commit (GitHub history / CI green run).
2. Revert, do not force-push history:
   `git revert <bad-commit>` (or `git revert <good>..<bad>` for a
   batch), push to `master`. Northflank auto-deploys.
3. If the bad batch included a migration, check its `down()` before
   reverting: additive indexes/columns can stay harmlessly; a
   destructive migration needs the backup route above. Never run
   `migrate:rollback` blindly on production.
4. Wait for the deploy, then run the smoke checks
   (docs/post-deploy-smoke.md), including `GET /healthz` returning
   `{"status":"ok"}`.
5. Check `/admin/health` for new errors/job failures since the
   rollback, and the failed-jobs list before retrying any job.

## Verify the rollback actually landed

- The live commit/deploy in Northflank matches the revert commit
  (no public version endpoint exists, so this dashboard check is the
  only hash proof; `node scripts/verify-deployment.mjs` covers
  release branch + health and says UNVERIFIED for the hash).
- Smoke script passes against the production URL.
- The broken page/flow from the incident works; one booking and one
  practice attempt as the demo student succeed (demo data only).

## After

Note the incident, the reverted commit, and any data accepted as
lost in the changelog (docs/CHANGELOG.md). A rollback is not done
until the fix-forward change re-lands with a regression test.
