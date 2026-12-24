# Stripe Checkout: setup, launch, and support

Stripe Checkout takes card payments on Stripe's hosted page. Bank transfer remains a separate option. Deploying the code or adding secrets does not activate card payments: the brand switch and the edition policy both need to allow them.

## 1. Get two secrets from Stripe

Use the correct business account in the [Stripe Dashboard](https://dashboard.stripe.com/). Use a sandbox for testing, either on staging or via the [production-host test procedure](#test-on-the-production-host-no-staging-server). For real payments, complete Stripe's account activation and use live mode. Use the **same Stripe account and mode** for the two secrets below.

1. **API secret key:** Open [API keys](https://dashboard.stripe.com/apikeys). Reveal or create a server-side secret key (`sk_test_…` or `sk_live_…`). Haleef also accepts a restricted key (`rk_test_…` or `rk_live_…`) that can create and retrieve Checkout Sessions. Prefer the restricted key where practical and validate its permissions on staging. Haleef does not use a publishable `pk_…` key.
2. **Webhook signing secret:** Open **Workbench → Webhooks → Create event destination**. Choose **Your account** and **Snapshot** events. Use `https://www.haleefglobal.com/payments/stripe/webhook` for production, or the same path on your staging HTTPS host for sandbox testing. Subscribe to:

   - `checkout.session.completed`
   - `checkout.session.expired`
   - `checkout.session.async_payment_succeeded`
   - `checkout.session.async_payment_failed`

   Save the destination, open its details, and reveal its **Signing secret** (`whsec_…`). Each destination has its own secret. Don't use a sandbox destination's secret, or one printed by the Stripe CLI, for the live Dashboard destination.

Stripe references: [API keys](https://docs.stripe.com/keys), [webhook destinations](https://docs.stripe.com/webhooks), [sandbox testing](https://docs.stripe.com/testing).

## 2. Add the secrets on the server

On the production droplet, edit the persistent environment file as an authorized operator:

```bash
sudoedit /var/www/haleefglobal/shared/.env
```

Update existing entries instead of adding duplicates. Replace placeholders with the real secrets. Leave all unrelated settings intact.

```dotenv
APP_ENV=production
APP_URL=https://www.haleefglobal.com
STRIPE_MODE=live
STRIPE_PRODUCTION_TEST_EDITION_ID=
STRIPE_SECRET_KEY=<live secret or restricted API key>
STRIPE_WEBHOOK_SECRET=<live destination signing secret>
STRIPE_PAYMENT_ALERT_EMAIL=team@haleefglobal.com
```

The alert address is optional; it defaults to `team@haleefglobal.com`. Keep the env file private (`haleef-deploy:haleef-app`, mode `640`). Do not put secrets in Git, GitHub Actions inputs, the Learning Console, screenshots, chat, or shell commands. On a separate staging install use its own HTTPS `APP_URL`, `APP_ENV=staging`, `STRIPE_MODE=test`, and matching sandbox secrets. On production, test checkout requires an explicit edition ID and an authenticated admin.

Check the deployed configuration and review the worker schedules:

```bash
sudo -u haleef-deploy /usr/bin/php /var/www/haleefglobal/current/bin/send-registration-emails.php --check-stripe
sudo crontab -u haleef-deploy -l
```

The preflight checks local configuration and database prerequisites without sending mail or contacting Stripe. It cannot prove that the API key has the required permissions or that webhook delivery works. The registration email worker should run every minute, and the unpaid-order expiry worker preferably every five minutes for card payments. Verify their log files are writable by the cron user; update existing entries rather than adding duplicates. See [Production deployment](PRODUCTION_DEPLOYMENT.md) for worker and logging setup.

## 3. Enable card payment for a pilot edition

1. Sign in to the [Learning Console](https://www.haleefglobal.com/admin). Under **Editions → edit edition → Payment options**, set other bookable or scheduled editions to **Bank transfer only** before you flip the brand switch. **Use brand settings** inherits the enabled brand methods, so it is not a bank-only policy.
2. Set the pilot edition's **Payment options** to **Bank transfer and card**. Keep bank transfer enabled and configured.
3. Under **Payment methods → Stripe Checkout**, tick **Accept new card registrations** and click **Save Stripe settings**. Both the brand switch and the edition policy must allow card payments. The edition also needs a supported currency, a positive price, and a start time more than 75 minutes away. Haleef checks that the registration email sender is configured for Brevo.
4. Open the pilot edition's public registration page and verify both choices. Check one bank-only edition to confirm it still offers only bank transfer. Review any future editions that inherit brand settings before opening them for booking.

## Test on the production host (no staging server)

**Use this before launching live card payments, or in a maintenance window.** The installation uses one Stripe mode and one webhook secret at a time. If Stripe is already live, disable new card registrations first and keep the live credentials in place until outstanding live Checkout Sessions are completed or expired and pending webhook deliveries are reconciled. Don't switch modes with an unreconciled payment. Leave bank transfer enabled for real editions that accept it.

1. Create a dedicated **TEST — Stripe Checkout** programme and edition. Publish both, open registration, set the edition to **Card only**, and pick a supported currency, a positive price, and a start more than 75 minutes away. Do not use an actual course, real delegate contacts, or a real promo code. The edition page may be visible publicly while published, but only a signed-in Learning Console admin can book via test Stripe. Find its numeric ID in the edit URL: `/admin/editions/123/edit` → `123`.
2. In your Stripe **sandbox**, create the webhook destination at the same production URL using the four events in step 1 above. Copy that destination's sandbox signing secret. Edit `/var/www/haleefglobal/shared/.env`, keep `APP_ENV=production` and the existing HTTPS `APP_URL`, and use:

   ```dotenv
   STRIPE_MODE=test
   STRIPE_PRODUCTION_TEST_EDITION_ID=123
   STRIPE_SECRET_KEY=<sandbox sk_test_ or rk_test_ key>
   STRIPE_WEBHOOK_SECRET=<sandbox destination whsec_ secret>
   ```

3. Run the preflight from step 2. In **Admin → Payment methods**, check for **Production sandbox** and the expected edition number, then enable **Accept new card registrations**. In the same browser and hostname where you're signed in as admin, open the test edition's registration page and use a [Stripe test card](https://docs.stripe.com/testing#cards). In a signed-out window, verify that Stripe isn't offered even on the test edition.
4. Test orders, attendees, seats, and email jobs are real **Haleef** records in the production database; only the Stripe payment is simulated. Use inboxes you control. The booking, admin order, and email are labeled as test. Keep them out of real attendance, revenue, and export totals.
5. When done, close registration and unpublish the test edition. Turn off new card registrations and let test sessions and webhook deliveries finish. Then clear `STRIPE_PRODUCTION_TEST_EDITION_ID` and either leave Stripe disabled or restore `STRIPE_MODE=live` and **both** live secrets. Run the preflight and review edition policies before enabling real cards again.

## 4. Verify before taking live payments

Complete these checks on staging or the dedicated production-host sandbox edition. Never enter a test card into a live-mode Checkout Session.

- Pay for a booking, then check that **Admin → Orders** shows it as paid, the seats are confirmed, and the booking contact receives the confirmation through the registration email worker. A Stripe booking does not get a bank-transfer invoice.
- Complete a payment without returning to Haleef in the browser. The verified webhook should still confirm it. In **Workbench → Webhooks**, inspect the successful delivery (`204` for a processed event). Resend that event once in the sandbox and confirm there is no duplicate payment or confirmation email.
- Cancel out of Checkout and verify the original booking can resume. Let another booking expire and verify its held seats are released. Run a bank-transfer booking and confirm its invoice and manual payment flow still work.

For the first authorized live transaction, check the matching Stripe payment, webhook delivery, booking status, and email delivery. A browser return by itself is not proof of payment.

## 5. Pause payments or investigate a mismatch

- **Pause new card bookings:** Clear **Accept new card registrations** and save, or set just the affected edition to **Bank transfer only**. Leave the live keys and webhook in place so in-flight sessions and Stripe delivery retries can still be reconciled.
- **Stripe says paid but the booking is not confirmed:** Don't ask the customer to pay again. Compare the booking and Stripe payment references in **Orders** and check the matching live webhook delivery in Workbench. After fixing the delivery issue, resend the original event from Stripe. Escalate a mismatched amount, currency, or booking to the ops address and reconcile before granting seats.
- **Booking paid but email missing:** Check the registration email queue, the registration worker log, and Brevo's transactional logs in that order. Don't change payment state to resend mail.
- **Refunds and disputes:** Handle them in Stripe and reconcile the booking manually. Haleef does not automatically synchronize those changes.
