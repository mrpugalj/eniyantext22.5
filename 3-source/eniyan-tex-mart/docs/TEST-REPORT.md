# Test report

**Date:** 23 December 2026. **Place:** a private test server (Linux, PHP 8.3.6, Apache 2.4, MariaDB 10.11), not Hostinger. MySQL 8 was not tested in this round.

## What kind of proof this is

| Kind | Status |
|---|---|
| **Simulated:** built-in stand-ins for Razorpay and Shiprocket | Done, results below |
| **Sandbox:** Razorpay test keys, approved Shiprocket test | **Not done**: no accounts |
| **Live:** real payment, real parcel, real email | **Not done**: needs accounts and written approval |

**The shop is therefore not declared ready for real online sales.** Open points: [ISSUES.md](ISSUES.md).

## Results

| Test | Command | Result |
|---|---|---|
| PHP syntax | `sh tools/lint.sh` | all files OK |
| Rules and database | `php tests/run.php` | 75 of 75 |
| Customer and staff journey over HTTP | `node tests/acceptance.mjs` | 86 of 86 |
| Real browser (Chromium): phone 390, tablet 820, desktop 1366 | `node tests/browser.mjs` | 22 of 22 |
| Things that go wrong | `php tests/drills.php` | 6 of 6 |

The last four were also run on a shop installed from `eniyan-hostinger.zip`, with the same results. Raw output: `docs/evidence/tests/`.

For comparison, the version supplied passed its own 29 and 41 tests. Those tests are included in the ones above.

## Release gates from the brief

| Gate | Result | Proof |
|---|---|---|
| 1. Product with two variants, checks, limits, labels, last piece, holds | Pass | A9a–h, U22, U27, U68–69 |
| 2. All delivery examples, same total everywhere, later edits change nothing | Pass, prices simulated | U28–48 |
| 3. Payment success, failure, retry, double, late, refund, settlement; COD; timeout; undelivered; partial; return | Pass, simulated | U24–26, U45–65, A4–A6, A10 |
| 4. Delivered order → review → question → partial return → refund; figures agree; private data closed | Pass | A6, A7, A11, A12, A16 |
| 5. Service, package, blog, gallery; Diwali offer; consent; menus, keyboard, old addresses, sitemap | Pass | A13, A14, A17, B |
| 6. Clean install, upgrade, restore, cron gap, outage, mail down, disk full, rollback | Pass on the test server | below, U40, U75, D |
| 6. Razorpay test mode and Shiprocket | **Open** | [LAUNCH.md](LAUNCH.md) steps A and B |

## Install, upgrade and recovery

| Check | Result |
|---|---|
| New install from `schema.sql` + `seed.sql` | 76 tables, 36 products, none sold online |
| Upgrade of the supplied version **with an order, payment, invoice, refund, credit note** | `figures` before and after: identical |
| The same with `upgrade-005.sql` as in phpMyAdmin | Identical |
| New and upgraded database compared | Same columns everywhere |
| Upgrade stopped half way, then started again | Continues, figures identical |
| Paid order from before the upgrade | Can be booked after entering the box size |
| Old marketing sign-up | Waits for confirmation, gets nothing |
| Rollback: old program + backup | Works, figures identical |
| Backup → restore | Figures identical |

## Folder layouts

Tested over HTTP: `.env`, program, database files, logs, documents, tests, tools.

| Layout | Answer for private files |
|---|---|
| A: only `public_html` is public (recommended) | 403, 404 or 400 |
| B: whole project inside `public_html` | 403; `preview/` 404 |

## Speed

**Lab measurement** with Lighthouse 12.8.2: simulated slow phone, middle of three runs, same server for both versions. **There are no field data** from real visitors, so the aims (LCP ≤ 2.5 s, INP ≤ 200 ms, CLS ≤ 0.1 for 75% of visits) are **not proven**.

| Page | Score | Main photo visible (LCP) | Blocking time | Layout shift | Downloaded | Requests | Accessibility |
|---|---|---|---|---|---|---|---|
| Home | 67 → **90** | 5.63 → **3.46 s** | 418 → **99 ms** | 0 → 0 | 1,632 → **847 KB** | 47 → 36 | 97 → **100** |
| Shop list | 93 → 93 | 2.99 → 3.08 s | 92 → **58 ms** | 0 → 0 | 1,118 → **570 KB** | 39 → 32 | 95 → **100** |
| Product | 91 → **94** | 3.38 → **2.85 s** | 60 → 128 ms | 0 → 0 | 751 → **509 KB** | 32 → 26 | 96 → **100** |
| Bag | 99 → 99 | 2.00 → **1.81 s** | 67 → 88 ms | 0.03 → 0.03 | 260 → 274 KB | 26 → 19 | 94 → **100** |

- LCP in the lab is still above 2.5 s on three pages.
- Blocking time varies by about 50 to 100 ms between runs, so small differences there mean little.
- SEO is 100, except the bag (66): it is hidden from search engines on purpose.
- The supplied report showed worse figures (home 49, list 57). They came from another computer and are not comparable.

**What was done:** one CSS file instead of eight, smaller photos for phones, hero photos loaded when needed, showroom photo in several sizes, photos kept when the list is redrawn, sections outside the screen drawn later.

## Large shop

With 30,000 extra test orders and 8,000 customers:

- Most admin pages: under 0.25 s. Business dashboard for a full year: 0.74 s. Shop pages: under 0.02 s.
- Download of 30,003 purchase lines: 0.6 s, 3 MB of memory.
- The 11 most used database queries all use an index.

## Screens

Shop pages at 360, 390, 768, 1024, 1366, 1440 and 1920 px, and 25 admin screens at 360, 768, 1024 and 1440 px: nothing wider than the screen, no script errors. Pictures: `eniyan-evidence.zip`.

## Not tested

- Hostinger itself, real mail delivery, Razorpay, Shiprocket.
- Safari, iPhone, Firefox, real devices, screen readers.
- Printed labels and a real scanner.
- Real files from Razorpay and couriers.
- Many visitors at the same moment (only two buyers for the last piece).
- An outside security test.

## Run the tests again

**Only on a test database. They erase it.** `tests/run.php` and `tests/fixtures.php` refuse a database whose name doesn't contain `test`, `staging` or `demo`. Run them as the web server's user, otherwise the shop can't write to its own logs afterwards.

```bash
export APP_ENV_FILE=/path/to/test.env          # simulate mode, own database
php tests/run.php
BASE=http://localhost:8080 node tests/acceptance.mjs
BASE=http://localhost:8080 PW=/path/to/node_modules/playwright node tests/browser.mjs
php tests/drills.php
```
