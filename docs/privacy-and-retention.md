# Privacy and retention

## What personal data exists
Account (name, email, phone, profile image), learning activity
(practice attempts, bookmarks, bookings), payments (amount, gateway
reference, manual-payment screenshot for admin review), support
tickets, study-chat turns, notifications, and operational logs
(AI usage metadata, errors). Demo accounts are throwaway and pruned
after 24 hours; demo/simulated activity never counts as real users or
revenue.

## Learner controls
- Data-deletion request page (public, throttled) and account
  deletion in settings; admin processing removes/anonymises the
  account's personal data. Deleting an account revokes its API
  tokens.
- Password reset / suspension / admin password change revoke all
  API tokens. API tokens always carry an expiry; `/api/user` returns
  only safe profile fields.
- The offline pack contains public content only — no personal data —
  so the service worker may cache it.

## Automatic retention (`privacy:prune-retention`)
Runs daily 02:50 Nepal time; windows live in
`backend/config/retention.php` and are pinned by
`SliceBBackendProdTest`. `--dry-run` reports counts only.

| Data | Kept |
| --- | --- |
| Expired API tokens | deleted at expiry |
| Idle database sessions | 30 days |
| Password-reset tokens | 7 days |
| Failed queue jobs | 30 days |
| AI usage logs (no prompt text) | 365 days |
| Premium study-chat turns (learner text) | 180 days |
| Read in-app notifications | 180 days (unread kept) |
| Demo accounts and private demo copies | 24 hours |

Never pruned by retention: payments, bookings, audit logs, learning
content. Those are removed only through account/data deletion or an
explicit admin action, so financial and accountability records stay
intact.

## Logging hygiene
Monitoring logs strip credential-shaped keys and truncate messages;
no request payloads, headers or secret values are logged
(docs/monitoring.md). API errors return plain English, never raw
exception text.
