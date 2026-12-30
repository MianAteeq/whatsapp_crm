# THROBTECH E-commerce Add-on — Shopify Deployment Guide

## 1. Environment Variables (`.env`)

Add the following variables to your Laravel `.env`:

```env
# Shopify E-commerce Integration
SHOPIFY_CLIENT_ID=your_shopify_client_id
SHOPIFY_CLIENT_SECRET=your_shopify_client_secret
SHOPIFY_REDIRECT_URI=https://crm.throbtech.com/api/v1/ecommerce/oauth/shopify/callback
SHOPIFY_WEBHOOK_SECRET=your_shopify_client_secret
SHOPIFY_API_VERSION=2025-01
```

---

## 2. Shopify Dev Dashboard Setup

1. Create a **Public App** in the **Shopify Dev Dashboard** (`https://dev.shopify.com`).
2. Configure **App URLs**:
   - **App URL:** `https://crm.throbtech.com/integrations/ecommerce/stores`
   - **Allowed redirection URL(s):** `https://crm.throbtech.com/api/v1/ecommerce/oauth/shopify/callback`
3. Copy **Client ID** and **Client Secret** into `SHOPIFY_CLIENT_ID`, `SHOPIFY_CLIENT_SECRET`, and `SHOPIFY_WEBHOOK_SECRET`.
4. **Access Scopes:**
   - Core: `read_customers,read_orders,read_products,read_fulfillments,read_inventory`
   - Abandoned Checkouts: `read_orders` + merchant `manage_abandoned_checkouts` permission + **Protected Customer Data** approval in Shopify Dev Dashboard.
5. **Compliance Webhooks (GDPR):**
   Configure `customers/data_request`, `customers/redact`, and `shop/redact` to point to:
   `https://crm.throbtech.com/api/v1/ecommerce/webhooks/shopify`

---

## 3. GraphQL Admin API & Webhooks

- Endpoint: `https://{shop}.myshopify.com/admin/api/{SHOPIFY_API_VERSION}/graphql.json` (`X-Shopify-Access-Token`).
- Webhook receiver: `POST https://crm.throbtech.com/api/v1/ecommerce/webhooks/shopify` (verified via `X-Shopify-Hmac-SHA256` using raw body + `SHOPIFY_WEBHOOK_SECRET`).
- Subscriptions are registered via GraphQL `webhookSubscriptionCreate` during OAuth callback.

---

## 4. Database Migration & Build

```bash
php artisan migrate
php artisan config:clear
php artisan route:clear
```

Rebuild the React frontend (`crm`):

```bash
npm.cmd run build
```
