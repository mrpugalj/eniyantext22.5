# Launch: what is needed from the shop, costs, and the go-live checklist

**The shop is not ready for real online payments yet.** Live payments and live shipping are locked: `live` in `.env` counts as *off* until `LIVE_LAUNCH_APPROVED=yes` is also set. Browsing, enquiries and WhatsApp orders don't depend on this.

The admin shows the same open points under Settings & system → *Ready for online sales?*

## 1. Needed from Eniyan Tex Mart

Put secrets only into `.env` on the server. Never send them by email, WhatsApp or chat.

| # | What | Where it goes | Blocks |
|---|---|---|---|
| 1 | Legal business name, GSTIN, registered address | Settings → Store settings | Invoices |
| 2 | HSN code and GST rate for each kind of product, **confirmed by your accountant** | Settings → Store settings → GST rates | Selling online |
| 3 | How GST applies to delivery and COD charges, invoice and credit-note wording: accountant | Store settings | Selling online |
| 4 | For each product to sell: real price (and MRP), stock count, weight, folded size, sizes/colours | Products, or *Import from CSV* | That product |
| 5 | The boxes and bags you really use: inner size, wall, empty weight, maximum weight | Packing & shipping → Boxes and delivery rules | Correct freight. Starter sizes are only examples. |
| 6 | Delivery policy: free delivery (which products, from what amount), extra packing charge, PINs you don't serve | Boxes and delivery rules | Correct charge |
| 7 | COD: yes or no, limit, fee, PINs without COD, confirm by phone or not | Boxes and delivery rules | COD (off now) |
| 8 | Return time, what can't be returned, who pays return freight | Content studio → Policies | Launch |
| 9 | Final text for privacy, shipping, returns and terms (drafts are in place) | Content studio → Policies | Launch |
| 10 | Pickup address, contact person, phone and hours; the pickup nickname in Shiprocket | Store settings | Courier booking |
| 11 | Domain sign-in (DNS) and the preferred address | hPanel | HTTPS, email, Search Console |
| 12 | Razorpay account with finished KYC: test keys first, live keys later | `.env` | Online payment |
| 13 | Shiprocket account with KYC and wallet balance: API user | `.env` | Live freight and booking |
| 14 | Sender mailbox and alert mailbox | `.env` | Order emails |
| 15 | WhatsApp Business API, only if automatic WhatsApp messages are wanted | Not connected | Automatic WhatsApp (chat buttons work now) |
| 16 | Prices for service packages, if they should be shown | Content studio → Services | Nothing: pages say “ask for a price” |
| 17 | Owner and staff names with their roles | Settings → Staff & roles | Admin access |
| 18 | Disk space of the hosting plan | Store settings | The storage meter |

## 2. Running costs

The ₹19,000 in the brief is the one-time project quotation. It is not a store setting and does **not** include the costs below. Prices change, so ask each provider for today's price; none is assumed here.

| Cost | Paid to | How it is charged | Where to see it |
|---|---|---|---|
| Hosting | Hostinger | Per year; the renewal price can differ from the first year | hPanel → Billing |
| Domain | Registrar | Per year | Registrar account |
| Mailboxes | Hostinger or other | Per mailbox and month, or included in the plan | hPanel → Emails |
| Payment gateway | Razorpay | Percentage of each payment + GST on the fee; differs by method | Razorpay → Pricing. Real fees appear in Finance after a settlement import. |
| Courier | Shiprocket | Per parcel by weight and distance; extra for COD, returns and undelivered parcels | Shiprocket → Rate calculator. Billed freight appears in Packing & shipping. |
| COD handling | Shiprocket | Fixed fee or percentage per parcel | Shiprocket plan |
| WhatsApp or SMS | Approved provider | Per message or conversation, only if added later | Provider |
| Packing material | Supplier | Per box | Your purchase bills |
| Accountant, maintenance | As agreed | As agreed | none |

## 3. Go-live checklist

### Step A: staging with Razorpay **test** keys (sandbox)

- [ ] `php tests/run.php`, `node tests/acceptance.mjs`, `node tests/browser.mjs`, `php tests/drills.php` pass on a **test** database.
- [ ] Test card, test UPI, failed payment, closed payment window: each shows the right order status.
- [ ] Webhook test shows *processed* in Finance → Gateway events. No bad signatures.
- [ ] Partial and full refund reach *processed*; credit note is right.
- [ ] One settlement file imported without unexplained differences.
- [ ] The accountant has checked one invoice inside Tamil Nadu (CGST + SGST), one outside (IGST) and one credit note.

### Step B: Shiprocket with the real account (costs money, needs your yes)

- [ ] Price in the shop calculator = price in Shiprocket for the same PIN, weight and box: 3 PINs, once with COD. Check whether prices include GST and COD.
- [ ] One test parcel: booking, tracking number, label, pickup. Then cancel it in Shiprocket.
- [ ] **Double-booking check:** search the same order number in Shiprocket; there must be exactly one. Confirm the order search used after a timeout works (issue 6).
- [ ] Webhook event arrives.
- [ ] COD parcel: the amount to collect is exactly the order total.
- [ ] Return pickup books from the customer to the right address.

### Step C: operations

- [ ] Cron every minute, worker seen.
- [ ] Backup made, copied off the server, **restored on staging**, time written down.
- [ ] Alert mail received. Outside uptime check active.
- [ ] SPF, DKIM, DMARC pass.
- [ ] `CSP_ENFORCE=yes`, a day later `HSTS=yes`.
- [ ] Every staff member has an own account with the smallest suitable role.
- [ ] Checked on a real Android phone and a real iPhone.

### Step D: go live

- [ ] The owner approves in writing, with a date.
- [ ] `.env`: live keys, `PAYMENTS_MODE=live`, `SHIPPING_MODE=live`, `LIVE_LAUNCH_APPROVED=yes`, `ALLOW_SIMULATORS=no`.
- [ ] Turn on *Sell online* for a **few** products first.
- [ ] One real small order: pay, book, deliver, refund. Compare the amounts in shop, Razorpay and invoice.
- [ ] Watch the work queue twice a day for the first two weeks.

**Stop at any time:** Settings & system → *Stop new checkouts now*, or `PAYMENTS_MODE=off`.
