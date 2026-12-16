# Snapchat connections

Create a single OAuth app in Snap Business Manager → Business Details. Client businesses authorize that app with their own Snapchat business accounts.

The Laravel callback path is `/api/v1/social/snapchat/callback`. Register the full public HTTPS API URL with that path. For the HTTPS API origin currently configured in the local backend, the exact URL is:

```text
https://generic-turbofan-rundown.ngrok-free.dev/api/v1/social/snapchat/callback
```

Use the production API origin instead when registering for production. Configure the exact same URL in Laravel. Disable query-string logging for this callback at the reverse proxy, CDN, and APM layers because Snap delivers its one-time authorization code in the query string.

```dotenv
SNAPCHAT_ADS_ENABLED=false
SNAPCHAT_CLIENT_ID=
SNAPCHAT_CLIENT_SECRET=
SNAPCHAT_REDIRECT_URI=https://generic-turbofan-rundown.ngrok-free.dev/api/v1/social/snapchat/callback
FRONTEND_URL=http://localhost:3000
```

Set the flag to true after verifying Ads API access for this Business Manager app. Run `php artisan migrate`, refresh cached configuration if deployed, and run the existing queue worker for refresh requests. Use a shared cache for unique queue jobs when running multiple workers.

ThrobTech requests only `snapchat-marketing-api` and verifies the authorizing Snapchat user via Ads API `/v1/me`. OAuth connects an Ads API identity only. Disconnect removes ThrobTech's stored credentials. For provider-side revocation, sign into the Snapchat account that authorized the app and revoke the app there.

- [Ads API OAuth and refresh](https://developers.snap.com/marketing-api/Ads-API/authentication)
- [Provider-side revocation](https://developers.snap.com/marketing-api/Ads-API/faq)
- [Lead Generation Ads](https://developers.snap.com/marketing-api/Ads-API/lead-generation-ads) documents ad-specific lead integrations. The connector does not retrieve leads.
- [Public Profile API onboarding](https://developers.snap.com/marketing-api/Public-Profile-API/GetStarted) requires allowlisting. Public Profile features are gated and are not implemented here.
- [Public Profile messaging](https://developers.snap.com/marketing-api/Public-Profile-API/Messaging) covers brand-to-creator conversations. It does not provide a general Snapchat inbox for ThrobTech.
