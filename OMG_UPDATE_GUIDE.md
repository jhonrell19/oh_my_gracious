# Oh My Gracious — Salon feedback update (20 November 2026)

## Included in this ZIP

- The exact supplied pink/white salon logo was added as `assets/oh-my-gracious-logo.jpg` across guest, login, and application headers; salon name is larger.
- Registration now requires separate **first name** and **last name** fields (the backend combines them in the **existing** `users.full_name` column; no migration needed for these fields).
- Guest preview: “Want more designs? Create an account” link; dashboard's secondary **Open AR Try-On** button by **Book an Appointment** removed.
- Larger sign-in fields, and a floating **Sign out / Cancel** modal without navigating to a new page when JavaScript is available.
- Service & Time Availability: search by service name/category and by time/AM/PM. Recent System Activity: searchable and date/action filters.
- Duration-aware scheduling: a 90/120/180-minute booking consumes two/three hourly capacity slots, respectively, rather than just the starting slot. Bookings cannot span missing/inactive slots, lunch, past times, or full/closed hours.
- Customer cancellations: owner-configurable **15-minute-before-start** cutoff by default; never allow customer cancellation once service starts, is checked in, or online checkout has been initiated. Staff cancel/reject is also blocked after start, and paid/online-checkout bookings require review.
- Online-payment notice: customer-initiated cancellations are generally non-refundable, **except where the law requires otherwise**. The PDF/HTML receipt and history display the verified PayMongo payment reference; for GCash this is the PayMongo identifier, **not automatically the GCash app's own transaction reference**.
- Added `tests/scheduling-rules.php` and a safe-by-default slot-backfill tool.

## Installation using XAMPP on Windows

1. Back up the **entire working folder** and **export the live database from phpMyAdmin**. If the system already runs publicly, temporarily stop new bookings during migration.
2. Copy the updated project into `C:\xampp\htdocs\oh_my_gracious` (or merge only the changed files if existing user uploads and secrets are in that folder). **Do not delete** your existing `.env` or uploaded customer pictures. The ZIP intentionally does **not** include `.env`, `.git`, or private database dumps.
3. Keep your original `.env` settings and PayMongo keys. Ensure PHP's `mysqli` and MySQL/MariaDB are enabled in XAMPP.
4. **Before applying multi-hour slot reservations**, verify the `booking_slots` table allows multiple bookings to share a time and multiple time rows per booking. In phpMyAdmin, run `SHOW INDEX FROM booking_slots;`. If an old unique index named `uq_booking_slot` covers only `(slot_date, slot_time)`, and the current `booking_slots.id` is its primary key, back up the DB and execute:

   ```sql
   ALTER TABLE booking_slots
     DROP INDEX uq_booking_slot,
     ADD UNIQUE KEY uq_booking_slot_claim (booking_id, slot_date, slot_time);
   ```

   **Do not apply this query if that old index does not exist.** The current `production_schema.sql` already uses the correct structure.
5. Run a **dry-run** from the project folder (use `C:\xampp\php\php.exe` if `php` isn't on PATH):

   ```powershell
   C:\xampp\php\php.exe tests\scheduling-rules.php
   C:\xampp\php\php.exe tests\payment-validation.php
   C:\xampp\php\php.exe tools\backfill-duration-slots.php
   ```

   The backfill preview checks active future appointments against every hour they need. It will reject conflicting old appointments, lunch-crossing bookings, closed slots and capacity overflows. **Resolve and reschedule those cases with staff before running the backfill.**
6. While bookings are paused and the database backup is confirmed, run:

   ```powershell
   C:\xampp\php\php.exe tools\backfill-duration-slots.php --apply
   ```

   This updates claims and inventory in one database transaction. It is **not** automatically run on page load, to avoid altering bookings without owner oversight. Re-enable booking after successful completion.
7. Visit `http://localhost/oh_my_gracious/`, reload your browser with **Ctrl + F5**, and confirm the logo, login form and appointment pages.

## Acceptance tests

1. Register a new customer using separate first/last name. Confirm the profile retains the combined name.
2. Create a short 30-minute booking; it should reserve one hourly slot. Create a 90-minute service at 10:00 AM; it should reserve both 10:00 and 11:00 AM. A two-hour service at 11:00 AM should be rejected because the 12:00 lunch hour is absent.
3. Fill or close the second hour of a long service. The first hour should not be offered as a valid start for that long service.
4. Create an appointment at 3:00 PM, with the cutoff set to 15 minutes. A customer may cancel at 2:44 PM but not at 2:45 PM or once it starts. Check that customer **and** front desk cannot cancel an ongoing appointment.
5. Initiate PayMongo checkout and return without paying: the customer cannot cancel directly while the payment outcome is uncertain. Check a verified GCash/other online payment and view the receipt with the **PayMongo payment reference**.
6. From Customer/Staff/Owner dashboard, select Logout and verify a modal appears; choose **Cancel** and verify you stay logged in; repeat and confirm sign out.
7. Search services and time slots on the availability screen; search owner activity logs by actor, action, details and date.

## Decision needed from salon owner

“Within 15 minutes” is interpreted here as **up to 15 minutes before the appointment**, not 15 minutes after making the booking. The cutoff is configurable under **Owner → Salon Settings**. Confirm whether late cancellations should be **blocked/contact staff**, treated as **no-show**, or routed to an **owner approval request** before introducing fees or exceptions. This build uses the conservative *block/contact staff* policy. No cancellation penalties or automatic refunds are processed.

## Current testing limits

PHP syntax checks and isolated 13 scheduling and 21 payment checks passed in the update environment. Full end-to-end booking, payment and UI tests must be run on your XAMPP machine because the build environment has no MySQL/mysqli database available and cannot verify live PayMongo webhooks or existing bookings. Copying this ZIP does **not** automatically deploy updates to a hosted server or existing Git repository.
