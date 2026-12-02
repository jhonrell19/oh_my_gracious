# Faculty readiness implementation and rollout

This branch builds on merged PR #7. It is not a claim that every production workflow has been tested or that new policies are active.

## Included

- Booking steps with Back/Next, retained selections, final review, deposit/balance summary, and a session request token to prevent repeated submissions in the same session.
- Ten-row customer history, newest creation first, server-side full-history search, debounced search, and owner/staff customer history.
- Owner calendar with appointment details, grouped navigation, service add dialog, service validation and full-catalog search.
- Dated technician working periods, breaks/days off, assignment and approval dialogs, transaction locks and duration/overlap checks. Existing approval continues while enforcement is off.
- Configurable deposits for newly created fixed-price bookings, balance collection at the salon, printable receipts with references, timestamps, totals, remaining balance and test labels.
- Payment-date collection reports, purchased service quantities, popular services, booking trends, comparisons and a deliberately limited projection. Test and unclassified historical online payments are excluded from live revenue.
- Durable encrypted payment settings and new design previews in the private PostgreSQL schema. Existing local-file fallbacks remain.
- Additive migration and CI rule tests. No existing booking/payment history is deleted or repriced.

## Production gate

Do not merge until the staging acceptance checklist below passes and migration approval is recorded. Render has previously deployed a merge automatically; treat merge as potentially deploying. No production migration or deployment is performed by this branch.

1. Back up the database and verify recovery access. Keep the existing APP_KEY; changing it prevents decryption of stored secrets and authenticator data.
2. Use a separate staging database/schema and PayMongo TEST account. This migration explicitly targets `omg_staging`; adapt and review the schema name for an isolated clone before applying it. Never point staging at the live payment webhook.
3. Review and apply `supabase/migrations/20261202073442_faculty_readiness.sql` with the approved migration connection, separately from the web deployment. It is transactional and repeatable, creates private RLS-enabled tables, and starts deposits and technician enforcement disabled. It does not reset accounts, passwords or payment keys.
4. Deploy the feature branch to staging; run the acceptance checklist. Optional faculty functions require the PostgreSQL adapter; XAMPP/MySQL retains the existing path.
5. After separate production approval, apply the reviewed migration and deploy this commit. Verify database, login and booking health before turning on policies.
6. In owner Payments, verify/save the existing intended merchant configuration after migration to persist it in encrypted database storage. This does not automatically import an old encrypted file. Keep API keys and the APP_KEY out of GitHub and logs. Ensure the permanent Render webhook URL and corresponding signing secret match the same merchant and mode.
7. Configure technician work periods. Assign all future Pending/Approved/Checked-in bookings using Review & Assign before enabling scheduling enforcement. Unavailable technicians must be rescheduled or given valid working windows first.
8. In Technicians > Booking policies, explicitly decide the cancellation cutoff. The proposed 50 minutes means **before appointment start**. The migration leaves the existing cutoff unchanged.
9. Explicitly approve deposits before enabling them. The proposed default is PHP 500, deducted from the total; a total below PHP 500 is paid in full. Estimated-price services retain salon payment. Only new bookings receive new deposit terms.
10. Use a fresh test booking to verify confirmation, webhook, receipt, balance and reporting, then repeat approved live acceptance without fabricating payment statuses.

## Verification performed during preparation

- 97 PHP files parsed for PHP 8.3 syntax; standalone and eligible inline JavaScript parsed.
- PHP rule suites cover payment validation (21 checks), scheduling (13), security (15), faculty deposit/collection rules (10), PostgreSQL compatibility and production webhook URL.
- An isolated PGlite PostgreSQL fixture applies the migration twice, rejects five invalid writes, checks RLS on four private tables, and denies anonymous secret access.
- A headless Chromium mobile fixture passed technician selection, availability loading, deposit/balance review, Edit retention and one confirmed POST, with no browser JavaScript errors. This uses stubbed availability and submission, not the hosted backend.
- These checks do not replace testing against the hosted database or PayMongo. No live charges or customer emails were sent.

## Acceptance checklist before release

1. Customer, staff and owner login/logout; staff authenticator and recovery remain unchanged.
2. Registration, password visibility, validation, phone requirement, and mobile layout.
3. Service add/edit, duplicate rejection, price ranges and relevant nail pricing.
4. Wizard Back/Next and final review retain service quantities, technician, date/time and design.
5. Repeated Confirm/refresh does not create another booking in the same session.
6. Long services reserve the full duration and do not cross salon closing hours.
7. Technician day off, break, overlap and inactive technician are rejected on the server.
8. Two concurrent booking/assignment attempts cannot claim overlapping time for one technician.
9. Staff schedule changes and rescheduling preserve existing appointments or reject conflicts.
10. Approval/assignment works before and after scheduling enforcement activation.
11. History pagination/search finds older records beyond the first ten; owner customer history stays role-protected.
12. Cancellation cutoff boundary and started/checked-in/online checkout restrictions remain enforced.
13. Test deposits for totals below/equal/above PHP 500, fixed and estimated services.
14. PayMongo success, abandoned checkout, duplicate webhook, invalid signature, wrong currency/amount/mode and delayed webhook. Never mark Paid from the return URL alone.
15. Receipt is available only for verified Paid records and authorized customers/staff. Test label, total/deposit/balance/reference/date and print output are correct.
16. Remaining balance can be recorded only once, and reports count it on its collection date without counting service quantity twice.
17. Live reports exclude test/unclassified online records; empty periods and projections behave sensibly.
18. Save a design and payment settings, redeploy staging, and verify persistence and ownership checks.

AR additionally needs real-camera testing on the target phone/desktop: permission, model download, hand tracking, lighting, orientation, photo upload and fallback. No AR tracking accuracy improvement is claimed in this branch.

## Known limits and rollback

Session tokens prevent normal duplicate clicks while PHP holds the session lock; they are not a database-wide idempotency ledger across lost sessions or a process crash immediately after commit. Payment checkout and webhook keep their existing stronger idempotency controls.

Existing online history without verified mode metadata is deliberately classified as unknown. Do not relabel it live merely to increase dashboard totals. Historical filesystem images are not automatically copied to the database; only newly saved previews use durable storage.

Rollback before deposits are activated: deploy the prior commit and retain additive tables; do not drop tables or delete data. After any deposit checkout has been created, do not blindly roll back to the old full-payment webhook: disable new checkout creation, reconcile outstanding sessions, and retain a webhook handler that understands deposit amounts. Prefer a forward fix. Never delete payment records to make rollback appear successful.
