# Haleef Website

A lightweight, reusable PHP website for Haleef.

### Cookies and browser storage

By default the public site has no optional analytics or advertising cookies. With no GA4 Measurement ID, the notice is informational and only remembers dismissal. Ordinary public pages do not create a PHP session; form, booking and login flows use the essential session cookie where required. See `/cookies` for the published description. Fonts and stock images are served locally, and course media uploads come from Haleef's resource hosts.

### Optional Google Analytics 4

1. In GA4, use **Admin → Data streams → Web** to create or open the Haleef web stream. Turn **Enhanced measurement off** so Google does not automatically collect URLs, form events or outbound link destinations. Keep Google Signals, ads personalisation and Google Ads destinations off. This integration is analytics-only.
2. Set `GA4_MEASUREMENT_ID=G-...` in the production shared `.env` after checking the policy disclosures. Use the Measurement ID, not a GTM container ID or API secret. Do not paste a separate Google tag into a template. Leave the variable blank to disable the integration.
3. Verify in a clean browser: before choice or after **Reject analytics**, there should be no Google tag or analytics requests and no new GA cookies. After **Accept analytics**, check Realtime for the test page view. Then withdraw through **Cookie settings** and verify subsequent requests are stopped.

Tracked events are `page_view` on allowlisted public pages, `agenda_request` and `contact_enquiry` for successful form results, `begin_checkout` for a booking CTA click (not a purchase), and `whatsapp_click`. Do not treat opted-in counts as totals. Admin is the source of truth for bookings and enquiries. Private registration, booking, invoice, login and admin pages never load the tag. No form inputs, raw query strings, or referrer URLs are passed to the tag. Use allowlisted source labels (`newsletter`, `brevo`, `linkedin`, `google`, `facebook`, `instagram`) and medium labels (`email`, `social`, `organic`, `referral`) if adding campaign links.

Before adding pixels or embeds that require consent, implement separate opt-in controls and update the disclosures. Do not add replay, keystroke capture or advertising tags to this analytics category.

## Run locally

To enable the floating WhatsApp contact button, set `WHATSAPP_NUMBER` in `.env` (on production, edit the shared `/var/www/haleefglobal/shared/.env`). Use the full international number with country code, digits only. Leave it blank to hide the button. The configured number is public in the WhatsApp link.

```bash
php -S localhost:8000 router.php
```

Open `http://localhost:8000`.

## Hosting

Upload the project contents to a PHP 8.1+ host with the PDO MySQL and Fileinfo extensions. The contact form uses Brevo's transactional HTTPS API and requires PHP cURL and `BREVO_API_KEY`. Set `CONTACT_EMAIL_FROM` to a verified Brevo sender, or leave it blank to reuse `AGENDA_EMAIL_FROM`. On production, set these in `/var/www/haleefglobal/shared/.env`. Enquiries go to `team@haleefglobal.com` and replies go to the visitor. This works independently of the agenda email worker and does not require local sendmail.

`index.php` is the application front controller and `router.php` provides the same route handling for PHP’s built-in server. Apache/LiteSpeed can use the included `.htaccess` to pass non-file requests to the front controller. Nginx should use `try_files $uri $uri/ /index.php?$query_string;`.

## Before launch

- Confirm the final logo spacing and prepare an alternate dark-on-light logo if required.
- Confirm LinkedIn company URL and contact email.
- Add approved partner logos, event photography, testimonials and verified statistics.
- Connect analytics and review privacy/terms with a UAE legal professional.
- Configure SMTP or a transactional email provider for reliable form delivery.

## Haleef Learning Console

The repository now includes the first training-management foundation: database-backed trainings and editions, public bank-transfer registrations, orders, attendees, configurable payment methods, manual payment confirmation and private payment evidence.

1. Copy `.env.example` to `.env` and configure the MySQL connection.
2. Create the empty database and a least-privilege application user.
3. Run `php bin/migrate.php`.
4. Run `php bin/create-admin.php` and enter the first administrator details.
5. Sign in at `/admin/login` and configure the bank-transfer details before opening an edition.

Run `php bin/expire-unpaid-orders.php` from cron at least hourly. It releases seats held by unpaid bank-transfer orders after their configured payment deadline.

### Stripe card payments (optional)

See the [Stripe activation runbook](docs/STRIPE_RUNBOOK.md) for the Dashboard, server, and edition setup.

- Stripe is disabled by default. **Admin → Payment methods** controls the brand-level switch. **Admin → Editions → Payment options** can inherit those methods or restrict an edition to bank transfer, card, both, or neither. An edition cannot override a disabled brand method. V1 uses card-only Stripe Checkout and a two-decimal currency allowlist.
- Test on an isolated staging site/database with `APP_ENV=staging`, `STRIPE_MODE=test`, and test keys. Production rejects test-mode checkout. Set `APP_URL` to the site's canonical HTTPS origin. Set `STRIPE_SECRET_KEY`, `STRIPE_WEBHOOK_SECRET`, and optionally `STRIPE_PAYMENT_ALERT_EMAIL` in server secrets (production: shared `.env`). Do not commit credentials or put them in admin fields. Use a separate production signing secret and live API key when explicitly launching live.
- In Stripe Workbench, create an HTTPS webhook endpoint at `/payments/stripe/webhook` in the same mode/account as the API key. Use **snapshot** events `checkout.session.completed`, `checkout.session.expired`, `checkout.session.async_payment_succeeded`, and `checkout.session.async_payment_failed`. Only a verified, paid session confirms the booking. Keep delivery enabled for existing checkouts even if you hide Stripe for new bookings.
- Run `php bin/send-registration-emails.php --check-stripe` from the deployed release as the runtime user. This checks configuration without sending anything. Run the existing registration email cron and the unpaid-order expiry cron (prefer every five minutes for card payments). Payment notifications use the verified registration sender; payment exceptions notify the booking contact and the ops address.
- Check one successful Stripe test payment, a cancelled browser return (resume the same booking), a completed payment without a browser return, a webhook replay, and an expired booking. Verify that bank transfer still works before enabling live card payments. A paid Stripe order does not generate a bank-transfer invoice. Refunds/disputes and manual reconciliation happen in Stripe and require staff follow-up; automatic refund synchronization is not part of V1.

### Promo codes

Use **Admin → Promo codes** to create a 1–99% discount, enable or disable it, set optional dates and a total-use limit (use `1` for a globally single-use code), and scope it to all programmes or one programme. A private code requires a list of eligible booking-contact emails. This matches the entered email; it does not verify inbox ownership.

Each normalized booking-contact email may use a given code once, even across editions. The discount applies to all delegates in the booking. A pending bank transfer reserves the use; a paid booking keeps it, and cancellation (including the existing unpaid-order expiry job) releases it. Checkout, the saved order, and the invoice use the same discounted total. Editing or disabling the code does not change existing orders. Codes cannot be stacked.

### Bank-transfer invoices and registration emails

Deploy through Actions; it bundles the locked Composer dependencies and the deploy script applies the additive migration. For local development, run `composer install`. The PDF renderer needs PHP DOM, GD and Mbstring on both the web and CLI runtimes (e.g. `php8.3-xml`, `php8.3-gd`, `php8.3-mbstring` on the droplet).

1. Verify the beneficiary, bank, IBAN, SWIFT/BIC, payment window and instructions in **Admin → Payment methods**. The bank details are taken from that configuration and copied into each invoice at issue time.
2. In `/var/www/haleefglobal/shared/.env`, set the approved `INVOICE_ISSUER_NAME`, `INVOICE_ISSUER_ADDRESS` and, if applicable, `INVOICE_ISSUER_LICENSE`. Set `INVOICE_REPLY_TO` and use the existing `BREVO_API_KEY` with a verified `REGISTRATION_EMAIL_FROM` (defaults to `AGENDA_EMAIL_FROM`). The sample's bank details, invoice numbering and company seal are not production settings. This generates a payment request, not a VAT invoice or paid receipt. Confirm the approved invoice format with your accountant before activating.
3. Run `sudo -u haleef-deploy /usr/bin/php /var/www/haleefglobal/current/bin/send-registration-emails.php --check`. It sends nothing. Then add the following via `sudo crontab -u haleef-deploy -e`, preserving existing entries:

   ```cron
   * * * * * /usr/bin/php /var/www/haleefglobal/current/bin/send-registration-emails.php >> /var/www/haleefglobal/shared/storage/logs/registration-email.log 2>&1
   ```

4. Set `BANK_TRANSFER_INVOICES_ENABLED=1` in the shared environment file. Make one test booking to an inbox you control and check the PDF, bank instructions, delivery and admin status.

New bank-transfer orders issue one invoice for the whole group. The registration session and signed-in admins can download it; there is no publicly served invoice file. Each delegate receives a separate email. Only the first delegate (the booking contact) receives the PDF. Admin Orders shows queue status and lets admins retry failed pending-payment notifications. PDFs are stored in MariaDB; protect database backups as customer data. Existing orders are not backfilled or emailed automatically.

If a PDF is missing, open the specific booking under **Admin → Orders**. “No automatic invoice was issued” means no PDF exists, and changing browsers or starting the worker will not create one. If automatic issuance is disabled, run the preflight and check the shared environment setting before making a fresh test booking. If staff can download the PDF but the customer cannot, check the original booking session or the booking contact’s email.

### Email templates and contact enquiries

Use **Admin → Email templates** to edit Markdown and preview the HTML and plain-text versions using sample data. Existing agenda template copy is kept. New jobs save the versions rendered at the time of queueing; saving a template does not alter old jobs. Place agenda and enquiry URL placeholders on their own line. Sender, recipients, reply-to and invoice attachments are not template settings.

Public contact form submissions are recorded in **Admin → Contact enquiries** and independently queued for a staff notification. Replies go to the visitor. The existing agenda or registration cron entry also drains contact notifications (either is sufficient); ensure one is running. The contact sender still uses `CONTACT_EMAIL_FROM` or falls back to `AGENDA_EMAIL_FROM`, with the existing Brevo key. There is no public auto-reply or marketing opt-in. Older enquiries sent before this release remain in the original mailbox; they were not previously stored by the app.

Use the admin list filters for viewing subsets, and **Download CSV** to export all matching rows. Contact exports contain personal information and full messages; handle them as private records.

Keep the `storage/private` directory outside the public web root where possible. Apache and the development router also deny direct access to internal directories, but server-level isolation is preferred.

The Resources screen at `/admin/resources` stores public campaign files separately for Haleef Global and Haleef Learning and generates branded URLs. In production, point `PUBLIC_STORAGE_PATH` to the shared folder outside the release directories so deployments never remove uploaded files.

Use **Trainings**, **Editions**, and **Trainers** to create, edit, or privately preview saved records. Editions have independent publication and registration controls. A published edition needs a published programme to appear in the calendar or accept registrations. Leave the slug blank to generate it; changing an existing slug changes public links.

Set the edition's Zoom **attendee** link in the edition editor (never enter a host link). It appears on the private booking URL after bank transfer is marked paid and the attendee is confirmed. Automated joining emails, reminder emails and attendance tracking are not part of this workflow.

An edition agenda upload is listed in **Resources** under Haleef Learning. Course pages and the Training calendar accept agenda requests for published editions with an uploaded PDF. View requests under **Agenda interest**, and edit the subject and message or inspect queue statuses under **Agenda email**. With email enabled, a request queues the link for delivery; with email disabled the submitter gets the link on the page instead. The direct campaign URL bypasses the form. Do not treat an agenda request as marketing consent.

### Enable agenda email on the droplet

1. Configure a verified Brevo transactional sender and API key. Edit the existing server-side `/var/www/haleefglobal/shared/.env` and set `AGENDA_EMAIL_FROM`, `AGENDA_EMAIL_FROM_NAME` (optional), and `BREVO_API_KEY`. Set `AGENDA_EMAIL_ENABLED=1` once the worker cron is in place. Do not commit or share the API key.
2. Add this entry with `sudo crontab -u haleef-deploy -e`:

   ```cron
   * * * * * /usr/bin/php /var/www/haleefglobal/current/bin/send-agenda-emails.php >> /var/www/haleefglobal/shared/storage/logs/agenda-email.log 2>&1
   ```

3. Run `sudo -u haleef-deploy /usr/bin/php /var/www/haleefglobal/current/bin/send-agenda-emails.php --check` to verify the settings are present without sending mail. Then submit a real request to your own inbox and check **Agenda email** and the Brevo transactional log.

The CLI worker runs at most one batch at a time, retries failures with backoff, and records the Brevo response status. Pending jobs keep the template version used at the time of the request. Repeat requests for a file/email already queued or sent in the last 15 minutes do not generate duplicate mail.

Use **FAQ Library** to manage reusable FAQs and choose which appear by default. **Editions → Edit → Manage edition FAQs** controls what appears on one edition, including overrides, edition-only questions, and display order (lower numbers first). Empty overrides inherit the library content; **Reset to library defaults** restores both content and default visibility.

Production deployment assets are in `deploy/`, the GitHub Actions workflow is `.github/workflows/deploy-production.yml`, and the complete Apache/Sendy-safe server checklist is in `docs/PRODUCTION_DEPLOYMENT.md`.

### Nginx route and protection

Use the front controller and explicitly deny internal paths:

```nginx
location / {
    try_files $uri $uri/ /index.php?$query_string;
}

location ~ ^/(app|bin|database|includes|storage)/ {
    deny all;
}

location ~ /\. {
    deny all;
}
```
