# Eniyan Tex Mart: online shop platform

The full shop: the existing storefront design, served from a database, with a bag, checkout, Razorpay payments, Shiprocket shipping, GST invoices, returns and an admin console.

- Plain **PHP 8.1+ and MySQL 8 or MariaDB 10.6+**, with no Composer packages. It runs on Hostinger shared hosting as it is.
- There is **one product page template**, at `/product/<code>` (for example `/product/et-001`). The old pages (`product-et-001.html`, `product.html?p=…`) redirect to it permanently (301).
- **Safe by default:**
  - Payments and shipping start **off** (customers order on WhatsApp) until Razorpay and Shiprocket keys are added to `.env`. `simulate` is for local testing only.
  - Live mode needs real keys *and* `LIVE_LAUNCH_APPROVED=yes`. Set that flag only after the checklist in [docs/LAUNCH.md](docs/LAUNCH.md) is complete.
  - Every product imported from the old site is **enquiry-only** (no price shown, no Buy button) until staff verify its price and stock in the admin.

## Put it on Hostinger

- New site: [docs/DEPLOY.md](docs/DEPLOY.md), sections 1 to 8.
- The older version is already running: [Upgrade a running shop](docs/DEPLOY.md#upgrade-a-running-shop). **Never import `schema.sql` or `seed.sql` over it.**

## Status

Browsing, enquiries, WhatsApp orders and the admin are tested. Online payment and courier booking are tested **only with built-in simulators** and are switched off. What is missing before real sales: [docs/LAUNCH.md](docs/LAUNCH.md) and [docs/ISSUES.md](docs/ISSUES.md).

## Tests

Only with a **test** database: they erase it. Commands and results: [docs/TEST-REPORT.md](docs/TEST-REPORT.md).

## Folder layout

| Folder | What it holds |
|---|---|
| `app/src` | Application code (`App\…` classes). |
| `app/routes` | URLs: `web.php` (shop) and `admin/*.php` (console). |
| `app/views` | Page templates and the storefront page shells (`pages.json`). |
| `database/` | **Ready-to-import SQL for phpMyAdmin**: `schema.sql` (all 76 tables), `seed.sql` (starting catalogue and content), `triggers-optional.sql` (extra hardening; skip it if the host refuses). |
| `app/migrations` | The same schema as numbered migrations, for `php app/cli.php migrate`. After changing one, run `node tools/build-schema.js` to rebuild `database/schema.sql`. |
| `public/` | What visitors see: `index.php`, CSS, JS and images. The top-level `.htaccess` points the site here. |
| `storage/` | Private files: logs, encrypted backups, exports, upload evidence, cache. **Never** web-served. |
| `tools/` | The catalogue import file, schema builder, image optimiser, page-shell builder and lint script. |
| `tests/` | Unit, integration and acceptance tests. |
| `preview/` | Old static demo for Vercel (`vercel.json`). Not part of the shop. |
| `docs/` | Deployment, admin guide, API, state diagrams, runbooks, launch checklist, issue register, evidence. |

## Documents

| Document | What it covers |
|---|---|
| [docs/LAYERS.md](docs/LAYERS.md) | What each of the 10 layers contains and where it lives. |
| [docs/DEPLOY.md](docs/DEPLOY.md) | Hostinger installation, cron, updates, rollback. |
| [docs/ADMIN-GUIDE.md](docs/ADMIN-GUIDE.md) | Day-to-day use of the admin console. |
| [docs/API.md](docs/API.md) | Route map, webhooks, CLI commands. |
| [docs/ROLE-MATRIX.md](docs/ROLE-MATRIX.md) | Who may do what. |
| [docs/METRICS.md](docs/METRICS.md) | Exact meaning of every figure. |
| [docs/CSV-DICTIONARY.md](docs/CSV-DICTIONARY.md) | Every column of every download, with invented sample rows. |
| [docs/TEST-REPORT.md](docs/TEST-REPORT.md) | What was tested, how, and what was not. |
| [docs/STATES.md](docs/STATES.md) | Order, payment, shipment and return state diagrams. |
| [docs/OPERATIONS.md](docs/OPERATIONS.md) | Scheduled jobs, alerts, backup/restore, incident runbooks. |
| [docs/LAUNCH.md](docs/LAUNCH.md) | Merchant inputs and the go-live checklist. |
| [docs/ISSUES.md](docs/ISSUES.md) | Known issues and decisions. |
| [docs/CAPABILITIES.md](docs/CAPABILITIES.md) | Feature matrix: tested, simulated or open, with proof. |

## For developers

After changing any of these, rebuild:

| Changed | Run |
|---|---|
| `app/migrations/*.sql` | `node tools/build-schema.js` |
| Page shells in `tools/build-views.js` | `node tools/build-views.js` |
| Roles, metrics or download columns | `php tools/build-docs.php` |
| Static demo | `node tools/build-preview.js` |
