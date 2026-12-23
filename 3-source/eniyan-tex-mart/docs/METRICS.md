# Metric definitions

> Made by `php tools/build-docs.php` from the code. Do not edit by hand.

The same text appears in the admin next to each figure. Every figure opens the list behind it.

| Figure | Exact meaning |
|---|---|
| **Gross merchandise value** | Regular price × pieces ordered, GST included, of orders confirmed in the period. Before every reduction, cancellation and return. |
| **Discounts** | Offer reductions + coupons on the same orders. |
| **Cancelled and returned goods** | What was paid (or due) for pieces of these orders that were cancelled, came back undelivered or passed a return inspection, whenever that happened. |
| **Net merchandise sales** | Gross value − discounts − cancelled and returned goods. GST included. This is not profit. |
| **GST in net sales** | GST contained in the net pieces, from the rate stored on each order line. Rounded per line to the paisa. |
| **Delivery charged to customers** | Delivery charges on confirmed orders that were not cancelled. GST included. |
| **COD fees charged** | COD fees on confirmed orders that were not cancelled. |
| **Delivery paid by the shop (planned)** | Freight quoted at checkout − delivery charged, on orders that were not cancelled. |
| **Courier cost** | Billed freight from imported courier bills. Parcels without a bill are counted separately and never guessed. |
| **Online payments captured** | By capture date, before gateway fees. |
| **COD collected by couriers** | By delivery date. Not yet in the bank. |
| **COD received in the bank** | By remittance date. |
| **Refunds paid** | By the date the gateway or staff completed them, whatever period the order is from. |
| **Waiting for settlement** | All captured payments that are in no imported settlement yet, today. |
| **Confirmed orders** | Paid online, or COD orders placed. Unpaid and expired checkouts are excluded. |
| **Average order value** | Order totals (goods after discounts + delivery + COD fee) ÷ confirmed orders. |
| **Pieces sold (net)** | Pieces ordered − cancelled − undelivered − returned. |
| **Different buyers** | Different email addresses on confirmed orders. Guests are counted by the email they typed. |
| **Repeat buyers** | Buyers of this period with two or more confirmed orders up to its end. |
| **Cancellation rate** | Cancelled ÷ confirmed orders of the period. |
| **Delivery rate** | Delivered ÷ finished parcels (delivered or returned to us) of the period’s orders. Parcels still moving are left out. |
| **RTO rate** | Returned to origin ÷ finished parcels. |
| **Return rate** | Delivered orders with an inspected return ÷ delivered orders of the period. |
| **Margin on known costs** | Net sales without GST − cost, only for lines that had a cost price when sold. Shown with its coverage. |

## Rules that apply to all of them

- **Dates:** stored in UTC. Days start and end at midnight, Indian time.
- **When a sale counts:** an online order on the day of its first captured payment; a cash-on-delivery order on the day it was placed.
- **Left out:** unpaid and expired checkouts, and ₹0 replacement orders sent as an exchange.
- **Refund timing:** “Refunds paid” uses the date the refund completed. “Net merchandise sales” takes cancelled and returned pieces out of the period of the *original* order, so an old period can go down later.
- **Rounding:** all money is whole paise. GST is rounded per order line, never on the total. A part of a line (one piece out of three) is rounded down and the last piece takes the rest, so the parts always add up.
- **Rates** show the two numbers they come from. When the lower number is 0 the rate shows “—”, not 0%.
- **Four different amounts, never mixed:** booked (order total), paid (captured), delivered (value of delivered pieces), settled (received in the bank).
- **Not available:** visitor numbers and conversion rate. The shop has no visitor tracking, so these are not shown.
