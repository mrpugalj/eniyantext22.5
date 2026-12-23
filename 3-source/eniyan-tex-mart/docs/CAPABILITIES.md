# Feature matrix

**How to read “Proof”:** `U` = `tests/run.php`, `A` = `tests/acceptance.mjs`, `B` = `tests/browser.mjs`, `D` = `tests/drills.php`, with the test number.

| Level | Meaning |
|---|---|
| **Tested** | Our own code, tested on a real database and web server |
| **Simulated** | Tested against the built-in stand-in for Razorpay or Shiprocket. **This does not prove the real service works.** |
| **Sandbox** / **Live** | Tested with the provider. **Nothing is at this level yet**: no accounts were available. |

## Catalogue and shop front

| Feature | Level | Proof | Still needed |
|---|---|---|---|
| Existing design kept; eight editable main pages | Tested | A13e–f, B, screenshots | Your look at it on real phones |
| One product template, old addresses redirect | Tested | A17a | |
| Sizes and colours with own price, stock, photo, weight | Tested | U68, A9a–d, B | Real data |
| Search, filters, wishlist, quick view, related | Tested | A3a, A3c, A17b, B | |
| Only checked products can be bought | Tested | U69, A7d, A9b | Prices, stock, GST |
| Draft, enquiry, scheduled, published, archived | Tested | A9, A13d, A17e | |
| Photo safety, sizes, limits, unused photos | Tested | A9c, D (storage full) | AVIF for uploads depends on the server's `gd` |
| CSV import with matching, row errors, chosen rows | Tested | A9f–g | |
| Stock ledger, holds, last piece race | Tested | U18–22, U27, U73 | |
| Barcodes, labels, scan and pack | Tested | U33, U72, A9h, A10e, A15a | Print test on your printer, test with your scanner |
| Reviews after delivery, approval, honest average | Tested | U66, A11a | |
| Services, packages, blog, questions, gallery | Tested | A13a–g | Package prices, if wanted |

## Delivery and checkout

| Feature | Level | Proof | Still needed |
|---|---|---|---|
| One quote service for product, bag, checkout, admin, booking | Simulated | U28–32, U36–44, A10b | Compare with real Shiprocket prices |
| Box choice, volume weight, split parcels | Tested | U28, U31, U48 | Your real boxes |
| Free delivery per item and above an amount, shop's share | Tested | U29–30, U36–38 | Your decision |
| Outage: no false promise | Simulated | U40 | |
| Shipping off: no invented tracking | Tested | U41 | |
| Quote bound to bag, address, method; new yes on change | Tested | U42 | |
| Later edits don't change sold orders | Tested | U43 | |
| COD rules, phone check, fee once | Simulated | U45–46, U49, U51, A10b–d | Your decision |
| Same total everywhere | Simulated | U44, B | |
| Guest and account checkout, saved addresses | Tested | A3, U71 | |

## Payment and after-sales

| Feature | Level | Proof | Still needed |
|---|---|---|---|
| Razorpay payment, signatures, webhooks | Simulated; signature format checked against the documentation | U16, U24–25, U35, U52–54, A4 | Test keys, then live keys |
| Late, lost, double, wrong-amount payments | Simulated | U53–56 | Test keys |
| Shiprocket booking, tracking number, label, pickup | Simulated | U17, U47, U57, U60, A5 | Account, [issue 6](ISSUES.md) |
| Undelivered, partial delivery, return to origin | Simulated | U49, U60 | Account |
| Partial cancellation, returns, exchange | Tested; refunds simulated | U61–65, A6, A11d | |
| Refund limits, timeouts, failures | Simulated | U26, U58–59 | Test keys |
| COD remittance, courier bills, disputes | Tested with sample files | U50, A10g–h | A real file from Shiprocket |
| Settlement import | Tested with sample files | U25, A8a | A real file from Razorpay |
| GST invoices, credit notes, gap-free numbers | Tested | U3, U6, U23, A4d, A5e | GSTIN, accountant |

## Admin

| Feature | Level | Proof |
|---|---|---|
| Home by role, work queue with owner, due time, notes | Tested | A8a, A10d, A16a |
| Business dashboard; every figure opens its list | Tested | A6d, A12a–d |
| Orders, finance, shipping, stock, customers, conversations | Tested | A5–A12, A16a |
| Filters, sorting, columns, totals, saved views, search box | Tested | A15a–b |
| 11 downloads that agree with the dashboard | Tested | A12a–f, U12, D (expired file) |
| Offers with start and end, no double reduction | Tested | U67, A14a |
| Email campaigns with confirmed consent | Tested, mail not really sent | U70, A14b |
| Automatic WhatsApp campaigns | **Not available**, off | needs an approved API account |
| Roles on every page and action | Tested | U9, A16a–b |
| Two-step sign-in, sign out everywhere, audit | Tested | U11, U74, A1a, A7e |
| Remove personal details, keep the accounts | Tested | A15c |

## Technology

| Feature | Level | Proof | Still needed |
|---|---|---|---|
| Fresh install and upgrade with existing orders | Tested | [TEST-REPORT.md](TEST-REPORT.md#install-upgrade-and-recovery) | The same on Hostinger |
| Backup and restore | Tested | U75 | Off-site copy, rehearsal |
| Mail down, worker killed, cron gap, disk full | Tested | D | |
| Private files closed (both folder layouts) | Tested on Apache | [TEST-REPORT.md](TEST-REPORT.md#folder-layouts) | Check on Hostinger |
| Speed | Lab only | [TEST-REPORT.md](TEST-REPORT.md#speed) | Real visitors |
| SEO data, sitemap, noindex | Tested | A3b, A17b–d | Search Console |
| Visitor numbers, conversion | **Not built** | | A consent tool, if wanted |
