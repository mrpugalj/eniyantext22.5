# Installing on Hostinger

Plain PHP and MySQL: nothing to build, no Composer, no Node and no permanent background program on the server.

**Which file do I need?**

| Situation | Use |
|---|---|
| New, empty site | `eniyan-hostinger.zip` + `eniyan-database.zip` → sections 1 to 8 |
| The older version is already running, with orders | `eniyan-hostinger.zip` → [Upgrade a running shop](#upgrade-a-running-shop). **Never import `schema.sql` or `seed.sql` over it.** |
| Developers | `eniyan-source.zip` (everything, with tests and tools) |

## Before you start: check the hosting plan

These could not be checked from here. Look them up in hPanel:

- [ ] PHP **8.1 or newer** (8.3 suggested; pick a version that still gets security updates): Advanced → PHP Configuration.
- [ ] Extensions on: `pdo_mysql`, `gd` (with WebP; AVIF is a bonus), `openssl`, `curl`, `mbstring`, `fileinfo`.
- [ ] MySQL 8 or MariaDB 10.6+.
- [ ] Cron jobs may run **every minute**. If the plan allows only every 5 minutes the shop still works, but unpaid holds, emails and bookings are up to 5 minutes late.
- [ ] Outgoing HTTPS is allowed to `api.razorpay.com` and `apiv2.shiprocket.in`.
- [ ] `upload_max_filesize` 8M or more, `post_max_size` 32M or more, `memory_limit` 256M.
- [ ] Disk space of the plan: enter it in Admin → Settings → Store settings so the storage meter can show what is left.
- [ ] SSL certificate is active, and one preferred address is chosen (with or without `www`).

## 1. Create the database

1. hPanel → **Databases → MySQL Databases**: create a database and a user. Keep the names and the password. The host is `localhost`.
2. Open **phpMyAdmin**, select the new, **empty** database, and import in this order:
   1. `fresh-install/schema.sql` (76 tables)
   2. `fresh-install/seed.sql` (the 36 products as enquiry-only, categories, pages, policy drafts)
   3. optional: `fresh-install/triggers-optional.sql` (locks the stock and audit history). If phpMyAdmin says *"You do not have the SUPER privilege"*, skip it.

`schema.sql` stops at the first existing table, so it cannot overwrite a shop.

## 2. Upload the files

**Layout A, recommended.** Only the public files are inside the web folder:

```
domains/your-domain.com/
  app/            private: the program
  storage/        private: logs, backups, invoices, return photos
  .env            private: your settings (you make this in step 3)
  public_html/    public: index.php, .htaccess, assets
```

1. In File Manager open `domains/your-domain.com/` (one level **above** `public_html`).
2. Empty `public_html` if it only has Hostinger's placeholder page.
3. Upload `eniyan-hostinger.zip` there and extract it. Its folders already have the layout above.
4. Delete the uploaded ZIP.

**Layout B**, if you can only reach `public_html` (for example with Git deploy): put the whole project folder inside `public_html`. The top `.htaccess` sends all visitors into `public/`. `app/`, `storage/`, `database/`, `docs/`, `tests/`, `tools/` and `.env` answer 403.

Both layouts were tested with Apache; see [TEST-REPORT.md](TEST-REPORT.md).

## 3. Settings file

1. Copy `.env.example` to `.env` in the same folder.
2. Fill in `SITE_URL`, `DB_NAME`, `DB_USER`, `DB_PASS`.
3. Make `APP_KEY` and `BACKUP_KEY`: two **different** keys of 64 hexadecimal characters, each with `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`.
4. Save both keys in a password manager. Without `BACKUP_KEY` a backup is useless; without `APP_KEY` staff must set up two-step sign-in again.
5. Leave `PAYMENTS_MODE=off`, `SHIPPING_MODE=off`, `LIVE_LAUNCH_APPROVED=no`. Browsing, enquiries and WhatsApp work fully like this.

Open `https://your-domain.com/healthz`: it must show `"ok":true`.

## 4. Owner account

With SSH:

```bash
cd ~/domains/your-domain.com
php app/cli.php create-owner owner@yourshop.in "Owner Name"
```

Without SSH: add this as a cron job that runs every minute, wait one minute, **delete the cron job**, read the one-time password in `storage/logs/owner.txt`, then delete that file.

```
cd /home/<user>/domains/your-domain.com && php app/cli.php create-owner owner@yourshop.in "Owner Name" >> storage/logs/owner.txt 2>&1
```

Sign in at `/admin/login`. You choose your own password and set up two-step sign-in.

## 5. Cron (required)

hPanel → Advanced → Cron Jobs, **every minute**:

```
cd /home/<user>/domains/your-domain.com && php app/cli.php cron >> storage/logs/cron.log 2>&1
```

For layout B add `/public_html` to the folder. Two runs never overlap, and each stops after about 50 seconds. After two minutes Admin → Settings & system → System health must show the background worker as just seen.

## 6. Email

1. hPanel → Emails: create the mailbox you will send from, for example `orders@your-domain.com`.
2. `.env`: `MAIL_MODE=mail`, `MAIL_FROM=orders@your-domain.com`, `ALERT_EMAIL=` your own address.
3. hPanel → Emails → DNS / deliverability: add the three records it shows.
   - **SPF:** one TXT record on the domain. Only one SPF record may exist; merge them if you already have one.
   - **DKIM:** the records Hostinger generates for the domain.
   - **DMARC:** TXT record `_dmarc`, start with `v=DMARC1; p=none; rua=mailto:owner@your-domain.com`. Change `none` to `quarantine` after two weeks of clean reports.
4. Place a test order, open the message in Gmail → *Show original*: SPF, DKIM and DMARC must all say PASS.

## 7. Webhooks

Do this when the accounts exist.

**Razorpay** → Account & Settings → Webhooks

- URL `https://your-domain.com/webhooks/razorpay`
- Secret: a long random text, the same in `.env` as `RAZORPAY_WEBHOOK_SECRET`
- Events: `payment.authorized`, `payment.captured`, `payment.failed`, `order.paid`, `refund.processed`, `refund.failed`, all `payment.dispute.*`
- Payment capture: set to **automatic**

**Shiprocket** → Settings → API → Webhooks

- URL `https://your-domain.com/webhooks/courier`
- Token: a long random text, the same in `.env` as `SHIPROCKET_WEBHOOK_TOKEN`

Check: Admin → Settings & system shows the time of the last good webhook.

## 8. Security headers and search engines

1. With HTTPS working, set `CSP_ENFORCE=yes`, click through the shop and the admin, then `HSTS=yes` a day later.
2. Turn off any second copy of the site, or protect it with a password, so search engines see one address.
3. **Search Console (not done: needs your domain access):**
   1. search.google.com/search-console → Add property → *Domain* → your domain.
   2. Copy the TXT record into hPanel → Domains → DNS. Wait, then press Verify.
   3. Sitemaps → enter `sitemap.xml` → Submit.
   4. URL Inspection → test the home page and one product.
   5. After a week check Pages and Core Web Vitals. That is the first real field data for speed.

## Upgrade a running shop

Only adds tables and columns. Orders, invoices, numbers, photos, staff and stock stay. Try it on a [staging copy](#staging-copy) first. Allow about 15 minutes in a quiet hour.

1. **Close checkout:** Admin → Settings & system → *Stop new checkouts now*. Payments under way are still confirmed.
2. **Pause cron** in hPanel.
3. **Backup:** `php app/cli.php backup`. Download the file. Also export the database in phpMyAdmin.
4. **Copy the code folder**, for example `app` → `app-old` and `public` → `public-old`.
5. **Record the figures.** Put the new `app/` in place, then: `php app/cli.php figures > storage/logs/before.txt`. This command only reads. From here until step 7 visitors may see an error page, so do steps 5 to 7 without a break (about 2 minutes).
6. Put the new public files in place: for layout B the *contents* of `public_html/` from the ZIP go into `public/`. **Keep** `.env`, `storage/`, `assets/img/uploads/` and `assets/img/opt/uploads/` (your uploaded photos).
7. `php app/cli.php migrate`. If the connection drops, run it again: it continues where it stopped. Without SSH, import `upgrade/upgrade-005.sql` in phpMyAdmin **once**.
8. `php app/cli.php figures > storage/logs/after.txt`. **Both files must be identical.** If not, go to [Rollback](#rollback).
9. Turn cron on. Do the [smoke check](#smoke-check). Open checkout.

What changes for existing data:

- Orders already paid but not yet sent need the box size entered once before the courier can be booked. Admin asks for it.
- Old marketing sign-ups become *waiting for confirmation*. They get no offers until they confirm.
- Free delivery above an amount is off until you switch it on in Boxes and delivery rules.

## Smoke check

About 5 minutes after every release:

- [ ] `/healthz` shows `"ok":true`.
- [ ] Home, Shop, one product, one old address (`/product-et-001.html` must jump to `/product/et-001`).
- [ ] `/.env`, `/app/cli.php`, `/storage/logs/php-error.log`: all must be 403 or 404.
- [ ] Contact form: a test message arrives in Admin → Conversations.
- [ ] Admin sign-in with two-step code. The mode badges show what you expect (off, test or live).
- [ ] System health page: worker just seen, no failed tasks, no new alert.
- [ ] PIN check on a product that is sold online (if any).

## Rollback

**Nobody has ordered since the upgrade:** put the old `app` and `public` folders back and restore the backup from step 3:

```bash
php app/cli.php restore storage/backups/<file> --force
php app/cli.php figures      # with the new app; compare with before.txt
```

**Orders arrived after the upgrade:** do not restore the old database, it would lose them. Keep the new version, leave checkout closed, and fix forward. If you must restore, first download the Orders and Payments files, then run `php app/cli.php reconcile` afterwards: it finds payments that the old database doesn't know.

## Staging copy

1. hPanel → Subdomains: make `staging.your-domain.com` and protect it with a password (Advanced → Password Protect Directories).
2. A **separate** database. Restore a backup into it.
3. `.env`: own `SITE_URL` and `APP_KEY`, the **same `BACKUP_KEY`** for the restore, `PAYMENTS_MODE=test` with `rzp_test_` keys, `SHIPPING_MODE=simulate`, `ALLOW_SIMULATORS=yes`, `MAIL_MODE=log`.
4. A staging copy holds real customer data after a restore. Delete it when you are done.

**Cutover** to the live address: run the smoke check on staging, lower the DNS time (TTL) to 300 a day before, follow *Upgrade* on the live site, point the domain, check HTTPS and both webhooks, raise the TTL again.
