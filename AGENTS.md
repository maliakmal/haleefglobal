# Haleef Global — agent guide

PHP 8.1+ site + "Learning Console", MariaDB via PDO, no framework. Front controller
`index.php`; `router.php` mirrors it for `php -S`. Config loads from `.env` through
`Haleef\Support\Env`, where real process env ALWAYS wins over the file. That is why
tests inject fakes as env vars and never need an `.env`.

## Layout
- `app/{Admin,Orders,Payments,Storage,Support,Training}` — namespaced classes (`Haleef\`)
- `admin/`, `includes/`, `handlers/`, `services/` — server-rendered PHP
- Root `*.php` page scripts (`home.php`, `training-course.php`, `contact.php`, …)
- `database/migrations/*.sql` — forward-only migrations, applied by `bin/migrate.php`
- `bin/` — CLI workers (cron) + smoke tests
- `.github/workflows/deploy-production.yml`, `deploy/remote-release.sh`, `docs/PRODUCTION_DEPLOYMENT.md`

## Run locally
    composer install --no-dev --prefer-dist --no-interaction --no-progress
    php -S localhost:8000 router.php     # open http://localhost:8000

`vendor/` is gitignored — invoice-PDF tests fail without it. `composer.json` pins
`platform.php = 8.1.0` so `--no-dev` resolves identically on the runner's newer PHP.

## Tests (there is no PHPUnit — smoke scripts ARE the suite)
    export DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=haleef_test \
           DB_USERNAME=haleef_test DB_PASSWORD=smoke-pass
    bash bin/smoke-learning.sh        # boots php -S on 127.0.0.1:8097, drives real HTTP
    node bin/smoke-analytics.cjs      # cookie-consent / analytics privacy
    find . -name '*.php' -not -path './.git/*' -not -path './vendor/*' \
      -print0 | xargs -0 -n1 php -l  # lint gate from CI

Rules that bite:
- `smoke-learning.sh` starts with a bare `[[ DB_DATABASE == haleef_test && DB_HOST == 127.0.0.1 ]]`
  under `set -euo pipefail` — it exits 1 before touching any other database. Keep test
  DB names distinct from production (`haleef`, `haleef_app`).
- It never resets the database. Point it at a FRESHLY CREATED `haleef_test`; leftover rows
  cause confusing, not loud, failures (it asserts exact counts like "51 files" and ordinals
  like `/admin/orders/5`).
- `php bin/migrate.php` runs twice on purpose — migration idempotency is under test.
- Port 8097 and the tmpdir are hardcoded; on failure the trap prints `server.log` — read it first.
- Add new assertions at the END of `smoke-learning.sh`. Inserting mid-file shifts downstream
  row-count/ordinal expectations.
- Email stays fake because each worker takes a `callable $transport` and the smokes pass a
  closure, so the real `curl` to `api.brevo.com` is never reached. Never export a real
  `BREVO_API_KEY` into a shell that runs these scripts.

## Branch and PR conventions
- Branch from current `main` as `openhands/<task>`. One scoped change per branch.
- Open a DRAFT PR with a test summary (which commands ran, pass/fail, env used).
- Never push to `main`, never merge, never `workflow_dispatch`, never use production credentials.
- A PR into `main` runs `validate` + `learning-smoke` only — `deploy` is gated off PRs.
- Repo convention is `feat/*` and `fix/*` branches. Agents must use PRs to reach `main`;
  GitHub enforcement is configured separately.

## Production deploys (understand before touching)
- Any PUSH to `main` deploys automatically — including a PR merge commit, even if that PR's
  checks already passed. Run numbers here alternate PR → deploy for that reason.
- `deploy/remote-release.sh` runs `bin/backup-database.php` (live mysqldump) and
  `bin/migrate.php` against the PRODUCTION database BEFORE switching the `current` symlink.
  A failed health check rolls back the symlink but NOT the schema. Migrations must be
  additive, safely re-runnable, and must not drop/rename a column in the same release as the
  code that stops using it.
- `concurrency: haleef-production` with `cancel-in-progress: false` — deploys queue, never abort.

## Stop and ask the maintainer before changing
1. `.github/workflows/**` — this file IS the production deploy trigger
2. `database/migrations/**` — forward-only against live customer data
3. Payments: `app/Payments/**`, `app/Orders/{PromoCodes,Invoices,OrderService}.php`, invoice numbering
4. Email delivery: `app/Support/ContactEmail.php`, `app/{Training/AgendaEmail,Orders/RegistrationEmail}.php`,
   `bin/send-*.php`, any `BREVO_API_KEY` / verified-sender setting
5. `deploy/**`, `.env*`, anything that reads or relocates credentials or personal data
6. Committing an `.env`, or adding files under `storage/` (gitignored, holds PII/PDFs)

## Data handling
`storage/private` holds payment evidence and invoice PDFs (PDFs live in MariaDB); CSV exports
contain personal data and full enquiry text. Protect backups as customer data. Do not relocate
any of it into a served, public, or committed location.
