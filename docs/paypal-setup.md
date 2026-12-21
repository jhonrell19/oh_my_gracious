# PayPal setup (Oh My Gracious)

PayPal is the card / PayPal-account payment option. Customers see **Pay with PayPal / card** in Booking History. When PayPal confirms the payment, the booking is marked **Paid**, PayPal's transaction ID is saved as the reference number, and the receipt email, SMS and staff notification go out automatically.

Never paste keys in chat, GitHub or screenshots. Add them only on Render → oh_my_gracious → Environment.

## 1. Create the PayPal Business account (once)
1. Go to paypal.com/ph → **Sign Up** → **Business Account** → **Casual sellers and freelancers** (no DTI/SEC needed).
2. Business name: your own name or "Oh My Gracious". Category: Beauty / Services. Leave the registration number blank.
3. Confirm the email. Payments go to this account's PayPal balance.

## 2. Sandbox (fake money, for testing)
1. Go to **developer.paypal.com** and log in with the same account. Switch the toggle to **Sandbox**.
2. **Apps & Credentials** → open "Default Application" (or Create App) → copy **Client ID** and **Secret**.
3. On Render → Environment, add:
   - `PAYPAL_MODE` = `sandbox`
   - `PAYPAL_CLIENT_ID` = (sandbox client ID)
   - `PAYPAL_CLIENT_SECRET` = (sandbox secret)
4. Save. Render redeploys.
5. Test buyer: developer.paypal.com → **Testing Tools → Sandbox Accounts** → the `...@personal.example.com` account (click it to see its password). Use it to pay.
6. Sandbox receipts say **TEST PAYMENT** and do not count as revenue.

## 3. Live (real money)
1. developer.paypal.com → toggle **Live** → **Apps & Credentials → Create App** (Merchant) → copy the live Client ID and Secret.
2. On Render set `PAYPAL_MODE` = `live`, the live `PAYPAL_CLIENT_ID` and `PAYPAL_CLIENT_SECRET`, **and** `PAYPAL_LIVE_ENABLED` = `YES`. Without that last switch the system stays in sandbox.
3. You cannot pay your own PayPal account. A groupmate must pay the test with their own card or PayPal account, on a device not logged in to the business account.

## 4. Webhook (recommended backup)
If a customer closes the page right after paying, the webhook still marks the booking paid.
1. In the PayPal app (sandbox or live) → **Add Webhook**.
2. URL: `https://oh-my-gracious.onrender.com/webhooks/paypal.php`
3. Events: **Checkout order approved**, **Checkout order completed**, **Payment capture completed**.
4. Copy the **Webhook ID** → Render `PAYPAL_WEBHOOK_ID`.

## 5. Defense test charge
While the test charge is on, PayPal charges **PHP 10** (PayPal's own fee is more than PHP 1). The booking and receipt still show the real price. Optional: `PAYPAL_TEST_CHARGE_CENTAVOS` (e.g. `1000` = PHP 10).

## Rules the system follows
- The server sets the amount and creates the order. The browser never decides a booking is paid.
- Only the order saved for that booking can be captured. PayPal's answer must say COMPLETED, with the exact amount, PHP currency and this booking's reference.
- Retries cannot charge twice (PayPal-Request-Id). A booking cannot have a PayMongo checkout and a PayPal order open at the same time.
- Webhooks are checked with PayPal's signature service, then the order is read again from PayPal.
- Every order and payment is recorded in the audit log.

## Limits
- GCash and Maya cannot pay through PayPal. Use the QR Ph option for those.
- PayPal keeps about 3.4% plus a fixed fee per payment.
- Refunds are made in the PayPal dashboard. Staff then update the booking themselves.
