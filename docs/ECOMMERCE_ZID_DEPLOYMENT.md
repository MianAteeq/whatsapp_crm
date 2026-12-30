# THROBTECH E-commerce Add-on — Zid Deployment Guide

## 1. Environment Variables (`.env`)

Add the following variables to the Laravel backend `.env` file:

```env
# Zid E-commerce Integration
ZID_API_BASE_URL=https://api.zid.sa
ZID_OAUTH_URL=https://oauth.zid.sa
ZID_CLIENT_ID=your_zid_client_id
ZID_CLIENT_SECRET=your_zid_client_secret
ZID_REDIRECT_URI=https://crm.throbtech.com/api/v1/ecommerce/oauth/zid/callback
```

> **CRITICAL:** Zid requires `ZID_REDIRECT_URI` to match the Redirect URL registered in the Zid Partner Dashboard **character-for-character**, including `https://` and whether a trailing slash is present.

---

## 2. Zid Partner Dashboard Setup

1. Log in to the **Zid Partners Dashboard** (`https://partners.zid.sa`) and go to **Apps → All Apps → Create application**.
2. Set the **Redirect URL** to match `ZID_REDIRECT_URI` exactly:
   `https://crm.throbtech.com/api/v1/ecommerce/oauth/zid/callback`
3. Copy the **Client ID** and **Client Secret** into `ZID_CLIENT_ID` and `ZID_CLIENT_SECRET`.
4. Ensure required scopes are enabled for:
   - Store profile (`account/profile`)
   - Customers (`read_customers`)
   - Orders (`read_orders`)
   - Abandoned Carts (`read_abandoned_carts`)
   - Webhooks (`webhooks`)

---

## 3. Dual-Token Authentication Model

Zid's OAuth token endpoint (`POST https://oauth.zid.sa/oauth/token`) returns **two distinct tokens**:

1. `authorization` — sent as `Authorization: Bearer <authorization_token>`
2. `access_token` — sent as `X-Manager-Token: <access_token>`

THROBTECH stores both tokens encrypted at rest in `ecommerce_integrations` (`authorization_token` and `access_token`) along with `refresh_token`, `token_expires_at`, and the numeric `store_id` retrieved from `GET /v1/managers/account/profile`.

All Manager API requests to `https://api.zid.sa` automatically include:
- `Accept: application/json`
- `Accept-Language: en` (or `ar`)
- `Authorization: Bearer <authorization_token>`
- `X-Manager-Token: <access_token>`
- `Store-Id: <numeric_store_id>`
- `Role: Manager`

Per-store rate limiting is enforced at **60 requests per minute per store** (`zid_api_store:{store_id}`).

---

## 4. Webhook Configuration & Basic Auth

Zid delivers webhooks over HTTPS using **HTTP Basic Authentication** (`Authorization: Basic base64(username:password)`).

- Webhook endpoint: `POST https://crm.throbtech.com/api/v1/ecommerce/webhooks/zid` (alias: `POST /api/webhooks/ecommerce/zid`).
- On OAuth callback (or manual registration from **Connected Stores** / **Settings**), THROBTECH generates unique per-store `webhook_username` and encrypted `webhook_password` credentials and registers the subscribed events at `POST /v1/managers/webhooks`.
- Webhook health & recovery endpoints:
  - `GET /api/v1/ecommerce/integrations/{id}/webhooks/health` (checks `/v1/managers/webhooks` and `/v1/managers/webhooks/broken`)
  - `POST /api/v1/ecommerce/integrations/{id}/webhooks/recover` (calls `POST /v1/managers/webhooks/recover`)

---

## 5. Database Migration & Queue Workers

Run the Zid token & webhook credential migration:

```bash
php artisan migrate
php artisan config:clear
php artisan route:clear
```

Ensure a Laravel queue worker is running to process `ProcessEcommerceWebhookJob` and scheduled sync jobs (`php artisan schedule:run` every minute via cron):

```bash
php artisan queue:work --queue=default --tries=3
```

---

## 6. Verification & Troubleshooting

- **OAuth `redirect_uri` mismatch:** Verify `ZID_REDIRECT_URI` in `.env` matches the Zid Partner Dashboard Redirect URL identically (including trailing slash), then run `php artisan config:clear`.
- **401 Unauthorized on Manager API:** Check that both `authorization_token` and `access_token` exist on `ecommerce_integrations` and `Store-Id` is numeric. `ZidApiClient` automatically refreshes expired tokens using `refresh_token`.
- **429 Too Many Requests:** Zid allows 60 requests/min per store; `ZidApiClient` backs off automatically and respects `Retry-After`.
- **Broken Webhooks:** Use the **Webhook Health** / **Recover Webhooks** action or inspect `ecommerce_webhook_logs` for `signature_valid = false` or `processing_status = failed`.
