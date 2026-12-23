# Role matrix

> Made by `php tools/build-docs.php` from the code. Do not edit by hand.

Checked on the server for every admin page, action and download. Test 16a opens every screen with every role and compares the answer with this table.

| Permission | Owner | Manager | Catalog | Fulfilment | Support | Finance |
|---|:-:|:-:|:-:|:-:|:-:|:-:|
| `dashboard.view` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `queue.work` | ✓ | ✓ |  | ✓ | ✓ |  |
| `products.view` | ✓ | ✓ | ✓ | ✓ | ✓ |  |
| `products.edit` | ✓ | ✓ | ✓ |  |  |  |
| `products.publish` | ✓ | ✓ |  |  |  |  |
| `inventory.view` | ✓ | ✓ | ✓ | ✓ |  | ✓ |
| `inventory.adjust` | ✓ | ✓ |  | ✓ |  |  |
| `orders.view` | ✓ | ✓ |  | ✓ | ✓ | ✓ |
| `orders.transition` | ✓ | ✓ |  | ✓ |  |  |
| `orders.note` | ✓ | ✓ |  | ✓ | ✓ |  |
| `payments.view` | ✓ | ✓ |  |  |  | ✓ |
| `payments.refund` | ✓ |  |  |  |  | ✓ |
| `payments.reconcile` | ✓ |  |  |  |  | ✓ |
| `shipping.view` | ✓ | ✓ |  | ✓ |  |  |
| `shipping.manage` | ✓ | ✓ |  | ✓ |  |  |
| `returns.view` | ✓ | ✓ |  | ✓ | ✓ |  |
| `returns.manage` | ✓ | ✓ |  | ✓ |  |  |
| `customers.view` | ✓ | ✓ |  |  | ✓ |  |
| `customers.reveal` | ✓ | ✓ |  |  | ✓ |  |
| `leads.manage` | ✓ | ✓ |  |  | ✓ |  |
| `content.edit` | ✓ | ✓ | ✓ |  |  |  |
| `cms.publish` | ✓ | ✓ |  |  |  |  |
| `coupons.edit` | ✓ | ✓ |  |  |  |  |
| `campaigns.manage` | ✓ | ✓ |  |  |  |  |
| `reviews.view` | ✓ | ✓ | ✓ |  | ✓ |  |
| `reviews.moderate` | ✓ | ✓ |  |  | ✓ |  |
| `shipping.rules` | ✓ | ✓ |  |  |  |  |
| `orders.cancel` | ✓ | ✓ |  |  |  |  |
| `finance.view` | ✓ | ✓ |  |  |  | ✓ |
| `customers.export` | ✓ | ✓ |  |  |  |  |
| `customers.erase` | ✓ |  |  |  |  |  |
| `storage.manage` | ✓ | ✓ |  |  |  |  |
| `reports.view` | ✓ | ✓ |  |  |  | ✓ |
| `reports.export` | ✓ |  |  |  |  | ✓ |
| `settings.edit` | ✓ |  |  |  |  |  |
| `staff.manage` | ✓ |  |  |  |  |  |
| `system.view` | ✓ | ✓ |  |  |  |  |
| `audit.view` | ✓ |  |  |  |  |  |

## Extra checks on top of the role

- **Password again:** downloads with full personal details, and removing a person's details.
- **Written reason:** showing contact details, refunds, cancellations, stock corrections, downloads with personal details.
- **Two-step sign-in:** required for every staff account.
- The last active owner can't be removed or downgraded.

## Downloads

| File | Permission to see | Personal columns |
|---|---|---|
| Orders | `finance.view` | name, email, phone |
| Purchase lines | `finance.view` | none |
| Product totals | `reports.view` | none |
| Stock | `inventory.view` | none |
| Stock movements | `inventory.view` | none |
| Payments and refunds | `finance.view` | none |
| Shipments | `shipping.view` | none |
| Customer summary | `customers.view` | name, email, phone |
| Marketing consent | `customers.view` | address |
| Enquiries | `leads.manage` | name, phone, email |
| Finance exceptions | `finance.view` | none |

Stock, Stock movements and Shipments need only that permission. Every other file also needs `reports.export` or `customers.export`.

Personal columns are masked unless the person also has `customers.export`, enters their password and gives a reason.
