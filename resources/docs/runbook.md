# TheDirectorsRoom.com runbook

**Last reviewed:** 2026-11-27
**Owner:** Rick Retzko (Founder)
**For:** the Founder, the designated backup, and anyone who takes over TDR

This is how to run TheDirectorsRoom.com (TDR) and StudentFolder.info (SFDI) day
to day, and what to do when something goes wrong. Follow it step by step. When
a step says **Confirm**, the fact hasn't been checked yet; check it, then edit
this file.

This file holds **no passwords, keys or tokens**. Section 2 says where each one
is kept.

This file is `resources/docs/runbook.md` (not under `docs/`, which isn't
deployed). The Founder can read it in the app at Founder → Run Book; edit
the file and deploy to update that page.

Related runbook: `docs/plans/staging-demo-setup.md` (seeding and resetting the
staging demo).

---

## Contents

1. [The system at a glance](#1-the-system-at-a-glance)
2. [Accounts and access](#2-accounts-and-access)
3. [Rules that prevent the worst mistakes](#3-rules-that-prevent-the-worst-mistakes)
4. [Working on the code locally](#4-working-on-the-code-locally)
5. [Releasing a change](#5-releasing-a-change)
6. [Running commands on production](#6-running-commands-on-production)
7. [Scheduled jobs and queues](#7-scheduled-jobs-and-queues)
8. [Logs and monitoring](#8-logs-and-monitoring)
9. [Email](#9-email)
10. [Payments](#10-payments)
11. [Files and storage](#11-files-and-storage)
12. [The season, step by step](#12-the-season-step-by-step)
13. [Support playbook](#13-support-playbook)
14. [Founder screens](#14-founder-screens)
15. [Artisan commands](#15-artisan-commands)
16. [Known risks we have accepted](#16-known-risks-we-have-accepted)
17. [Emergencies](#17-emergencies)
18. [The backup person](#18-the-backup-person)
19. [Keeping this runbook current](#19-keeping-this-runbook-current)

---

## 1. The system at a glance

**What it does.** Choral audition management for honor-choir events: teachers
register students, students record and upload auditions, judges score them
online, Event Managers set cut-offs and build ensembles, and results go out to
teachers and students.

**Two sites, one application.**

| Site | Who uses it |
|---|---|
| thedirectorsroom.com | Teachers, Event Managers, judges, the Founder |
| studentfolder.info | Students (self-registration, recordings, fees) |

Both domains point at the same Laravel application on Laravel Vapor (AWS
Lambda). The app decides which portal to show from the domain.

**Words used throughout.**

| Term | Meaning |
|---|---|
| Organization | The association that owns events (for example, a state chapter) |
| Event | A recurring audition program, such as an All-State Chorus. Price terms live here |
| Version | One year's cycle of an Event (for example, Version 93). Most settings live here |
| Candidate | One student auditioning in one Version |
| Event Manager (EM) | The customer's person who runs a Version. First-line support for their teachers |
| Founder | The TDR owner account. Sees every Version, runs the Founder screens |
| Close Audition | The button that ends a Version; it triggers the snapshot, the CSVs and the invoice |

**Stack.** PHP 8.4, Laravel 13, Livewire with Flux UI, MySQL (Vapor-managed
RDS), S3 for files, SQS for queued jobs, Postmark for email, Square and PayPal
for payments, Cloudflare Turnstile on registration forms.

**Environments.**

| Environment | Where | Deployed by | Database | Scheduler |
|---|---|---|---|---|
| Local | The Founder's Windows PC (XAMPP MariaDB) | n/a | local copy, refreshed from prod at times | run by hand |
| Staging | Vapor `staging`, https://icy-willow-vguuusmql2gb.on-vapor.com (vanity URL) | push to `dev` | `mfr-staging` | **off** |
| Production | Vapor `production`, thedirectorsroom.com and studentfolder.info | push to `main` | `mfr-prod` | on |

Configuration: `vapor.yml` (environments, build steps) and
`.github/workflows/` (deploys and tests).

**Code.** GitHub repository `tdr2027`. Branches: `main` (production), `dev`
(staging and integration), and short-lived `feature/*`, `fix/*` and `docs/*`
branches cut from `dev`. Plans and decisions for each feature are in
`docs/plans/`. User guides are in `docs/user-guides/`.

---

## 2. Accounts and access

Keep every credential below in one password manager that the backup can open in
an emergency. **Confirm** the password manager and fill in the last column.

| Service | Used for | Holder | Where the credential is kept |
|---|---|---|---|
| GitHub | Code, deploy workflows, `COMPOSER_AUTH` and `VAPOR_TDR2027_TOKEN` secrets | Founder | |
| Laravel Vapor | Deploys, env vars, `vapor command`, rollback | Founder | |
| AWS account | Lambda, RDS, S3, SQS, CloudWatch, Route 53 | Founder (root; see §16) | |
| Postmark | Outgoing email (TDR server; same account as ChoirTrends) | Founder | |
| Cloudflare | Turnstile site and secret keys | Founder | |
| Domain registrar and DNS | thedirectorsroom.com, studentfolder.info (Route 53), mfrholdings.com (GoDaddy, Microsoft 365) | Founder | |
| Flux Pro licence | Needed by `composer install` (part of `COMPOSER_AUTH`) | Founder | |
| Google and Facebook developer apps | Social login | Founder | |
| Square and PayPal | **Not ours.** Each customer's own account; their keys are stored encrypted per Event | Customer | Event settings in TDR |
| Founder login on TDR | All Founder screens | Founder | |

Environment variables for production and staging live in Vapor. To read them:
`vapor env:pull production` (writes `.env.production` locally; never commit
it). To change one: `vapor env:push production`, then **redeploy**. Env changes
don't apply until the next deploy.

---

## 3. Rules that prevent the worst mistakes

1. **A push to `main` is a production release.** It deploys automatically. Push
   it only on purpose, and treat it as a release.
2. **Migrations never run on deploy.** There is no deploy hook. Every new
   migration must be run by hand on staging and production (§5.4).
3. **Never point local code at the production database.** Encrypted columns
   (payment secrets) would be written with the local key and break in
   production (§16).
4. **Read before you write on production.** Run a read-only check first, then
   the change. Save both commands somewhere.
5. **Students are minors.** Don't copy student data into email, chat, tickets or
   screenshots beyond what the fix needs. Never use the real-data seeders
   anywhere but local (§4.4).
6. **Refunds are the customer's decision.** TDR reports duplicate or mistaken
   payments to the Event Manager; it doesn't tell them to refund.
7. **Don't switch git branches while the full test suite is running** in the
   background. It reads the working tree for about 12 minutes.

---

## 4. Working on the code locally

### 4.1 Start the app

```bash
composer run dev      # web server, queue listener and Vite together
```

Local database: XAMPP MariaDB. Settings are in `.env` (never committed).

### 4.2 Checks before any commit

```bash
vendor/bin/pint --dirty                       # code style
vendor/bin/phpstan analyse --memory-limit=1G  # whole project, tests included
php artisan test --compact --filter=<Name>    # the tests for what you changed
```

- After adding a class, run `composer dump-autoload` before PHPStan or tests.
- The full suite takes about 12 minutes. Run it before a release, not on every
  change.
- CI (`tests.yml`) runs Pint, PHPStan and the suite with `.env.example`, so it
  has **no AWS bucket**. A test that touches S3 must call `Storage::fake('s3')`,
  or it passes locally and fails in CI. To reproduce CI locally:
  `AWS_BUCKET= AWS_ACCESS_KEY_ID= AWS_SECRET_ACCESS_KEY= AWS_URL= php artisan test`.
- Deploys don't wait for CI. Check the Actions tab yourself after pushing.

### 4.3 Local quirks

| Symptom | Cause and fix |
|---|---|
| A page errors right after a merge, but tests pass | Stale opcache: the merge rewrote files within the same second. `touch` the merged `.php` files, or restart `composer run dev` |
| Every local registration fails "couldn't confirm you're a person" | Turnstile fails closed. Use Cloudflare's testing keys in `.env` (site `1x00000000000000000000AA`, secret `1x0000000000000000000000000000000AA`, hostnames `example.com`), then `php artisan config:clear` |
| A query hangs forever | Local MariaDB spins on `CONVERT_TZ` with named zones. Kill it from an admin prompt (`taskkill`). Do time-zone conversion in Carbon locally |
| `php artisan tinker <file>` hangs | Write a plain PHP script that boots the app instead |
| Payment settings fail to decrypt locally | Expected after copying a prod dump: keys differ by design (§16) |

### 4.4 Seed data

- `DatabaseSeeder` reads real exports in `database/seeders/data/*.csv`: real
  students, teachers and schools. **Local only.** The folder is gitignored and
  excluded from deploys.
- Demo and staging environments use `SampleHonorChoirAssociationSeeder` (plus
  `SampleAdjudicationSeeder` for rooms, judges and scores), run with
  `--class=`. See `docs/plans/staging-demo-setup.md`.

---

## 5. Releasing a change

### 5.1 Branch flow

1. Cut a branch from `dev`: `git checkout dev && git pull && git checkout -b feature/<name>`.
2. Build it, with tests. Run the checks in §4.2.
3. Merge into `dev` and push. **This deploys staging.**
4. Run any new migrations on staging (§5.4) and check the change there.
5. Run any new migrations on **production** (§5.4) if the new code needs the
   new columns or tables. Additive changes (new nullable or defaulted columns,
   new tables) are safe to run before the code ships, and that order avoids
   errors in the window between deploy and migration.
6. Merge `dev` into `main` and push. **This deploys production.**
7. Do the after-deploy checks (§5.5).

### 5.2 What runs on deploy

`deploy-staging.yml` (on push to `dev`) and `deploy-production.yml` (on push to
`main`) install Composer dependencies with `--no-dev` and run
`vapor deploy <env>`. The build steps in `vapor.yml` cache config, routes, views
and events and build front-end assets. Just before `vapor deploy`, each workflow
writes `version.txt` (UTC date and short commit SHA, e.g. `2026.12.17-02cc25e`);
that is the `v…` marker in the welcome-page footers, so the footer tells you which
commit is live. Local and CI have no `version.txt` and fall back to
`APP_VERSION`. Watch the run in GitHub's Actions tab
(`gh` isn't installed on the Founder's PC).

### 5.3 Size limit

Lambda allows 250 MB for the app plus layers. TDR is at roughly 142 MB plus the
Vapor runtime layer (about 40 MB of headroom, measured 2026-09-23). If a deploy
fails with "exceeds the maximum allowed size", look at the Composer package you
just added. The AWS, Square and PayPal SDKs are already the largest. Dev
packages are already excluded.

### 5.4 Running migrations by hand

Check first:

```bash
vapor command staging --command="migrate:status --pending"
vapor command production --command="migrate:status --pending"
```

Then either:

- **Run them** from a deployed build that contains the migration files:
  `vapor command production --command="migrate --force"`. This only works after
  the code with the migration has been deployed, or
- **Apply the SQL by hand** before the code ships, then record it so Laravel
  doesn't run it again:

  ```sql
  INSERT INTO migrations (migration, batch)
  SELECT '<migration_file_name_without_.php>', MAX(batch) + 1 FROM migrations;
  ```

Staging falls behind silently. If staging shows an error that local doesn't,
check pending migrations first.

### 5.5 After a production deploy

1. Open thedirectorsroom.com and studentfolder.info; log in.
2. Open the screen you changed.
3. `vapor command production --command="about"`: check the environment, mail
   driver and log channel.
4. If the release touched payments, watch the next real payment come through
   (§10).

### 5.6 Rolling back

- **Code:** redeploy the previous deployment from the Vapor dashboard, or run
  `vapor rollback production` (**Confirm** the command and its prompt). Or
  revert the commit on `main` and push.
- **Migrations:** a code rollback doesn't undo them. Additive migrations can
  stay in place; the older code ignores them. Don't drop columns that hold
  data during an incident.
- **Data:** see §17.3.

---

## 6. Running commands on production

### 6.1 Artisan

```bash
vapor command production --command="<artisan command and options>"
```

Commands that write data and ask for confirmation need `--force` (or their own
`--apply --force` flags), because there's no prompt on Lambda. Run the dry run
first.

### 6.2 One-off queries and fixes (tinker)

`vapor tinker production --code="..."` from Windows breaks in several ways:
PowerShell expands `$` and mangles quotes, and Vapor's remote shell expands `$`
again and strips escaped quotes. What works:

1. Write a bash script containing
   `vapor tinker production --code="<php>"`, where the PHP has **no `$` at
   all** and the SQL has no quotes. Use `DB::select(...)` or
   `DB::affectingStatement(...)` with `?` bindings and single-quoted PHP
   strings; use `char(58)` and similar in SQL instead of quoted literals.
2. Test the same PHP locally with `php artisan tinker --execute`, wrapped in a
   transaction and rolled back if it writes.
3. Run the read-only version on production first, then the write.
4. From PowerShell, run the script with Git Bash:
   `& "C:\Program Files\Git\bin\bash.exe" "<full path to script>"`.

JSON columns (such as `version_analytics_snapshots.adjudication`) come back
from production with a space after each colon (`"time": {`), so allow for it
when matching JSON text in SQL.

Prefer an existing Founder screen or artisan command over tinker whenever one
does the job (§14, §15).

### 6.3 Backfilling Ensemble History (prior seasons)

Tab Room → Ensemble Cut-offs shows, for each Version, the two seasons before
it: the History tables, the pies' year switch and the "Compared with Prior
Seasons" charts. The Scorecard's Selection tab and the analytics PDF compare
each ensemble with the season before. All of these read the
`ensemble_history` table: one row per ensemble, voice part and season
(`season_year` is the senior class year, e.g. 2026, not a Version id).

Close Audition writes the closing season's rows by itself. Backfill only for
seasons that were never closed in TDR (the imported ones).

1. **Find the counts.** Look at the prior season's Version first. If its
   candidates have `status = 'accepted'` and an `accepted_ensemble_id`, the
   counts are already in the database and need no scores (v86 did). If they
   don't (v83 didn't), the only complete source is the old system or a
   printed results list. Don't use the accepted columns in the legacy
   `audition_results.csv` export: it's accurate but only about two-thirds
   complete (155 of v86's 227 acceptances).
2. **For a season or two, type them in.** On production, open Ensemble
   Cut-offs for the current Version, fill in the History table and click
   **Save** on each row. A blank cell deletes that row; a 0 is stored as 0.
3. **For a season whose candidates have acceptances, copy them in one
   statement** against the production database. This is what Close Audition
   would have written (Accepted only, not Declined):

   ```sql
   INSERT INTO ensemble_history (ensemble_id, voice_part_id, season_year, accepted_count, created_at, updated_at)
   SELECT accepted_ensemble_id, voice_part_id, <senior_class_of>, COUNT(*), NOW(), NOW()
   FROM candidates
   WHERE version_id = <prior version id>
     AND status = 'accepted'
     AND accepted_ensemble_id IS NOT NULL
   GROUP BY accepted_ensemble_id, voice_part_id
   ON DUPLICATE KEY UPDATE accepted_count = VALUES(accepted_count), updated_at = VALUES(updated_at);
   ```

   Run the `SELECT` part alone first and check the totals.
4. **Moving rows entered locally to production:** export them as
   `INSERT ... ON DUPLICATE KEY UPDATE` (the table is unique on ensemble,
   voice part and season, so a re-run updates instead of failing). Before
   running it, check that the ensemble ids mean the same thing on production:
   `SELECT id, event_id, name FROM ensembles WHERE id IN (...);`.
5. **Re-run the analytics snapshot** for every closed Version whose previous
   season (`senior_class_of` − 1) you just filled:
   `analytics:snapshot <version>`. The analytics PDF reads only the snapshot,
   so until then its ensembles table shows "—". The Ensemble Cut-offs page
   and the Scorecard's Selection tab read live and need nothing.

Done on 2026-12-14: 2025 and 2026 for event 1 (Mixed and Treble Chorus,
ensembles 4 and 5) and event 25 (High School and Middle School Chorus,
ensembles 2 and 3), 48 rows; then snapshots for v88 and v93.

### 6.4 Never

- Run local seeders, tinker or tests against the production database.
- Import a database dump between environments and expect encrypted columns to
  work (§16).

---

## 7. Scheduled jobs and queues

The scheduler runs in **production only** (`scheduler: false` on staging, so
staging never sends invoices or digests). Defined in `routes/console.php`.

| Command | When | What it does |
|---|---|---|
| `payments:expire-abandoned` | Hourly | Marks checkouts still pending after 8 hours as expired |
| `versions:notify-expiring-teacher-access` | Daily | Emails EMs when a Version's teacher window is about to open but the Version isn't Active |
| `teachers:complete-replacement-transfers` | Hourly | Moves a replaced teacher's students 5 days after they were emailed, unless they objected (objections wait on Founder → Teacher Verification) |
| `invoices:send-due` | Every 15 minutes | Sends platform invoices 24 hours after Close Audition |
| `versions:send-monday-morning-scorecard` | Mondays 7:30 a.m. Eastern | Scorecard digest to EMs of Active Versions |
| `versions:send-director-weekly-update` | Wednesdays 8:00 a.m. Eastern | Registration progress digest to Obligated/Participating directors |

Both digests stop once adjudication starts. Dates are stored in UTC; the
schedule uses Eastern wall-clock time.

**Queued jobs** (SQS on Vapor):

| Job | Started by |
|---|---|
| `ProcessPaymentWebhookJob` | Square and PayPal webhooks; also the Square return confirmation |
| `CaptureVersionAnalyticsSnapshotJob` | Close Audition |
| `GenerateEnsembleParticipantsCsvJob` | Close Audition |
| `GenerateCombinedScoresPdfJob` | The combined-scores PDF export |

Failed jobs: `vapor command production --command="queue:failed"`; retry with
`queue:retry <id>` once the cause is fixed. SQS can't delay a job more than 15
minutes, which is why the 24-hour invoice delay uses a pending row plus the
15-minute poll.

---

## 8. Logs and monitoring

- **Where:** CloudWatch log groups `/aws/lambda/vapor-tdr2027-production`
  (web), `...-production-cli` (scheduler and `vapor command`), and the same
  with `staging`.
- **Read them** from Git Bash (the prefix stops Git Bash rewriting the path):

  ```bash
  MSYS_NO_PATHCONV=1 aws logs filter-log-events --region us-east-1 \
    --log-group-name /aws/lambda/vapor-tdr2027-production \
    --start-time <epoch-ms> --filter-pattern '"userId\":<id>"'
  ```

  `vapor tail production` shows live output only; there is no `vapor logs`.
- **Caveat:** production uses `LOG_CHANNEL=stderr`, but it hasn't been confirmed
  that the app's own `Log::` lines reach CloudWatch. Exceptions do. When
  checking a job, check the data it should have written (rows, `sent_at`
  columns) as well as the logs.
- **Webhook rejections (4xx) aren't logged.** A failing webhook is visible in
  the customer's Square or PayPal dashboard, not in ours.
- **"This page has expired" (419)** with debug off is usually a swallowed
  error, not a session problem. For example, a missing `AWS_BUCKET` caused it
  on staging. Read the logs before changing session settings.
- **Founder → Issues** lists bug reports and other feedback users have sent
  from the app.

**Confirm:** there is no uptime monitor or error alerting. Consider a free
uptime check on both domains that emails the Founder and the backup.

---

## 9. Email

- **Provider:** Postmark, TDR server, in the same account as ChoirTrends. A
  problem on TDR's server can affect ChoirTrends.
- **Streams:** transactional mail uses the default stream. The two digests use
  the `broadcast` stream, set with a `MessageStreamHeader` object. A plain
  `X-PM-Message-Stream` text header is ignored and the mail goes out as
  transactional. Any new bulk or scheduled email must use the broadcast stream
  the same way.
- **Unsubscribes:** the app manages them (`email_unsubscribes` table, Settings →
  Email Preferences, signed links). Both digests share one stream.
- **Limits:** Postmark caps a message at 10 MB, which matters for PDF
  attachments.
- **Domains:** thedirectorsroom.com has Postmark DKIM and Return-Path in
  Route 53. studentfolder.info sends no mail. **Confirm** DMARC and SPF for
  thedirectorsroom.com.
- **Sales email** goes out by hand from rick@mfrholdings.com, never through
  Postmark or a list tool (see the chapter marketing plan).
- **"I didn't get the email":** check the Postmark activity feed for the
  address first (bounced, suppressed, delivered). School districts often filter
  verification mail; see §13.

---

## 10. Payments

**How it works.** Each customer connects its own Square or PayPal account.
Money goes straight to them; TDR never holds it. Their keys are stored
encrypted per Event (`event_epayment_configs`). Webhooks arrive at:

- `/webhooks/payments/square/{event}`
- `/webhooks/payments/paypal/{event}`

**Environment.** `PAYMENTS_ENVIRONMENT` must be `production` in Vapor
production; the code defaults to `sandbox`. It was missing until 2026-10-01,
which caused a fake "completed" payment and hundreds of failed webhooks. If
payments or webhooks misbehave, check this first with `vapor env:pull
production`. A Version in "sandbox" status doesn't change the payment
environment; the app shows a warning banner when that matters.

**Setting up Square for a customer.** Only the Square account **owner** can use
Square's Developer Console; it can't be delegated. Plan a screen-share where
the owner creates the app, the credentials and the webhook, then enters the
Application ID, Access Token and Webhook Signature Key in TDR. A written
walkthrough is in the product docs folder (Setting Square Application
Credentials).

**Double charges.** Square redirects the payer back about 2 minutes before its
webhook arrives. All three Pay Now paths check `CheckoutInProgressGuard` and
show "payment being confirmed" while waiting, and the return page asks Square
directly. Any new payment entry point must use the guard and check the balance
due first.

**Rules for any new payment code.**

- Every `PaymentTransaction` must set `fee_type`. Totals filter on it, and
  manual payments once went missing because it was null.
- Any "amount due" must go through `CandidateFeeCalculator` (per-fee balances
  through `CandidateFeeLedger`), so fee waivers are counted.
- "Paid to the event" totals count `Completed` rows only. A purchase order an
  Event Manager records is saved as `Promised` ("PO on file") and stays out of
  every paid total until **Mark received** on Payment Reconciliation
  (`PurchaseOrderService::receive()`). A Promised allocation still blocks
  online payment of that fee for that student, so any new Pay path must check
  it too. Existing POs recorded before 2026-11-30 stay `Completed`.
- Checks and cash a teacher records collecting from students go in
  `teacher_fee_collections`, not `payment_transactions`. They're the teacher's
  own records: they make the student's balance show Paid
  (`CandidateFeeLedger::studentPaidCents()`), but never count as Version money
  in reports, Pay buttons or group checkout.
- Payments recorded on Participating Schools are split across the teacher's
  students automatically only when the amount equals what they still owe for
  that fee. Anything else is allocated in the modal or left for Payment
  Reconciliation.

**Refunds and duplicates.** Report them to the Event Manager with the reference
numbers. They decide and refund through their own Square or PayPal account.

---

## 11. Files and storage

- Recordings, uploads, pitch files and generated reports are on S3. **Confirm**
  the production bucket name in Vapor's environment and note it here.
- The bucket keeps old versions (deleted files have been restored by removing
  S3 delete markers). If files go missing, check versioning before assuming
  they're gone.
- Cloned Versions **share** pitch-file objects. Delete pitch files only through
  `deleteUnusedFile()`, which keeps any file another Version still uses.
- A Version is "virtual" when auditions are remote with audio or video uploads;
  those invoices include a storage line unless the Event's rate is marked
  storage-included.

### 11.1 Publishing the user guides

The sidebar's **User Guides** links don't read `docs/user-guides/*.md`. They
redirect to PDFs on S3 at `tutorials/user-guides/<guide>.pdf`, where `<guide>`
is `student-guide`, `teacher-guide`, `adjudicator-guide` or
`event-manager-guide`. Editing the Markdown and deploying changes nothing users
see. The production bucket is `auditionsuite-production` (the Adjudicator and
Event Manager guides were last uploaded there on 2026-12-11, the others on
2026-11-30); staging has no guide PDFs. There's no
Registration Manager guide: their pages are in the Event Manager Guide, §16.

After any guide change:

1. **Edit the Markdown** in `docs/user-guides/` on a `docs/*` branch.
2. **Rebuild** with `python docs/user-guides/build/build.py <guide>` (see its
   README; needs Edge and `pip install pymupdf python-docx`). It prints the PDF
   with headless Edge and, for the Teacher and Student guides, rebuilds the
   Word copy. Don't use the browser's Print dialog; it adds blank pages at the
   end. Run it from PowerShell: started from Git Bash, Edge writes no PDF and
   the script stops with "Edge did not write the PDF", having already deleted
   the old one (`git checkout` it back). Set `PYTHONIOENCODING=utf-8` so the
   diff prints on a Windows console.
3. **Check it.** The script prints the diff against the last build: only the
   edited paragraphs should appear. Look at every page in
   `docs/user-guides/build/previews/` and at the page count.
4. **Commit** the `.md`, `.pdf`, `.docx` and `build/templates/` files together.
5. **Upload**, which is the step that publishes it:

   ```bash
   aws s3 cp docs/user-guides/<guide>.pdf s3://auditionsuite-production/tutorials/user-guides/<guide>.pdf --content-type application/pdf
   aws s3 ls s3://auditionsuite-production/tutorials/user-guides/
   ```

   Check that the listed sizes match the committed files. The old copy can be
   restored from S3 versioning.

---

## 12. The season, step by step

What the Founder does at each stage of a Version. Event Managers do most of
the day-to-day work; the guides in `docs/user-guides/` describe their side.

1. **Set up the Event and Version.** New chapter: create the Organization,
   Event and Event Manager, and set the rate under Founder → Invoices → Rates.
   The EM works through the readiness checklist (each Version setting has a
   readiness item). New Versions are usually cloned from last year's.
2. **Payments.** Customer connects Square or PayPal (§10). Test a payment in
   sandbox before going live.
3. **Invitations and obligations.** The EM invites teachers; teachers accept
   the obligations. An EM who enrolls their own students must invite and accept
   for themselves too (§13).
4. **Registration.** Teachers add students (or students self-register on SFDI
   and join a school). Watch for duplicates and bot sign-ups (§13).
5. **Cut-off.** After Final Teacher Changes (or the Postmark deadline if there's
   none), teachers can't register more candidates or change voice parts or
   recordings. Only an EM or the Founder can, through Voice Part Audit.
6. **Adjudication.** Judges score online. The Scorecard's Adjudication tab
   shows progress, judge agreement and room flags. Judge check-ins appear in
   aggregate only (at least 3 respondents).
7. **Cut-offs and Finalize.** The EM sets ensemble cut-offs and clicks
   **Finalize**. Close Audition refuses while candidates are still Registered.
8. **Close Audition.** Starts the analytics snapshot and the per-ensemble
   participant CSVs, records the season's accepted counts in Ensemble History
   (next year's comparisons), and creates a pending platform invoice.
9. **Invoice.** About 24 hours later the invoice emails to the Version's EMs
   (Net 30, from MFR Holdings, LLC). Founder → Invoices: resend, mark paid,
   send a test to the Founder only. An invoice held for a missing Candidate
   date needs the date set, then Resend.
10. **After results.** Families may decline; refunds are the EM's call. The
    analytics PDF is on the Scorecard. Rehearsal Managers can open Ensemble
    Participation for their ensembles from Close until the Rehearsal date's
    end, and set members to Declined, Withdrew or Removed (or back to
    Accepted). A member who is no longer Accepted stops owing the
    Participation fee.
11. **Annual reset.** Before the next season, Founder → Teacher Verification →
    **Annual Reset & Send Emails** un-verifies teachers' school emails and asks
    them to re-verify. Their students stay linked.

---

## 13. Support playbook

Start with **Founder → Impersonate** to see what the user sees, and the
**Registration History** tab (Web Registration) for "what happened to this
registration". While impersonating, actions are recorded as the impersonated
user, so "by" in history means "account used".

| Report | Check first | Fix |
|---|---|---|
| A student should be in the Version but isn't | Is the student in the eligible list for that teacher? | Founder → Student Folio → re-enroll |
| "Registration is temporarily paused" on SFDI, or no Pay button | The candidate's teacher has an invitation and accepted obligations for the Version, and an e-payment opt-in. Often the EM's own students | Invite and accept for that teacher |
| Grade shows "—" on the Students page | Roster row filed at the wrong school | `students:repair-roster-school` (dry run, then `--apply --force`) |
| Duplicate student | Founder → Merge Students (search by name, student ID or user ID). The tool works on **student** IDs | Merge, keeping the record with activity. Read the warnings first |
| Fake sign-ups | Founder → Remove Bot-registrations; "Bot pattern" rows are safe to select | Remove. Turnstile and the name check reduce, not stop, them |
| Student never received the verification email | Postmark activity; the email domain | Many districts block it. Check `users.email_unverifiable`; add a blocked domain only with real evidence (≈0% verified over 3+ sign-ups) |
| Family paid twice | Payment rows for the candidate; Square or PayPal references | Tell the EM; they refund |
| A payment shows pending for hours | Webhook delivery in the customer's dashboard; `PAYMENTS_ENVIRONMENT` | Expires after 8 hours if abandoned |
| Student shows Paid but the school still owes | `teacher_fee_collections` for the candidate: the teacher collected it but hasn't paid the event | Nothing to fix; the EM records the teacher's payment on Participating Schools when it arrives |
| No Pay button for a student; fee shows "PO on file" | A `promised` payment transaction allocated to that candidate and fee | EM marks it received on Payment Reconciliation. There's no cancel yet; a withdrawn or mistaken PO needs a hand fix (see `docs/plans/purchase-orders-promised.md`) |
| A recorded payment isn't on any student's balance | Payment Reconciliation → Needs Reconciliation | EM allocates it to students |
| Teacher can't see students after verifying | `school_teacher` needs both `is_active` and `verified_at` | Re-send verification, or Founder → Teacher Verification |
| Former teacher still listed for a student | Teacher replaced at the school | See `docs/plans/replaced-teacher-transfer-fix.md` |
| Recording is the wrong voice part | Voice Part Audit; recording stamps | Change voice part only through Voice Part Audit (it uses `VoicePartChangeService`) |
| Voice part not offered for the student's grade | `candidates:voice-part-mismatches` | Dry run, then repair |
| "err" in Tab Room reports, or results missing | Candidate status counts: still Registered means undecided | Reopen, Finalize cut-offs, Close again |
| Ensemble CSVs missing after Close | Reports → Downloads | Regenerate |
| Rehearsal Manager can't open Ensemble Participation, or an ensemble is missing | Version is Closed; Rehearsal date `end_at` not passed; `rehearsal_manager_ensembles` rows for the user and Version (`ensemble_id` NULL = all ensembles) | EM sets ensembles with Configure → Roles → **Edit ensembles**, or extends the Rehearsal date. Existing Rehearsal Managers were given all ensembles on 2026-12-14 |
| A student dropped off the Ensemble Participation PDF/CSV | Candidate status: Declined, Withdrew or Removed (set on the page by a Rehearsal Manager or EM) | Set back to Accepted on the page if it was a mistake |
| Teacher cell missing on the Ensemble Participation report (page, PDF or CSV) | Version settings → Other → **Teacher Cell** checkbox; the teacher's account cell phone | Tick the checkbox, or have the teacher add a cell. When on, it shows under the teacher's email (CSV: Teacher Cell column) |
| A judge's progress looks stuck at 0% on the Scorecard, or lots of yellow in the Tab Room | The judge is working by category on the Adjudicate page (`adjudication_events.score_category_id` set on their recent opens). Full sheets only count once their last category is in | Nothing to fix. Room Progress fills in as they reach their last category |
| Analytics snapshot missing | Version closed before the feature existed | `analytics:snapshot <version>` |
| Analytics report PDF shows "—" under **Time on task** in How the judges scored | The Version's snapshot was captured before 2026-12-09, when time on task was added | `analytics:snapshot <version>`. It replaces the snapshot and keeps its as-of date. v93 was re-run on 2026-12-09 |
| Ensemble Cut-offs History is blank for a prior season, or the analytics PDF shows "—" for last season's ensemble totals | `ensemble_history` rows for that `season_year`; a season imported rather than closed in TDR has none | Backfill (§6.3), then `analytics:snapshot <version>` |
| Pitch files missing | S3 versioning | Restore by removing the delete marker |
| Staging page errors that local doesn't | `migrate:status --pending` on staging | Run the migrations |
| "Page expired" in production | CloudWatch logs (§8) | Fix the underlying error |
| Registrant count looks low after results | Registered drains into Accepted and others | Count with `CandidateStatus::registrantStates()` |
| Old Versions' dates look wrong | Imported Versions all have the same `created_at` | Order history by `senior_class_of` |

---

## 14. Founder screens

All under `/founder/` on thedirectorsroom.com, Founder login only.

| Screen | Use |
|---|---|
| Add Teacher | Create a teacher account for someone |
| Impersonate | See and act as a user (stop from the banner) |
| Event Deadlines | All Versions' key dates |
| Trackable Pages | Which pages appear in teachers' Fast Pass dropdown |
| Merge Students | Find and merge duplicates |
| Student Folio | One student's full record; re-enroll |
| Teacher Verification | Verify teachers' school associations; Annual Reset & Send Emails |
| Remove Bot-registrations | Delete bot sign-ups |
| Issues | Bug reports, enhancement requests, kudos and comments from users |
| Voice Part Audit | Voice-part and recording mismatches; changes past the cut-off |
| Invoices | Platform invoices, rates, test sends, PDFs |
| Run Book | This runbook, read-only |

---

## 15. Artisan commands

Run on production with `vapor command production --command="..."`. Dry run
first wherever the command has one.

| Command | Purpose |
|---|---|
| `students:merge {winner} {loser}` | Merge a duplicate student (same logic as the Founder screen) |
| `students:repair-roster-school` | Re-point roster rows to the student's real school (dry run by default) |
| `candidates:voice-part-mismatches` | List or repair voice parts not offered to the grade (dry run by default) |
| `analytics:snapshot {version}` | Capture or replace a closed Version's analytics snapshot |
| `invoices:send-due` | Send invoices that are due (scheduled; safe to run by hand) |
| `payments:expire-abandoned` | Expire old pending checkouts (scheduled) |
| `versions:notify-expiring-teacher-access` | Teacher-window warning emails (scheduled) |
| `teachers:complete-replacement-transfers` | Replaced-teacher student moves after the 5-day notice (scheduled; safe to run by hand) |
| `versions:send-monday-morning-scorecard` | Monday digest (scheduled) |
| `versions:send-director-weekly-update` | Wednesday digest (scheduled) |
| `users:backfill-email-unverifiable --force` | Re-flag users after adding a blocked email domain |
| `migrate:status --pending`, `migrate --force` | Migrations (§5.4) |
| `queue:failed`, `queue:retry <id>` | Failed jobs |
| `about` | Environment summary |

---

## 16. Known risks we have accepted

| Risk | Status |
|---|---|
| The local `.env` uses AWS **root** keys, not a scoped IAM user | Known; moving to a scoped user is on the to-do list |
| Local and production `APP_KEY` differ on purpose | Encrypted payment secrets don't survive moving between environments. To move one, decrypt with the source key and re-encrypt with the target key. Never copy one key into the other environment |
| App `Log::` lines may not reach CloudWatch | Unconfirmed (§8) |
| Impersonated actions are saved as the impersonated user | To-do; needs a migration |
| No automated uptime or error alerts | See §8 |
| One developer | This runbook and the backup person (§18) are the mitigation |

---

## 17. Emergencies

### 17.1 The site is down

1. Check both domains and the Vapor dashboard (deployment status, Lambda
   errors).
2. Check AWS Health for us-east-1.
3. If a deploy just went out, roll it back (§5.6).
4. Read the CloudWatch logs (§8).
5. Tell the Event Managers of any Version in registration or adjudication,
   with an estimate. They tell their teachers.

### 17.2 A bad deploy

Roll back the code first, then investigate on a branch. Don't fix forward on
`main` under pressure.

### 17.3 Lost or damaged data

1. Stop writes that make it worse (for example, pause the affected action or
   put the site in maintenance mode: `vapor down production`, then
   `vapor up production`; **Confirm** these commands).
2. Find the last good point. **Confirm** the RDS automated backup retention and
   point-in-time restore window for `mfr-prod` in the AWS console and note them
   here.
3. Restore to a **new** database, copy back only the damaged rows, and check
   them before switching anything.
4. Files: use S3 versioning (§11).

### 17.4 A suspected breach or leaked key

1. Rotate the key at its source (AWS, Postmark, Vapor token, Cloudflare,
   GitHub). For a customer's Square or PayPal key, tell the customer; they
   rotate it and re-enter it in TDR.
2. Push the new value to Vapor and redeploy.
3. Write down what was exposed, when, and to whom.
4. Student data is involved, so get legal advice before notifying anyone.
   **Confirm** the attorney's contact.

### 17.5 Contacts

| Who | Contact |
|---|---|
| Founder | rick@mfrholdings.com |
| Backup | **Fill in** |
| Attorney | **Fill in** |
| Each Event's Event Managers | In TDR, on the Event |
| Laravel Vapor support | Through the Vapor dashboard |
| Postmark support | Through the Postmark account |

---

## 18. The backup person

The backup must be able to keep TDR running for a season using only this file
and the password manager.

**Before the first contract with a new chapter:**

1. A written agreement with the backup, including confidentiality for student
   data.
2. Access to the password manager in an emergency (§2).
3. A practice drill, using only this runbook:
   - deploy a small change to staging and run a migration there;
   - read production logs for a given time;
   - run a read-only `vapor command` on production;
   - re-enroll a student and merge two test students on staging;
   - resend a test invoice to the Founder.
4. Note every step that wasn't clear and fix this file.

TDR is PHP, Laravel, Livewire and AWS. A programmer from another language can
follow the steps here, but code changes may need a Laravel developer. Let the
drill show whether one should be on call.

---

## 19. Keeping this runbook current

Update this file in the same branch as any change that:

- adds a scheduled job, queued job, artisan command or Founder screen;
- adds an environment variable or outside service;
- changes how deploys, migrations or payments work;
- changes a user guide (rebuild and upload its PDF, §11.1);
- fixes a support problem that could happen again (add a row to §13).

Change **Last reviewed** at the top whenever you check it against the live
system.
