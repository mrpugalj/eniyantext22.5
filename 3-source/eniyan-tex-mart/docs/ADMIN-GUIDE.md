# Admin guide

Address: `your-domain.com/admin`. Works on a phone, tablet and computer.

**First sign-in:** change the one-time password, connect an authenticator app, and save the 8 recovery codes. Each code works once.

The badges at the top show **Payments** and **Shipping**: off, simulate, test or live. If they say *simulate* on the public site, stop and tell your developer.

**Search box at the top:** order number, SKU, barcode, tracking number, payment number, email or mobile.

## Every morning (10 minutes)

1. **Home → Needs action.** Red first. Each line shows how many, how old the oldest is, and opens the list.
2. **Work queue.** Press *Take*, do the next step it names, write a note, *Mark done*.
3. **Packing & shipping → To pack or book.**
4. **Conversations → Not answered.**
5. **Finance → Mismatches** (owner, finance). The list should be empty.

## Put a product on sale

1. **Products → New product**, or open one of the 36 existing ones. Those are *Enquiry only* until you finish these steps.
2. **Details:** name, code, category, description, care.
3. **Photos:** upload with a short description. The page shows how much space is left.
4. **Variants, prices and stock:** add sizes and colours, or *Add all combinations*. Each has its own SKU, price, stock and barcode. Empty weight or size = taken from the product.
   - MRP or “was” price: only a price you really asked for on 28 of the last 90 days is shown as a reduction.
5. **Delivery:** weight of one folded piece **with its own bag**, folded size, free delivery yes/no, COD yes/no.
6. **Stock:** *Receive stock* with the number of pieces.
7. GST rate confirmed under Settings → Store settings → GST rates.
8. *Preview*, then *Sell online*. If something is missing, the page lists it.

**Later:** give a date to publish on, or a sale price with start and end time.

**Many at once:** Products → *Import from CSV*. Upload, match the columns, look at every change and every bad row, tick the rows to use, save. Empty cells change nothing.

**Barcodes & labels:** *Make the missing barcodes*, set how many of each, print. Labels never contain customer details. They are your own codes, not the courier's.

## Pack and ship an order

1. Open the order. For cash on delivery, call the customer first and press *Confirmed* (or *Refused: cancel order*).
2. **Pack:** scan every piece, or type the SKU. A wrong piece is refused. You can finish only when all pieces are there.
3. Weigh the parcel and enter the weight and box. If it is heavier than planned it goes to the list for differences. **The customer never pays more.**
4. *Get tracking number*, pickup, print label.
5. No courier connection yet? Enter the courier's name and tracking number by hand.

For several orders tick them and press *Check first…*. You see which can be done and which are skipped, and why.

## How the delivery price is made

1. Weight of all pieces + the box once.
2. A box that really fits is chosen. Too much for one box: several parcels, or “ask us” when it can't be packed.
3. Volume weight = length × width × height in cm ÷ the divisor (5,000 to start). The larger of real and volume weight counts, rounded up to the next step (0.5 kg to start).
4. The courier's own price is used. Lowest suitable standard service first.
5. Free pieces: the customer pays only for the other pieces. The shop pays the rest; you see it as *Delivery paid by the shop*.
6. The price holds for 10 minutes. If anything changes, the customer must agree again.
7. No price from the courier = no order with a guessed price. A flat price is used only if you allow it in the rules.

Try any parcel under **Packing & shipping → Weight and price calculator**.

## Cancel, return, exchange, refund

- **Cancel some pieces:** open the order, enter the number of pieces, *Cancel the pieces entered above*. Stock and money are worked out for you.
- **Cancel all:** *Cancel and refund*.
- **Return:** the customer asks from the order page. *Approve and book pickup* → *The parcel is at the shop* → inspect each piece: good (back to stock) or damaged → refund.
- **Exchange:** *Send replacement*. It makes a ₹0 order with its own parcel.
- **Refund:** owner and finance only, never more than was paid. It goes back the way it was paid. “Pending” means the bank has not confirmed; **don't send it twice**.
- **COD refund:** pay by bank or UPI, then enter the reference number.

There is no “mark as paid” button. Use *Ask the gateway again*.

## Money

| Page | For |
|---|---|
| Payments | Expected and received, fee, method, reasons for failures |
| Settlements | Upload the Razorpay file. Same file twice = no change. |
| Cash on delivery | Still to collect, collected, in the bank, late, disputed. Upload the courier's file. |
| Mismatches | Every difference, until someone explains it |
| Daily reconciliation | One page per day, download as CSV |
| Business dashboard | All figures with their meaning: [METRICS.md](METRICS.md) |

Net sales are **not** profit. A margin appears only for items with a cost price.

## Customers, conversations, reviews

- Contact details are hidden. *Show full contact* asks for a reason and is recorded.
- Guests with the same mobile number are not merged: a typed number proves nothing.
- **Conversations:** contact, bulk and service questions and order problems. Give each an owner, a priority and a date.
- **Reviews:** only people who received the item can write one. It appears after you approve it. Don't reject a review because it is bad; reject only with an allowed reason.

## Offers and campaigns

- **Festival offer:** Offers & coupons → *New offer*: products, % or ₹, start and end (Indian time), banner. *Preview* shows the new price of each item. It starts and ends alone. Two offers never add up on one piece.
- **Campaigns** by email are off. Turn them on in Store settings after email works. Only people who confirmed their address get them. Send yourself a test first. *Pause* stops at once.
- Automatic WhatsApp is not available without a WhatsApp Business API account.

## Content studio

- Main pages, home page, menu, services, blog, questions, gallery, categories, policies.
- *Preview* before publishing, or choose a time. Older versions can be brought back.
- A changed address keeps working: the old one jumps to the new one.
- Pages the shop needs (checkout, policies) can't be removed.

## Downloads

Reports & downloads → *Downloads*. Choose period and columns. The link works once, for 15 minutes. Full names and numbers need your password and a reason. Column meanings: [CSV-DICTIONARY.md](CSV-DICTIONARY.md).

## Staff

Give everyone an own account with the smallest role: [ROLE-MATRIX.md](ROLE-MATRIX.md). When someone leaves: *Switch off* and *Sign out everywhere* the same day.

## Emergency

Settings & system → **Stop new checkouts now**. Browsing, WhatsApp and payments under way continue. More: [OPERATIONS.md](OPERATIONS.md#what-to-do-when).
