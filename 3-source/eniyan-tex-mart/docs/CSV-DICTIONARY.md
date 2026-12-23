# CSV dictionary

> Made by `php tools/build-docs.php` from the code. Do not edit by hand.

Downloads are under **Reports & downloads → Downloads**. All sample rows below are invented.

## Format

- UTF-8 with a byte-order mark, so Excel shows Tamil and ₹ correctly. Comma separated; purchase lines are also available as tab-separated plain text.
- Money is in rupees with two decimals. Times are Indian time, `YYYY-MM-DD HH:MM`. An empty cell means *not known* or *not yet*, never zero.
- Phone numbers, PIN codes, barcodes and tracking numbers are text. In Excel use **Data → From Text/CSV** and choose *Text* for these columns to keep leading zeros.
- A cell that a spreadsheet could run as a formula starts with an apostrophe.
- A link works once, only for the person who made it, for 15 minutes. The file is then deleted.
- **To add up money, use one file:** order-level amounts (delivery, COD fee, totals) are only in *Orders*. *Purchase lines* has one row per product line, so an order can appear on several rows.

## Orders

| Column | Meaning | Personal |
|---|---|:-:|
| `order` | Order number |  |
| `placed_ist` | When it was placed, Indian time |  |
| `confirmed_ist` | First payment, or COD order placed |  |
| `customer_ref` | Stable customer reference |  |
| `name` | Name on the order | yes |
| `email` | Email | yes |
| `phone` | Mobile number (text) | yes |
| `city` | Delivery town |  |
| `state` | Delivery state |  |
| `pin` | PIN code (text) |  |
| `method` | prepaid or cod |  |
| `status` | Order status |  |
| `payment_status` | Payment status |  |
| `items` | Goods after offers |  |
| `coupon_discount` | Coupon reduction |  |
| `delivery` | Delivery charged |  |
| `cod_fee` | COD fee charged |  |
| `gst_included` | GST inside the total |  |
| `total` | Order total |  |
| `refunded` | Refunds completed |  |
| `freight_estimate` | Freight quoted at checkout |  |
| `shop_paid_delivery` | Part of the freight the shop planned to pay |  |
| `freight_billed` | Freight billed by couriers; empty = no bill yet |  |
| `invoice` | Invoice number |  |

```csv
order,placed_ist,confirmed_ist,customer_ref,name,email,phone,city,state,pin,method,status,payment_status,items,coupon_discount,delivery,cod_fee,gst_included,total,refunded,freight_estimate,shop_paid_delivery,freight_billed,invoice
900001,2026-01-05 11:20,2026-01-05 11:24,C900001,Sample Person,sample@example.com,9000000001,Sampletown,Tamil Nadu,600001,prepaid,delivered,paid,1000.00,50.00,75.00,0.00,45.24,1025.00,0.00,120.00,45.00,,SAMPLE/0001
```

## Purchase lines

| Column | Meaning | Personal |
|---|---|:-:|
| `customer_ref` | Stable customer reference |  |
| `order` | Order number |  |
| `date_ist` | Confirmation date, Indian time |  |
| `sku` | SKU |  |
| `product` | Product name when sold |  |
| `variant` | Size / colour |  |
| `qty_ordered` | Pieces ordered |  |
| `qty_cancelled` | Pieces cancelled or returned to us undelivered |  |
| `qty_delivered` | Pieces delivered |  |
| `qty_returned` | Pieces returned and inspected |  |
| `unit_price` | Price of one piece after offers, before coupon |  |
| `coupon_discount` | Coupon share of this line |  |
| `gst_included` | GST inside the line total |  |
| `line_total` | Paid or due for the line |  |
| `refund` | Value of returned pieces already refunded |  |
| `net` | Line total − cancelled − returned pieces |  |
| `status` | Order status |  |

```csv
customer_ref,order,date_ist,sku,product,variant,qty_ordered,qty_cancelled,qty_delivered,qty_returned,unit_price,coupon_discount,gst_included,line_total,refund,net,status
C900001,900001,2026-01-05 11:24,SAMPLE-1,Sample saree,M / Blue,2,0,2,0,500.00,50.00,45.24,950.00,0.00,950.00,delivered
```

## Product totals

| Column | Meaning | Personal |
|---|---|:-:|
| `code` | Product code |  |
| `product` | Name |  |
| `category` | Category |  |
| `state` | draft, enquiry, scheduled, published or archived |  |
| `units_ordered` | Pieces ordered, all time |  |
| `units_cancelled` | Pieces cancelled |  |
| `units_delivered` | Pieces delivered |  |
| `units_returned` | Pieces returned |  |
| `units_net` | Ordered − cancelled − returned |  |
| `buyers` | Different buyers |  |
| `discounts` | Offers + coupons |  |
| `realized` | Net value of delivered pieces, GST included |  |
| `last_sale_ist` | Last confirmed order |  |

```csv
code,product,category,state,units_ordered,units_cancelled,units_delivered,units_returned,units_net,buyers,discounts,realized,last_sale_ist
SAMPLE,Sample saree,Sample category,published,2,0,2,0,2,1,50.00,950.00,2026-01-05 11:24
```

## Stock

| Column | Meaning | Personal |
|---|---|:-:|
| `sku` | SKU |  |
| `barcode` | Internal barcode (text) |  |
| `product` | Product |  |
| `variant` | Size / colour |  |
| `on_hand` | On the shelf |  |
| `reserved` | Held for unpaid checkouts |  |
| `available` | On hand − reserved |  |
| `incoming` | Ordered from suppliers |  |
| `low_at` | Low-stock warning at |  |
| `sold` | Pieces sold |  |
| `returned` | Pieces that came back |  |
| `damaged` | Damaged |  |
| `price` | Regular price |  |

```csv
sku,barcode,product,variant,on_hand,reserved,available,incoming,low_at,sold,returned,damaged,price
SAMPLE-1,SAMPLE000001,Sample saree,M / Blue,8,1,7,0,2,2,0,0,500.00
```

## Stock movements

| Column | Meaning | Personal |
|---|---|:-:|
| `when_ist` | Indian time |  |
| `sku` | SKU |  |
| `kind` | Type of movement |  |
| `shelf_change` | Change on the shelf |  |
| `held_change` | Change in holds |  |
| `shelf_after` | On the shelf afterwards |  |
| `reason` | Reason |  |
| `reference` | Order, return or staff |  |
| `by` | Staff name or system |  |

```csv
when_ist,sku,kind,shelf_change,held_change,shelf_after,reason,reference,by
2026-01-05 11:24,SAMPLE-1,sale,-2,-2,8,,SAMPLE-REF,system
```

## Payments and refunds

| Column | Meaning | Personal |
|---|---|:-:|
| `type` | payment, refund, cod_collected |  |
| `when_ist` | Indian time |  |
| `order` | Order number |  |
| `amount` | Amount; refunds are negative |  |
| `status` | Status |  |
| `channel` | Gateway, bank, UPI, cash or courier |  |
| `reference` | Gateway or bank reference |  |
| `fee` | Gateway fee, when settled |  |
| `fee_gst` | GST on the fee |  |
| `settlement` | Settlement id |  |
| `bank_reference` | UTR |  |

```csv
type,when_ist,order,amount,status,channel,reference,fee,fee_gst,settlement,bank_reference
payment,2026-01-05 11:24,900001,1025.00,captured,upi,pay_SAMPLE,,,,
```

## Shipments

| Column | Meaning | Personal |
|---|---|:-:|
| `order` | Order number |  |
| `parcel` | Parcel number |  |
| `kind` | forward or reverse |  |
| `status` | Status |  |
| `courier` | Courier |  |
| `awb` | Tracking number (text) |  |
| `pin` | Destination PIN (text) |  |
| `planned_g` | Weight agreed at checkout |  |
| `measured_g` | Weight measured when packed |  |
| `billed_g` | Weight billed |  |
| `size_mm` | Outer size |  |
| `freight_estimate` | Quoted freight |  |
| `freight_booked` | Price when the AWB was made |  |
| `freight_billed` | Billed freight |  |
| `cod_amount` | Amount to collect |  |
| `cod_remitted` | Amount received |  |
| `cod_utr` | Bank reference |  |
| `delivered_ist` | Delivery time |  |

```csv
order,parcel,kind,status,courier,awb,pin,planned_g,measured_g,billed_g,size_mm,freight_estimate,freight_booked,freight_billed,cod_amount,cod_remitted,cod_utr,delivered_ist
900001,1,forward,delivered,Sample Courier,00012345678,600001,1000,1010,,300x200x100,120.00,120.00,,0.00,,,2026-01-08 16:05
```

## Customer summary

| Column | Meaning | Personal |
|---|---|:-:|
| `customer_ref` | Stable customer reference |  |
| `type` | account or guest |  |
| `email_checked` | yes when the mailbox was confirmed |  |
| `name` | Name | yes |
| `email` | Email | yes |
| `phone` | Mobile (text, not verified) | yes |
| `first_order_ist` | First confirmed order |  |
| `last_order_ist` | Last confirmed order |  |
| `orders` | Confirmed orders |  |
| `spend_net` | Net merchandise value |  |
| `favourite` | Product bought most (pieces) |  |
| `returns` | Return requests |  |
| `offers` | Marketing permission by email |  |

```csv
customer_ref,type,email_checked,name,email,phone,first_order_ist,last_order_ist,orders,spend_net,favourite,returns,offers
C900001,guest,yes,Sample Person,sample@example.com,9000000001,2026-01-05 11:24,2026-01-05 11:24,1,950.00,Sample saree (2),0,active
```

## Marketing consent

| Column | Meaning | Personal |
|---|---|:-:|
| `channel` | email or whatsapp |  |
| `address` | Address | yes |
| `status` | pending, active or withdrawn |  |
| `source` | Where it was given |  |
| `asked_ist` | First asked |  |
| `confirmed_ist` | Confirmed |  |
| `withdrawn_ist` | Withdrawn |  |

```csv
channel,address,status,source,asked_ist,confirmed_ist,withdrawn_ist
email,sample@example.com,active,checkout,2026-01-05 11:24,2026-01-05 11:24,
```

## Enquiries

| Column | Meaning | Personal |
|---|---|:-:|
| `reference` | Reference |  |
| `received_ist` | Received |  |
| `type` | Type |  |
| `name` | Name | yes |
| `phone` | Mobile (text) | yes |
| `email` | Email | yes |
| `subject` | Subject |  |
| `category` | Category |  |
| `quantity` | Quantity |  |
| `status` | Status |  |
| `priority` | Priority |  |
| `owner` | Assigned to |  |

```csv
reference,received_ist,type,name,phone,email,subject,category,quantity,status,priority,owner
E900001,2026-01-05 10:00,service,Sample Person,9000000001,sample@example.com,Sample question,Sample category,10,open,normal,Sample Staff
```

## Finance exceptions

| Column | Meaning | Personal |
|---|---|:-:|
| `found_ist` | Found |  |
| `kind` | What does not match |  |
| `reference` | Payment, AWB or parcel |  |
| `expected` | Expected |  |
| `actual` | Actual |  |
| `difference` | Actual − expected |  |
| `detail` | Detail |  |
| `status` | open or resolved |  |
| `resolution` | How it was settled |  |

```csv
found_ist,kind,reference,expected,actual,difference,detail,status,resolution
2026-01-06 00:05,amount,SAMPLE-REF,1025.00,1024.00,-1.00,Sample difference,open,
```

## Files you can upload

| Upload | Where | Columns |
|---|---|---|
| Products and stock | Products → Import from CSV | Any order: you match the columns on screen. **Download all products in this format** gives a ready example. |
| Settlements | Finance → Settlements | `settlement_id, payment_id, amount, fee, tax, utr, settled_at` |
| COD remittance | Finance → Cash on delivery | `awb, amount, utr, date` |
| Courier bill | Packing & shipping → Freight costs | `awb, amount` |

Uploading the same settlement or remittance file twice changes nothing.
