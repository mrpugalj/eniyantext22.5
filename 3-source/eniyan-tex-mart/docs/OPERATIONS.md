# Operations runbook

## Scheduled work

One cron entry, every minute: `php app/cli.php cron`. A run that finds the previous one still working stops at once.

| Task | Every | What it does |
|---|---|---|
| `holds.expire` | 1 min | Ends unpaid orders whose hold ran out and gives the stock back. Asks the gateway first whether money arrived. |
| `products.publish` | 1 min | Publishes scheduled products, pages and posts. |
| `campaigns.send` | 1 min | Sends approved campaigns, at most the number per minute set in Settings. |
| `alerts.check` | 5 min | Raises and clears alerts. |
| `payments.sweep` | 10 min | Looks up unfinished payments whose webhook may be lost. |
| `tracking.refresh` | 30 min | Asks the courier about moving parcels. |
| `exports.cleanup` | 1 h | Deletes used and expired downloads. |
| `data.cleanup` | 6 h | Deletes old temporary data, see [Retention](#retention). |
| `reconcile.daily` | 24 h | Compares payments, refunds and settlements with orders. |
| `backup.run` | 24 h | Writes an encrypted backup. |

Then the same run does waiting tasks (invoices, emails, bookings) for up to 50 seconds. A failed task is tried again with growing pauses; after 5 tries it appears in the work queue.

**If cron stops:** nothing is lost. Tasks wait and run once when it comes back (tested). Until then: no emails, no bookings, holds stay longer.

## Alerts

Sent to `ALERT_EMAIL`, at most once an hour each, and shown at the top of the admin.

| Alert | Meaning | First step |
|---|---|---|
| `worker_stale` | Cron has not run for 10 minutes | Check hPanel → Cron Jobs, then `storage/logs/cron.log` |
| `queue_delay` | A task waited more than 15 minutes | System health page → failed tasks |
| `job_dead` | A task failed 5 times | Work queue → read the reason → Retry |
| `paid_unbooked` | A paid order has no tracking number after 24 h | Packing & shipping → *To pack or book* |
| `expired_holds` | Holds are not released | Same as `worker_stale` |
| `webhook_failures` | A provider message was not processed | Finance → Gateway events |
| `payment_mismatch_open` | Money and orders differ | Finance → Mismatches |
| `backup_stale` | No backup for 26 hours | Check `BACKUP_KEY` and disk space |
| `errors_elevated` | More than 20 errors in an hour | `storage/logs/php-error.log` |
| `task_…` | A scheduled task failed | Read the message on the System health page |
| `checkout_disabled` | The stop switch is on | Turn it off when the problem is solved |

**Outside monitoring (you must set this up):** alerts can't be sent when the whole server is down. Let a free uptime service open `https://your-domain.com/healthz` every 5 minutes and warn you when it doesn't contain `"ok":true`.

## Backups

- Every night: `storage/backups/eniyan-<date>.sql.gz.enc`, the whole database, encrypted with `BACKUP_KEY`. The last 14 stay on the server.
- **Not inside:** product photos (`public_html/assets/img/uploads` and `public_html/assets/img/opt/uploads`) and return photos (`storage/`). Copy those folders too.
- **Off-site copy (required, not automatic).** The server holds no password for another storage service, so pull the files from your own computer. Weekly at least, daily once orders come in:

  ```bash
  rsync -av -e "ssh -p <port>" <user>@<server>:domains/your-domain.com/storage/backups/ ./eniyan-backups/
  rsync -av -e "ssh -p <port>" <user>@<server>:domains/your-domain.com/public_html/assets/img/uploads/ ./eniyan-photos/
  rsync -av -e "ssh -p <port>" <user>@<server>:domains/your-domain.com/public_html/assets/img/opt/uploads/ ./eniyan-photos-small/
  rsync -av -e "ssh -p <port>" <user>@<server>:domains/your-domain.com/storage/private/ ./eniyan-private/
  ```

  Without SSH: download these folders in File Manager.

### Who keeps the keys

| Key | Where | Who |
|---|---|---|
| `BACKUP_KEY` | Password manager **and** a printed copy in a safe place. Never next to the backups. | Owner + one trusted person |
| `APP_KEY`, database password | Password manager | Owner, developer |
| Razorpay and Shiprocket secrets | Only in `.env` and the provider's website | Owner |

If you change `BACKUP_KEY`, keep the old one until the last backup made with it is deleted.

### Restore

1. Turn on *Stop new checkouts now* and pause cron.
2. Run:

   ```bash
   php app/cli.php backup                                   # safety copy of today
   php app/cli.php restore storage/backups/<file> --force
   php app/cli.php migrate                                  # if the backup is from an older version
   php app/cli.php figures
   php app/cli.php reconcile                                # finds payments made after the backup
   ```
3. Finance → Mismatches: settle each line. Then turn cron and checkout on.

Without `--force` the restore refuses to overwrite data. **Rehearse it every three months** on the [staging copy](DEPLOY.md#staging-copy) and write down the date and how long it took.

## Retention

| Data | Kept | Setting |
|---|---|---|
| Orders, invoices, credit notes, payments, refunds, stock history, audit log | Always. How long the law requires: ask your accountant. | none |
| Abandoned bags | 60 days | `keep_carts_days` |
| Content of provider messages (id, time and result stay) | 180 days | `keep_events_days` |
| Log files | 30 days | `keep_logs_days` |
| Sign-in attempts | 2 days | fixed |
| Password reset links | 7 days after expiry | fixed |
| Downloads | Until used, at most 15 minutes | fixed |
| Backups on the server | 14 files | fixed |

**A person asks for deletion:** Customers → the person → *Remove personal details* (owner). Name, email, phone and address go. Order numbers, amounts and invoices stay for the accounts. Their details are still in older backups until those are deleted.

## What to do when…

| Situation | Do this |
|---|---|
| Payments fail or look wrong | *Stop new checkouts now*. WhatsApp ordering keeps working. Look at Finance → Gateway events and Mismatches. Money already paid is still recorded. |
| Customer says “I paid” but the order is unpaid | Finance → search the payment ID → *Ask gateway*. Never mark it paid by hand; there is no such button on purpose. |
| Payment arrived after the last piece was sold | Work queue. Get the piece, or *Cancel & refund*. |
| Courier service is down | Bookings are tried again alone. New customers see “try again”, not a false promise. For a long outage: enter another courier and its tracking number by hand. |
| Booking result is unknown (timeout) | Wait for the automatic check, or look in the Shiprocket panel **before** booking again. See issue 6 in [ISSUES.md](ISSUES.md). |
| Cash on delivery arrived short | Finance → *Cash on delivery* → *Amount disputed*. Send the courier the AWB and bank reference. |
| Courier billed more than booked | Packing & shipping → *Freight costs*. Dispute it with the packed weight. The customer is never charged. |
| Emails don't arrive | System health page → mail failures. Check SPF, DKIM and the mailbox password in hPanel. |
| Disk nearly full | Settings & system → *Space* and Content studio → *Photos* → unused photos. Each is checked for use before deletion. |
| A staff phone or laptop is lost | Settings → Staff & roles → *Sign out everywhere* and *Reset two-step*. |
| The owner lost the two-step phone and the recovery codes | SSH: `php app/cli.php reset-staff-mfa <email>` |
| A secret leaked | Make a new one at the provider, put it in `.env`, delete the old one. |
| A visitor sends an error code | Search it in `storage/logs/php-error.log`. |
