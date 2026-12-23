# State diagrams

Only the moves shown here can happen. Each one is checked in code (`Orders::TRANSITIONS`, `Returns`, `Shipping::apply`) and recorded on the order timeline.

## Order

```mermaid
stateDiagram-v2
  [*] --> pending_payment: online checkout (stock held 15 min)
  [*] --> confirmed: cash on delivery (stock taken; staff call before booking)
  pending_payment --> paid: gateway capture (system only)
  pending_payment --> expired: hold ran out
  pending_payment --> cancelled: customer / staff
  expired --> paid: late capture (stock re-checked; if sold → "paid but out of stock" queue)
  paid --> packing: courier booked / staff
  confirmed --> packing
  paid --> cancelled: staff, only after full refund
  confirmed --> cancelled
  packing --> shipped: courier pickup scan
  packing --> cancelled: staff
  shipped --> delivered
  shipped --> rto: returned to origin
  delivered --> closed
  rto --> closed
  rto --> delivered: staff, when the courier marked it wrongly
```

Staff can never move an order to **paid**. That status only comes from a verified gateway signature or webhook.

## Payment status (on the order)

```mermaid
stateDiagram-v2
  [*] --> unpaid
  unpaid --> paid: capture matches order amount
  unpaid --> unpaid: amount mismatch → Mismatches queue
  paid --> partially_refunded
  partially_refunded --> refunded
  paid --> refunded
  [*] --> cod_pending: cash on delivery
  cod_pending --> cod_collected: delivered
  cod_pending --> void: cancelled or refused
  cod_collected --> partially_refunded: repaid by bank or UPI
```

## Shipment

```mermaid
stateDiagram-v2
  [*] --> pending
  pending --> booked: courier order created
  pending --> failed: booking error (job retries; staff can re-book)
  failed --> booked
  booked --> awb_assigned
  awb_assigned --> pickup_scheduled
  pickup_scheduled --> in_transit
  in_transit --> out_for_delivery
  out_for_delivery --> delivered
  out_for_delivery --> ndr: delivery failed
  ndr --> out_for_delivery: re-attempt
  ndr --> rto_initiated: return to us
  rto_initiated --> rto_delivered
```

## Return

```mermaid
stateDiagram-v2
  [*] --> requested: customer, within the return window
  requested --> approved: reverse pickup booked
  requested --> rejected: reason sent to customer
  approved --> pickup_scheduled
  pickup_scheduled --> received
  approved --> received
  received --> inspected: each item restocked or marked damaged
  inspected --> refunded: refund issued (online orders)
  inspected --> closed: COD paid by bank transfer, note added
  refunded --> closed
```

## Product

```mermaid
stateDiagram-v2
  [*] --> draft
  draft --> scheduled: date chosen
  scheduled --> published: at that time (cron)
  draft --> published
  published --> draft
  published --> archived
  archived --> draft
```

A published product is **enquiry only** until *Sell online* is pressed. That needs a price, a confirmed GST rate, weight, size and a photo.

## Money received by cash on delivery

`to collect → collected by the courier → in the bank`, or `disputed` when the amount differs. It is kept apart from the order status.

## Marketing permission

`pending (link sent) → active (confirmed) → withdrawn`. Only *active* gets offers. Withdrawing also removes mails that are waiting.

## Campaign

`draft → scheduled → sending ⇄ paused → sent`, or `cancelled`.
