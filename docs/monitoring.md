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
official-source status, and external-service status. Service
status is derived from configuration presence (configured / not
configured) plus the last recorded external failure per service —
secret values are never displayed.

## Uptime checks and alerts

`GET /healthz` is the public uptime probe: `200 {"status":"ok"}` when
the app booted and can reach its database, `503 {"status":"error"}`
otherwise, throttled per IP, and it exposes no versions or counts.
Point any external monitor at
`https://learn-to-drive.sumitkc74.com.np/healthz` every 5 minutes
with an alert after 2 consecutive failures (one failure can be a
deploy restart). Creating that monitor account is an owner action;
no code change is needed. The existing once-daily health check stays
as the silent backstop, and `/admin/health` remains the detailed
view (failed jobs, recent errors, external failures) once signed in.
Alert rule of thumb: healthz down = site down; healthz up but
external-failure entries rising = a provider (Gemini, gateway, mail,
push) is failing while the site itself is fine.
