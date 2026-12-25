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
