# Issue register

Only open points. What was repaired is at the end.

## Must be closed before real online sales

| # | Open point | Impact | Next action | Who |
|---|---|---|---|---|
| 1 | Legal name and GSTIN are empty | Invoices are not valid; they show a warning | Enter in Store settings | Shop |
| 2 | GST rates, HSN, and tax on delivery and COD are not confirmed | Wrong tax. *Sell online* stays locked. | Accountant confirms | Shop + accountant |
| 3 | The 36 products have no checked price, stock, weight or size | They stay enquiry-only | Enter per product or by CSV | Shop |
| 4 | Box sizes are examples | Wrong freight, loss per parcel | Measure your boxes | Shop |
| 5 | Razorpay never contacted: only simulated | Real payment, refund or settlement may behave differently | Test keys, then [LAUNCH.md](LAUNCH.md) step A | Developer |
| 6 | Shiprocket never contacted. Two parts are **assumptions**: (a) looking up an order by its number after a timeout (`GET /orders?search=`), (b) that prices include GST and how the COD part is shown | (a) An unknown booking can't be cleared automatically. The code then stops for a person instead of booking again. (b) Displayed freight could be too low | Step B with one real parcel; adjust `Shiprocket::findOrder` or the setting *courier price includes GST* | Developer + shop |
| 7 | Hosting plan never seen: PHP, cron each minute, mail, limits, disk | Late emails and bookings, or failed uploads | Checklist at the top of [DEPLOY.md](DEPLOY.md) | Developer |
| 8 | No email was really sent; SPF, DKIM, DMARC not set | Order mails missing or in spam | [DEPLOY.md](DEPLOY.md) section 6 | Developer |
| 9 | Policies are drafts | Legal risk | Check and publish | Shop |
| 10 | Off-site backup needs a person or a computer that fetches it; no restore done on Hostinger | Data loss if the server is lost | [OPERATIONS.md](OPERATIONS.md#backups), rehearse on staging | Shop + developer |

## Should be done, doesn't block

| # | Open point | Impact | Next action | Who |
|---|---|---|---|---|
| 11 | Main photo appears after about 3 s in the lab on a slow phone; the aim is 2.5 s for real visitors | Possibly slower first view on weak phones | Read Core Web Vitals after four weeks. Next step if needed: fewer font files | Developer |
| 12 | Tested only in Chromium, with phone and tablet sizes | Possible differences on iPhone (Safari) and Firefox | Try the main steps on real phones | Developer |
| 13 | Barcode labels were not printed or scanned with real devices | Bars too small for the scanner | Print one sheet, scan 5 | Shop |
| 14 | Settlement, remittance and courier bill files were made by us | Column names may differ | Send one real file each | Shop + developer |
| 15 | Search Console and domain not set up | Slower listing in Google | [DEPLOY.md](DEPLOY.md) section 8 | Shop + developer |
| 16 | No outside uptime check | A full outage is noticed late | Uptime service on `/healthz` | Developer |
| 17 | Automatic WhatsApp and visitor statistics are not built | None: they are off | Decide if wanted | Shop |
| 18 | No outside security test | Unknown weak points | Before larger sales: a penetration test | Shop |
| 19 | Some shared hosts forbid database triggers | The stock and audit history is protected by the program only | Skip the optional file | none |

## Repaired in this version

| Problem in the version supplied | Now | Proof |
|---|---|---|
| Delivery price was one flat amount, whatever weight or place | Real quote by weight, box and PIN | U28–48 |
| PIN check could promise delivery while the courier service was down | Says “try again” | U40 |
| Parcel weight and size were read again after the sale | Fixed at checkout | U43 |
| Return pickups always used Tamil Nadu as state | From the shop's settings | Read in the code; not yet sent to Shiprocket (issue 6) |
| Shipping *off* could fall back to the simulator | Off is off; simulators refuse public addresses | U34, U41, U52 |
| COD fee could be missing or counted twice for the courier | Collect amount = order total | U46 |
| Home page offered *Add to bag* for products that can't be bought | *Add to list* (enquiry list); the server refuses too | U69, A7d |
| Small gold and grey text was hard to read; logo name wrong | Accessibility 100 in Lighthouse | [Speed](TEST-REPORT.md#speed) |
| Scheduled cleanup would have failed (found while testing) | Works; test 17e runs every task | A17e |
| Header was wider than a 1,366 px screen with eight menu items (found while testing) | Fits from 360 to 1,920 px | B |
