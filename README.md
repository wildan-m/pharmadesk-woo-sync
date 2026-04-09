# PharmaDesk WooCommerce Sync

A custom WooCommerce plugin that keeps a pharmacy WooCommerce storefront in sync with the PharmaDesk wholesale distribution REST API. Stock flows one way (distributor to WooCommerce) and orders flow the other way (WooCommerce to distributor) with a visual status indicator on each order.

## What it does

- **Scheduled stock sync.** WP-Cron pulls the delta of stock changes from PharmaDesk on a configurable schedule (every 15 minutes, hourly, daily, or weekly) and updates WooCommerce quantities for simple products and variations.
- **Product matching.** Rows are matched first by NDC code (the pharmacy wholesaler's primary identifier), then by SKU, then by product name as a last resort. Unmatched rows are written to the log table with enough context for a human to resolve them.
- **Order push.** When a customer checks out, the order is queued into Action Scheduler and pushed to PharmaDesk in the background. Retries use exponential backoff capped at three attempts.
- **Admin indicator.** The WooCommerce order list gets a PharmaDesk column showing a green/red/grey dot with the last attempt timestamp and a manual resend button for failed pushes.
- **Dashboard.** Aggregate counts for the last day, week, and month, a last-sync timestamp, and a one-click "Run stock sync now" action.
- **Logs.** Every batch, push, and API error is written to a custom table so operators can diagnose issues without turning on WordPress debug logging.

## Architecture

| File | Responsibility |
|---|---|
| `pharmadesk-woo-sync.php` | Bootstrap, plugin metadata, activation hook. |
| `includes/class-pdws-installer.php` | Creates the `pdws_ndc_map` and `pdws_sync_log` tables and default options. |
| `includes/class-pdws-api-client.php` | HTTP client for PharmaDesk with cursor pagination, auth, and error normalization. |
| `includes/class-pdws-stock-sync.php` | Stock delta fetch, product resolution, and WooCommerce stock update. |
| `includes/class-pdws-order-sync.php` | Order payload build, Action Scheduler queueing, retry logic. |
| `includes/class-pdws-cron.php` | WP-Cron registration and reschedule on settings change. |
| `includes/class-pdws-admin.php` | Settings page, dashboard, logs viewer, order column, AJAX handlers. |
| `includes/class-pdws-plugin.php` | Composition root that wires the services together. |

## Database tables

```
wp_pdws_ndc_map   -> product_id, variation_id, ndc_code, lot_number, expiry_date, last_synced_at, match_strategy
wp_pdws_sync_log  -> event_type, reference_id, status, message, created_at
```

## Performance notes

Pharmacy wholesalers tend to have very large catalogs, so the stock sync is built around three guard rails:

1. **Cursor pagination with a max_pages cap** so a single cron tick cannot walk the entire catalog and pin the PHP worker.
2. **Incremental fetch via `updated_since`** so each batch only asks for what has changed.
3. **Per-batch logging** so the logs table does not grow by the number of individual SKUs.

Orders use Action Scheduler when available so the checkout thank-you page is never blocked on a slow distributor API.

## Settings

Settings live under **PharmaDesk Sync > Settings** in wp-admin:

- API base URL
- API key (stored via `register_setting` with sanitization)
- Sync frequency (15 minutes, hourly, daily, weekly)
- Batch size (50 to 5000)

## Requirements

- WordPress 6.2+
- PHP 7.4+
- WooCommerce 7.0+

## Install

1. Drop the plugin folder into `wp-content/plugins/` and activate.
2. Visit **PharmaDesk Sync > Settings** and enter your API base URL and key.
3. Click **Test API connection** on the dashboard.
4. Hit **Run stock sync now** to pull an initial batch, then let WP-Cron take over.
