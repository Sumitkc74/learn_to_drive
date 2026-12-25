# Staging setup (free, not created yet)

No staging service exists yet. This is the ready-to-use recipe; creating it
is a dashboard action for the owner (no code change needed).

## Why a second service, not a second database on production

Staging must never share the production database or R2 buckets: seeders run
on boot and demo data would pollute real records (the EcoVate staging lesson).

## Northflank (same project, second Sandbox service)

1. Northflank → project `default` → Create service → Combined service,
   name `learn-to-drive-staging`, source `Sumitkc74/learn_to_drive`,
   branch `master` (or a `staging` branch if you want pre-merge checks),
   build context `/backend`, Dockerfile `/backend/Dockerfile`, port 80 HTTP.
   Sandbox free tier: 0.2 vCPU / 512 MB — same as production.
2. Database: a **separate** free Postgres (Aiven free tier second service, or
   Neon free project). Never point staging at the production database.
3. Storage: separate R2 buckets (`learn-to-drive-staging-media`,
   `learn-to-drive-staging-private`) or leave R2 unset — staging then uses
   local disk, which is wiped on deploy (fine for staging).
4. Environment variables: copy `backend/.env.staging.example`, fill secrets
   in the Northflank dashboard only. Key differences from production:
   - `APP_ENV=staging`, `APP_DEBUG=false`, `APP_URL=https://<staging-url>`
   - `DEMO_SCENARIOS_ENABLED=true` (demo accounts/schools seed on boot)
   - Payments: leave gateway keys empty or sandbox keys. Even if production
     values are copied by mistake, `config/payments.php` and
     `config/schools.php` force live mode off and manual receiving details
     back to demo accounts when `APP_ENV=staging`.
   - Mail: `MAIL_MAILER=log` so staging never emails real people.
   - No `BACKUP_AGE_PUBLIC_KEY`/backup schedule needed; entrypoint seeders
     are idempotent and create demo data only.
5. Domain (optional): `staging.sumitkc74.com.np` CNAME like the production
   subdomain. The app shows a "Staging site for testing" banner on every
   learner page when `APP_ENV=staging`.

## What staging proves before a production push

- Boot + migrations + seeders on a fresh database
- Demo student/admin, booking, practice, offline pack smoke checks
  (`scripts/e2e-smoke.mjs` against the staging URL)
- Payment flows in sandbox/simulated mode only

## Cost

Free within Northflank Sandbox + Aiven/Neon free tiers. If the free Sandbox
allowance is already used by production, staging can be created only when
testing and deleted after — the recipe above recreates it in minutes.
