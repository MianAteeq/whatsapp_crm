# THROBTECH E-commerce Integration Add-on (Salla) — Deployment & Operations Guide

## 1. Environment Variables
Add the following variables to `.env` in `zappify-backend`:
```env
SALLA_CLIENT_ID=your_salla_client_id
SALLA_CLIENT_SECRET=your_salla_client_secret
SALLA_REDIRECT_URI=https://crm.throbtech.com/api/v1/ecommerce/oauth/salla/callback
SALLA_WEBHOOK_SECRET=your_salla_webhook_secret
SALLA_ACCOUNTS_URL=https://accounts.salla.sa
SALLA_API_BASE_URL=https://api.salla.dev/admin/v2
SALLA_OAUTH_SCOPES=offline_access
FRONTEND_URL=https://crm.throbtech.com
```

## 2. Database Migrations
Run the e-commerce schema migration:
```bash
php artisan migrate
```
This creates: `ecommerce_integrations`, `ecommerce_customers`, `ecommerce_orders`, `ecommerce_order_items`, `ecommerce_payments`, `ecommerce_abandoned_carts`, `ecommerce_cart_items`, `ecommerce_webhook_logs`, `ecommerce_sync_logs`, and `tenant_addon_subscriptions`.

## 3. Salla Partners App Setup
1. Create an application in the Salla Partners Portal and copy `Client ID` and `Client Secret`.
2. Set the OAuth Redirect URI to `https://crm.throbtech.com/api/v1/ecommerce/oauth/salla/callback`.
3. Enable `offline_access` (and required merchant read/webhook scopes: customers, orders, transactions, carts, webhooks).
4. Configure Webhook Endpoint: `POST https://crm.throbtech.com/api/webhooks/ecommerce/salla` and copy the Webhook Secret into `SALLA_WEBHOOK_SECRET`.

## 4. Queues & Scheduler
- Run a persistent queue worker so initial syncs, webhook processing, and abandoned-cart WhatsApp recovery jobs execute asynchronously:
  ```bash
  php artisan queue:work --tries=3 --backoff=30
  ```
- Ensure Laravel Scheduler cron is running (`* * * * * php artisan schedule:run`). `ecommerce:sync-incremental` runs every 15 minutes with `withoutOverlapping()`.

## 5. Subscription & Add-on Gating
- Tenants activate the **E-commerce Integration** add-on via **Integrations → E-commerce → Settings** (or superadmins configure `status`, `store_limit`, `price`, and `billing_cycle` via `/admin/ecommerce`).
- Store connection limits are enforced server-side in `AddonEntitlementService`.
