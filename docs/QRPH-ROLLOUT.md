# Staff-verified QR Ph payments

## What this implementation does

This is the existing Oh My Gracious PHP/Supabase application, not a replacement checkout provider. The customer transfers money in their own payment app; the website cannot detect the transfer automatically. An active receptionist or owner checks the salon receiving account and confirms the report. No gateway API call is made by this flow, and no real transfer was made during development.

The salon is a single-tenant application: active `admin` and `super_admin` users have salon-wide review scope. The existing session, MFA and active-account checks run on every request. Customers can see only their own booking and report. If the application later becomes multi-salon, add tenant IDs and scope predicates before sharing staff accounts across salons.

Payment confirmation is restricted to approved, unpaid fixed-price bookings. The amount is the server-stored current amount due: the full fee when deposits are disabled, or the initial deposit snapshot when enabled. Staff cannot edit the amount while reviewing. A fee or ownership change requires reconciliation before review. `To Pay` is the application's existing equivalent of Unpaid; reversal uses `To Pay` plus `QRPH_REVERSED` without reopening a completed/cancelled appointment.

Payer reference and receiving-provider transaction ID are different fields. Both are normalized and protected against reuse after confirmation **or reversal**. Staff must put the receiving ID in both its field and the verification note. This prevents confirming the same received transaction using two different payer references. It cannot prove that a staff member actually inspected the dashboard; that remains their responsibility.

## Files (complete source)

| File | Purpose |
|---|---|
| `supabase/migrations/20261202150207_staff_verified_qrph.sql` | Additive tables, RLS, constraints, partial unique indexes, immutable history trigger |
| `backend/qrph-rules.php` | Reference, image signature, note and transition validation |
| `backend/qrph-helper.php` | Feature readiness, booking amount/ownership helpers and staff guards |
| `backend/qrph-image.php` | Signed-in GET/download and owner-only POST upload |
| `backend/qrph-claim.php` | Customer POST report, no financial status update |
| `backend/qrph-review.php` | Staff POST confirm/reject/reverse in one transaction with audit and notification |
| `backend/payment-integrity.php` | Evidence checks for real collections and completion |
| `qrph-payment.php` | Customer status page and payment dialog |
| `qrph-review.php` | Staff queue, matching instructions and review controls |
| `qrph-settings.php` | Owner upload, replacement and preview |
| `tests/qrph-rules.php` | PHP rules and endpoint guard tests |
| `tests/qrph-db.cjs` | Isolated PostgreSQL migration/invariant tests; never contacts Supabase |

Integration changes are in `booking-history.php`, `admin-bookings.php`, `payment-settings.php`, `receipt.php`, `backend/cancel-booking.php`, `backend/paymongo-helper.php`, `backend/update-booking-status.php`, `backend/record-balance.php`, `backend/faculty.php`, and `backend/notification-helper.php`. The notification helper now accepts the existing PostgreSQL adapter as well as MySQL; its former MySQL-only type would throw on Supabase transactions.

All complete files can be opened from the PR branch, using GitHub's **View file** / **Raw** actions. No credentials or QR image are committed.

## Deploy and setup

1. Review this change and back up the database. The prior faculty migration is a dependency. The target is the already verified `omg_staging` schema; despite the name, this is the connected salon schema, so do not assume it is disposable.
2. Obtain separate production migration approval. Apply the migration through the established migration process. Do not run the isolated test fixture against production. The migration may be applied twice; existing claims are never reset.
3. Run the tests and review CI before merging. A master merge may automatically deploy on Render. Verify build completion before use. PostgreSQL and PHP GD are required; the existing Dockerfile installs them. This feature remains unavailable on the old MySQL path.
4. Owner: Payments > Staff-verified QR Ph setup. Upload the real receiving QR (PNG/JPEG/WebP up to 2 MB). The server checks signatures and decodes/re-encodes to PNG, rejects oversized dimensions, stores bytes/hash in the private database, and serves them only to authenticated users with `Cache-Control: private, no-store` and `nosniff`.
5. Scan the preview from another phone and verify the receiving business/account name. Ensure the provider permits this receiving QR and supports the rehearsal amount. Replacing a QR does not erase existing claims; keep access to the old receiving dashboard.
6. Customer: Booking History > approved unpaid booking > Pay Online. Save/scan QR, pay exact amount, report payer reference and payment time in Philippine time. Status stays unpaid and displays waiting for staff.
7. Staff: Appointments > QR Ph payment to check. Check the authenticated receiving transaction list. Match exact amount/time; payer reference may differ from receiving Ref Num. If ambiguous, investigate rather than confirming. Enter receiving transaction ID and a 5–500 character note containing that ID, then Confirm.
8. The customer gets an in-app update and verified receipt. Rejection shows the note and allows another report (maximum five per booking per rolling 24 hours). Reversal preserves the original confirmation and reason, reserves both references permanently, and marks the payment unpaid. **It does not execute a refund.** Reconcile any separately collected balance before reversal; this flow refuses to erase that balance silently.

## Rehearsal with an explicitly authorized real transfer

- Upload and inspect the receiving QR; verify recipient identity.
- Create a dedicated temporary test service priced at PHP 1, if the receiving provider permits that amount. Prefer this over repricing a real service. Record the original settings first. Existing booked fees are snapshots and will not change when the catalog changes.
- Make a new customer booking for that service and have staff approve it. Keep deposits disabled, or confirm that the amount shown is PHP 1.
- From another phone/account, pay PHP 1 and keep the successful app receipt. Do not assume an unregistered account has unrestricted payment capabilities; check the receiving account itself.
- Submit the reference and payment time. Verify that it is still unpaid while waiting.
- Staff locate the actual incoming PHP 1 credit, match time/amount, enter the receiving transaction ID in both field and note, and confirm.
- Verify receipt, audit log, notification, and live report. Retry the reference on another booking: confirmation must fail.
- If rehearsing reversal, first perform/verify any refund separately through the provider, then record the reason/reference. The website does not move money back.
- Restore original real service fees/settings, or deactivate the temporary PHP 1 service. Preserve the payment and audit history; never delete evidence to tidy a demonstration.

## Automated tests

Preparation results: PHP syntax/JavaScript parsing passed; existing rule suites passed; 31 QR Ph PHP checks and 30 isolated PostgreSQL checks passed. A 390px mobile headless Chromium fixture verified the QR dialog, exact amount, Save QR link and single report POST. Its submission was stubbed: no real transfer or production claim was made.

```sh
php tests/qrph-rules.php
npm install --no-save --package-lock=false --ignore-scripts @electric-sql/pglite@0.3.14
node tests/qrph-db.cjs
```

The isolated test applies the migration twice and checks duplicate submitted claims, reused payer and provider references (including after reversal), immutable fields/reviews, no DELETE, invalid transitions, reviewer/role requirements, positive/current fees, rate limits, singleton/size rules, RLS and anonymous denial. Real receiving-account matching, actual PHP/PostgreSQL integration and actual money transfer still need the rehearsal; unit/database tests cannot certify those.

## Reporting and release behavior

Live collections and appointment completion require evidence of recorded staff cash, a verified live gateway event, or a confirmed QR claim matching the payment. Completion also requires the full service balance. Sandbox receipts remain explicitly labeled TEST, and sandbox reports are separate; sandbox money cannot authorize a real completion. Historical online records with missing trusted metadata are not automatically promoted to live revenue. This is intentional: reconcile them before relying on their financial status.

## Rollback and gateway upgrade

Rollback by hiding the new UI/deploying the prior code **after reconciling submitted QR reports**. Retain the two tables and audit trigger; do not delete claims, reset references, or reinterpret QRPH_VERIFIED as an unverified manual payment. Prefer a forward fix if real QR receipts already exist.

Once the business has the provider's required registration/verification and live API keys, use the existing server-created Checkout and signed webhook flow. Keep QR Ph as an explicit fallback, with one selected payment route per booking. Never allow an open gateway checkout and a submitted manual claim to race. This branch blocks gateway/cash/cancellation actions while a QR report is submitted and only accepts QR reports when the stored payment is not an initiated gateway payment. Never derive Paid from a return URL or customer flag.
