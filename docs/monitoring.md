# Monitoring and admin health

Structured failure logging lives in three dedicated JSON log
channels (daily files under `backend/storage/logs/`, 14 days kept),
written only through `App\Services\Monitoring`:

- `errors` (`errors.log`) — reported exceptions, via the exception
  handler's reportable callback.
- `jobs` (`jobs.log`) — queue job failures, via the `JobFailed`
  event listener.
- `external` (`external.log`) — failures talking to outside
  services: payment gateway checkout/verify, Gemini study chat,
  and manual-payment screenshot storage. Call
  `Monitoring::externalFailure($service, $operation, $e)` from new
  external call sites.

Context is sanitized before writing: credential-shaped keys
(password/token/secret/api-key/authorization/cookie/…) are dropped
and messages are truncated. No request payloads, headers or secret
values are logged.

The admin **Health** page (`/admin/health`, sidebar → Health)
reads these back together with the database: failed queue jobs
(`failed_jobs`, first exception line only), pending job counts,
recent errors / job failures / external failures, PDF worker and
official-source status, and external-service status. Secret values
are never displayed.

Service status uses one vocabulary everywhere (Health, Settings,
Chat Evaluation): **Not configured**, **Configured**, or
**Degraded — configured, recent failures**. Configuration presence
alone never reads as healthy. For Gemini, `App\Services\AiHealth`
decides from recorded evidence in a 24-hour window: the
`ai_usage_logs` rows every provider call writes, plus `external`
channel Gemini failures. It is Degraded when the newest failure
evidence is after the last success; a later success recovers it
immediately, cap-blocked attempts (`status=blocked`) never degrade
it, and failures older than 24 hours stop counting. Other services
degrade on an `external` failure inside the same window. There is
no live provider probe — probing would spend Gemini quota on every
page load — so "Configured" with no recent calls means the key is
set but reachability is unproven, and the page says so.

## Uptime checks and alerts

`GET /healthz` is the public uptime probe: `200 {"status":"ok"}` when
the app booted and can reach its database, `503 {"status":"error"}`
otherwise, throttled per IP (60/minute), and it exposes no versions
or counts. Alert after 2 consecutive failures, not 1 — one failure
can be a deploy restart. Alert rule of thumb: healthz down = site
down; healthz up but external-failure entries rising on
`/admin/health` = a provider (Gemini, gateway, mail, push) is failing
while the site itself is fine. The existing once-daily health check
stays as the silent backstop either way.

There are two ways to watch it; neither needs a code change:

### Option A — self-hosted check script (free, no signup; implemented)

`scripts/uptime-check.mjs` (Node 18+, no dependencies) pings
`/healthz`, counts consecutive failures in a state file, and POSTs a
JSON alert to a webhook you control — once when the site goes down,
once when it recovers, never every run. It must run **outside** the
production container, on a machine you control (home computer,
always-on mini-PC, another free host you already have): a checker
inside the thing it checks cannot report that thing being down, and
if the checker machine is asleep/off, no alert is sent — that is the
honest limit of self-hosting.

```bash
# One-off check (exit 0 = up, 1 = down, 2 = usage error,
# 3 = alert webhook delivery failed)
node scripts/uptime-check.mjs

# Verify the alert path before trusting it
UPTIME_ALERT_WEBHOOK_URL='<your webhook URL>' \
  node scripts/uptime-check.mjs --test-alert
```

Scheduled, every 5 minutes (Linux/macOS cron; keep the state file so
the 2-failure threshold and once-per-outage alerting work across
runs, and keep the webhook URL out of git — for most chat services
the URL itself is a secret):

```cron
*/5 * * * * UPTIME_ALERT_WEBHOOK_URL='<your webhook URL>' node /path/to/scripts/uptime-check.mjs --state-file ~/.learn-to-drive-uptime.json >> ~/learn-to-drive-uptime.log 2>&1
```

On Windows, create a Task Scheduler task repeating every 5 minutes
running `node C:\path\to\scripts\uptime-check.mjs --state-file
C:\path\to\uptime-state.json`, with `UPTIME_ALERT_WEBHOOK_URL` set in
the task's environment (or pass `--webhook`). Or keep it running in
the foreground on an always-on machine:
`node scripts/uptime-check.mjs --watch 300 --state-file <path>`.

The webhook payload is plain JSON (`event: uptime.down` /
`uptime.recovery` / `uptime.test`, URL, HTTP status, latency,
consecutive failures, error) plus `text`/`content` fields so
Slack/Discord-style webhooks render it as a message; a self-hosted
receiver (for example an ntfy bridge or a home server) can read the
structured fields. An optional bearer token goes in
`UPTIME_ALERT_WEBHOOK_TOKEN`. If alert delivery fails, the script
says so and retries on the next run instead of believing you were
told. Point it at staging by passing the staging URL — with its own
state file, and ideally a different webhook/channel so staging noise
never looks like a production outage. Tests:
`node --test scripts/uptime-check.test.mjs`.

### Option B — external monitor service (owner signup, not done)

A third-party uptime service pings
`https://learn-to-drive.sumitkc74.com.np/healthz` from its own
servers every 5 minutes and emails/messages you after 2 consecutive
failures. Its advantage over Option A is independence: it still
alerts when your own machine is off, and it sees DNS/host/network
failures from outside. Its cost is another account (free tiers
exist) holding your email and alert settings. Creating that account
is an owner action and has **not** been done; the probe is already
compatible, so it is a dashboard-only step whenever wanted. Options
A and B can run together — A is the no-signup default, B is the
independent backstop.

### Option C — GitHub Actions scheduled check (independent, wired locally 31 Dec 2026)

`.github/workflows/uptime.yml` runs `scripts/uptime-check.mjs` on
GitHub's runners every 30 minutes against production `/healthz`,
requiring 2 consecutive failures (`--attempts 2
--retry-delay-ms 60000`: probe, 60 s pause, confirmation probe;
only the second failure alerts). The workflow passes the target as
`UPTIME_URL` (secret `UPTIME_URL`, legacy secret `HEALTH_URL` still
honoured, production URL as default) — the same name the script
reads. It is independent of both the Northflank
container and the owner's machine, which is the gap Options A/B
leave. Alerting and limits, honestly:

- A failed scheduled run is the alert; GitHub emails the owner
  about it only if their Actions notification settings allow it —
  verify once in Settings → Notifications.
- Optional webhook: set the repo secret
  `UPTIME_ALERT_WEBHOOK_URL` and the second failure also POSTs the
  Option A JSON alert. Without the secret nothing is sent.
- GitHub schedules run only from the default branch, can be delayed
  or dropped under load, and stop after 60 days without repo
  activity on forks. Detection latency is up to ~30 minutes plus
  delay: a backstop, not a pager. Option A (5-minute self-hosted)
  or B (external monitor) remains the faster path.
- Each run bills at least 1 Actions minute (~1,440 runs/month at
  this cadence); on a private repo widen the cron to hourly if
  minutes matter.
- The workflow file reaches origin only through the GitHub web UI;
  the schedule starts once it is on the default branch there. Until
  a scheduled run is seen in Actions, this is wired, not proven.
