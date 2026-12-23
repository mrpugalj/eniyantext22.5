# Routes, webhooks and commands

## Public storefront

All of these pages are cached and return an ETag. A request that repeats a matching ETag gets 304.

| Method & path | Purpose |
|---|---|
| `GET /` | Home. |
| `GET /products.html`, `/new-arrivals.html`, `/collections.html`, `/gallery.html`, `/about.html`, `/wholesale.html`, `/contact.html`, `/privacy.html` | Site pages. With a query string they send `X-Robots-Tag: noindex, follow`. |
| `GET /product/{code}` | **The single product template.** Upper-case codes redirect (301) to lower case. Unknown codes return 404. |
| `GET /services`, `/services/{slug}`, `/blog`, `/blog/{slug}`, `/faq` | Pages from the content studio. Old addresses redirect. |
| `GET /product-{code}.html`, `/product.html?p={code}` | Old URLs: 301 to `/product/{code}`. |
| `GET /policies/{privacy\|shipping\|returns\|terms}` | The latest published version of the policy. |
| `GET /sitemap.xml`, `/robots.txt`, `/catalog.js`, `/healthz` | Sitemap (with images and lastmod), robots rules, catalogue data for the scripts, health check. |

## Bag, checkout, orders (private, `no-store`, `noindex`)

**All POSTs need the CSRF token**, sent as the `_csrf` field or the `X-CSRF-Token` header.

| Method & path | Purpose |
|---|---|
| `GET /api/csrf` | Returns the CSRF token: `{token}`. |
| `POST /api/enquiry` | Contact, bulk or product enquiry. Goes to the leads inbox. Throttled. Has a honeypot field. |
| `GET /api/pincode?pin=` | `{ok, message, cod, etd}`. |
| `GET /cart` | Show the bag. |
| `POST /cart/add` | Add `variant`, `qty`. |
| `POST /cart/import` | JSON `{items:[{variant,qty}]}`, sent from the browser bag. |
| `POST /cart/update` | Change quantities. |
| `POST /cart/coupon` | Apply or remove a coupon. |
| `GET /checkout` | Show the checkout form. |
| `POST /checkout` | Place the order. The `idempotency_key` makes a double submit return the same order. |
| `GET /pay/{pid}` | Payment page (Razorpay Checkout). |
| `POST /pay/{pid}/verify` | Signature verification. |
| `POST /pay/{pid}/simulate` | Simulate mode only. |
| `POST /checkout/quote` | Fresh delivery price and totals for the address. Bound to the bag and valid for the minutes set in the rules. |
| `GET /order/{pid}/status` | Payment state while it is being confirmed. |
| `POST /order/{pid}/again`, `/help`, `/review` | Buy again at today's price, ask a question, review a delivered item. |
| `POST /api/offers`, `GET`/`POST /offers/confirm`, `/offers/stop` | Email offers: ask, confirm, stop. |
| `POST /api/reviews/report` | Report a review. |
| `GET /order/{pid}` | Order page. The owner or the secret link may open it. `?t=` is moved into the session and stripped from the URL. Anyone else gets 404. |
| `GET /order/{pid}/invoice` | The invoice. |
| `GET` / `POST /order/{pid}/return` | Return request form and submission. |
| `POST /order/{pid}/cancel` | Customer cancellation. |
| `/account`, `/account/login`, `/account/register`, `/account/logout`, `/account/forgot`, `/account/reset` | Customer account. |

## Webhooks (no CSRF; authenticated by signature or token)

| Path | Authentication | Behaviour |
|---|---|---|
| `POST /webhooks/razorpay` | `X-Razorpay-Signature` = HMAC-SHA256 of the raw body with the webhook secret. | Stored once per `X-Razorpay-Event-Id`. Replays answer 200 `duplicate`; a bad signature gets 401. Handles `payment.captured`, `payment.failed`, `payment.authorized`, `order.paid`, `refund.processed`, `refund.failed`, `payment.dispute.created/won/lost/closed`. |
| `POST /webhooks/courier` (alias `/webhooks/shiprocket`) | `x-api-key` equals `SHIPROCKET_WEBHOOK_TOKEN`. | Stored once per body hash. Updates the shipment, its tracking events, the order status, COD collection and NDR deadlines. |

## Admin (`/admin/…`)

Every route requires all of the following:

- a signed-in staff session that is not revoked;
- the password has been changed from the one-time password;
- two-step sign-in has been passed;
- the role permission for that action.

Every POST also needs CSRF. Areas: home, `queue`, `business`, `orders`, `shipping`, `returns`, `finance`, `products`, `inventory`, `labels`, `customers`, `support`, `reviews`, `promotions`, `campaigns`, `content`, `reports`, `settings`. The old addresses `/admin/payments`, `/admin/leads/{id}` and `/admin/system` jump to their new places.

Other admin routes:

- `GET /admin/download/{token}`: a one-time CSV export link.
- `GET /admin/returns/evidence/{id}`: return photos, served only through this authorised route.

## Command line (`php app/cli.php …`)

| Command | Purpose |
|---|---|
| `migrate` | Apply new migrations. |
| `figures` | Read-only totals of products, stock, orders, invoices and money. Compare before and after an upgrade. |
| `seed [file]` | Import the catalogue (source package only). |
| `create-owner <email> <name>` | The first owner account (prints a one-time password). |
| `reset-staff-mfa <email>` | Clear a staff member's two-step sign-in. |
| `cron` | Every minute: scheduled tasks, then the job queue. |
| `worker [seconds]` | Work the job queue only. |
| `expire-holds`, `alerts`, `reconcile` | Run one task now. |
| `backup`, `restore <file> [--force]` | Encrypted backup and restore. |
| `status` | Heartbeats and queue counts. |
