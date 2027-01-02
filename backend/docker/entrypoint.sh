#!/bin/sh
set -e

# Render routes traffic to $PORT (10000 by default). Apache defaults to 80,
# so rebind it on every boot before anything else listens.
PORT="${PORT:-80}"
sed -i "s/^Listen 80$/Listen $PORT/" /etc/apache2/ports.conf
sed -i "s/<VirtualHost \*:80>/<VirtualHost *:$PORT>/" /etc/apache2/sites-available/000-default.conf

# Cap Apache workers: the Aiven free Postgres allows only 20 connections
# total and 1 GB RAM, and every mod_php request can open its own database
# connection. The stock mpm_prefork allows 150 workers, so a traffic burst
# can open far more Postgres backends than the database can hold and get
# it OOM-killed. Five workers plus the queue worker and scheduler stays
# well under the limit; extra requests queue briefly in Apache instead.
MPM_CONF=/etc/apache2/mods-available/mpm_prefork.conf
if [ -f "$MPM_CONF" ]; then
    sed -i "s/^[[:space:]]*StartServers.*/    StartServers            2/" "$MPM_CONF"
    sed -i "s/^[[:space:]]*MinSpareServers.*/    MinSpareServers         1/" "$MPM_CONF"
    sed -i "s/^[[:space:]]*MaxSpareServers.*/    MaxSpareServers         2/" "$MPM_CONF"
    sed -i "s/^[[:space:]]*MaxRequestWorkers.*/    MaxRequestWorkers       5/" "$MPM_CONF"
    sed -i "s/^[[:space:]]*MaxConnectionsPerChild.*/    MaxConnectionsPerChild  500/" "$MPM_CONF"
fi

cd /var/www/html

# Belt and braces for the Dockerfile mkdir: the compiled-view path is
# resolved with realpath() when config is cached below, so these
# directories must exist before config:cache runs.
# storage/app/* is gitignored, so the image has none of it — and the
# seeders below run as root. If root is the first to create
# storage/app/private (via the media repair or storage:link), that
# directory ends up root-owned and www-data can no longer create
# subdirectories inside it, which broke PDF extraction writes
# ("Unable to create a directory at .../storage/app/private/
# learning-content"), backup creation, and the storage check. Create
# every directory the app writes to here, before the chown below, so
# they are www-data-owned from the start.
mkdir -p storage/framework/views storage/framework/cache storage/framework/sessions storage/logs storage/app/public storage/app/private/media storage/app/private/learning-content storage/app/private/backups
# Apache serves requests as www-data, but the artisan commands below run as
# root. If root creates anything under storage first (it does not today, but
# a future command might), www-data can no longer write beside it — and the
# file cache then fails exactly that way (see the queue worker note below).
# So hand the whole tree to www-data on every boot.
chown -R www-data:www-data storage bootstrap/cache || true

# Deployed commit: prefer an explicit runtime value, then other
# hosts' runtime names, then the build-time stamp file the
# Dockerfile wrote from a build arg. Only a real git SHA is
# exported; anything else stays unset and the demo page says the
# deployed commit is not recorded (never guessed).
if [ -z "${APP_DEPLOYED_COMMIT:-}" ]; then
    for candidate in "${SOURCE_COMMIT:-}" "${RENDER_GIT_COMMIT:-}" "${GIT_COMMIT_SHA:-}" "${COMMIT_SHA:-}"; do
        case "$candidate" in ''|*[!0-9a-fA-F]*) continue ;; esac
        if [ "${#candidate}" -ge 7 ] && [ "${#candidate}" -le 40 ]; then
            APP_DEPLOYED_COMMIT="$candidate"; break
        fi
    done
fi
if [ -z "${APP_DEPLOYED_COMMIT:-}" ] && [ -f .build-commit ]; then
    candidate="$(tr -d ' \t\r\n' < .build-commit)"
    case "$candidate" in ''|*[!0-9a-fA-F]*) candidate="" ;; esac
    if [ "${#candidate}" -ge 7 ] && [ "${#candidate}" -le 40 ]; then
        APP_DEPLOYED_COMMIT="$candidate"
    fi
fi
# Release-branch stamp written by scripts/promote-release.sh: the
# tested master commit this tree was promoted from. Only used when
# no runtime value and no build-arg stamp exist.
if [ -z "${APP_DEPLOYED_COMMIT:-}" ] && [ -f .deployed-commit ]; then
    candidate="$(tr -d ' \t\r\n' < .deployed-commit)"
    case "$candidate" in ''|*[!0-9a-fA-F]*) candidate="" ;; esac
    if [ "${#candidate}" -ge 7 ] && [ "${#candidate}" -le 40 ]; then
        APP_DEPLOYED_COMMIT="$candidate"
    fi
fi
export APP_DEPLOYED_COMMIT="${APP_DEPLOYED_COMMIT:-}"

# Render sets env vars at runtime, so cache config on boot, not at build time.
php artisan config:cache
php artisan route:cache || true
php artisan view:cache || true

# First boot creates the schema; later boots are a no-op for migrate, and
# the seeder is idempotent (it skips the admin if one already exists, and
# does nothing at all unless SEED_ADMIN_PASSWORD is set).
php artisan migrate --force
php artisan db:seed --force || true
# Populate the real learning content (questions, tutorials, exam info).
# Deliberately NOT wired into DatabaseSeeder: the test suite seeds
# DatabaseSeeder for every test and assumes an admin-only baseline, so
# seeding content there breaks 25 tests. This seeder is idempotent
# (firstOrCreate on natural keys), so re-running it on every boot never
# duplicates rows.
php artisan db:seed --class=RealContentSeeder --force || true
# Repeatable reviewer scenarios (available course, full course with a
# waitlist, private price proposal). Opt-in: the seeder is a no-op unless
# DEMO_SCENARIOS_ENABLED=true, so a real deployment never gets demo rows.
php artisan db:seed --class=DemoScenarioSeeder --force || true
php artisan storage:link || true

# The artisan commands above run as root and create files under storage/
# and bootstrap/cache (compiled views, route/config caches, logs, cache
# shards). Hand the tree back to www-data so Apache requests can write
# beside them — root-owned cache shards are what broke login submits
# with a 500 (login throttle file-cache write) after the Dec 4, 2026
# route/view cache deploy.
chown -R www-data:www-data storage bootstrap/cache || true

# AI screening and PDF jobs pin the pdf-extraction database connection, so
# they never run on the default sync queue. Render free has no worker
# service, so run that worker in this same container. The loop restarts it
# if it ever exits, and it keeps running after the exec below because it
# is no longer a child of this shell once Apache replaces it.
# The worker MUST run as www-data, not root: it writes to the file cache
# (its heartbeat does a Cache::put on every loop), and Apache serves as
# www-data. When the worker ran as root, the cache shard directories it
# created were root-owned 0755, so www-data could not create files inside
# them — and the login throttle (RateLimiter on the file cache) then died
# with "fopen(.../storage/framework/cache/data/...): No such file or
# directory" on every login submit, before any database query ran.
# su -s overrides www-data's nologin shell for this one command.
( while true; do su www-data -s /bin/sh -c 'php artisan queue:work pdf-extraction --queue=pdf-extraction --timeout=180 --sleep=30 --max-time=3600' || true; sleep 5; done ) &

# The scheduler drives the five-minute AI-screening recovery, the
# hourly school reminders and the daily revision/archive/fetch jobs.
# Without it those commands never run: failed screenings sit at 0/3
# retries forever even though the admin UI promises an automatic retry
# after 10 minutes. Same www-data rule as the queue worker above.
( while true; do su www-data -s /bin/sh -c 'php artisan schedule:work' || true; sleep 5; done ) &

exec "$@"
