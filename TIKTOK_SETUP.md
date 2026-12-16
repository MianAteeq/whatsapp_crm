# TikTok account connections

The ThrobTech Social Planner → Accounts screen connects the TikTok account selected by the signed-in workspace user. It uses Login Kit and the `user.info.basic` scope to retrieve the app-specific account ID and display name. ThrobTech uses these fields to identify and label the connected account.

## Developer Portal and deployment

1. Open ThrobTech's app in TikTok for Developers → Manage apps. Verify the Website URL, Web platform, Login Kit product, and the `user.info.basic` scope. Use the profile lookup for this scope. Select only products and scopes you can demonstrate. For public production access, confirm the live version has the needed approval.
2. In Login Kit's Web configuration, register the exact static HTTPS redirect URI in `TIKTOK_REDIRECT_URI`. The Laravel route is `/api/v1/social/tiktok/callback`. For production, the API origin used by the frontend's default configuration gives `https://crm.throbtech.com/api/v1/social/tiktok/callback`. Confirm that this origin routes to the deployed Laravel app before registering it. Set the portal Website URL to the actual web interface, `https://throbtech.com` if that is where reviewers use the integration.
3. Configure the Laravel environment, run `php artisan migrate`, refresh cached configuration, and run the existing queue worker. Turn on OAuth once the intended TikTok environment is configured. Use a shared cache for unique jobs across the workers.

```dotenv
TIKTOK_LOGIN_ENABLED=false
TIKTOK_SANDBOX=false
TIKTOK_CLIENT_KEY=
TIKTOK_CLIENT_SECRET=
TIKTOK_REDIRECT_URI=https://crm.throbtech.com/api/v1/social/tiktok/callback
FRONTEND_URL=https://throbtech.com
```

For the existing development tunnel, the corresponding exact callback is `https://generic-turbofan-rundown.ngrok-free.dev/api/v1/social/tiktok/callback` while that origin points to this Laravel instance. Configure a trusted frontend URL for the environment. Exclude the callback query string from proxy, CDN, and APM logs. Laravel Telescope exclusions for the callback and outbound TikTok API calls are included.

## Sandbox and review demo

Use TikTok's Developer Portal Sandbox with Login Kit and the scope above. Register the callback for the review deployment, add an owned TikTok account under Target users, and configure that deployment with the sandbox's own key and secret. Set `TIKTOK_SANDBOX=true` to label the real sandbox flow and `TIKTOK_LOGIN_ENABLED=true` to enable it. Keep sandbox credentials and connections in an isolated deployment and database. Use the same website domain in the recording and the review form.

In the actual ThrobTech interface, sign in, open Social Planner → Accounts, and record the TikTok permission explanation, Connect TikTok, TikTok consent, the redirected account card showing the display name and connected status, and Disconnect. A successful provider revoke is reported separately from local unlinking. If provider revocation cannot be confirmed, the account owner can remove access in TikTok settings. A grant still linked in another workspace is preserved.

## Approval boundaries

- [Login Kit for Web](https://developers.tiktok.com/docs/en/login-kit-web) and [Display API](https://developers.tiktok.com/docs/en/display-api-overview) cover this connection and basic identity display.
- [Direct Post](https://developers.tiktok.com/docs/en/content-posting-api-get-started) needs the Content Posting API product with Direct Post enabled and `video.publish` available to the app and granted by the user.
- [Draft upload](https://developers.tiktok.com/docs/en/content-posting-api-get-started-upload-content) needs the Content Posting API product and `video.upload` available to the app and granted by the user.
- The [Business Organic Accounts API](https://ads.tiktok.com/resources/help/article/marketing-api?lang=en) is separate. Submit the required Accounts API access form and confirm the exact approved permissions in the Business portal before implementing any account data or actions for that product.
- [Sandbox](https://developers.tiktok.com/docs/en/add-a-sandbox) and [app review requirements](https://developers.tiktok.com/docs/en/app-review-guidelines) describe the genuine first-review demo and scope selection.

## Sandbox video workflows

In TikTok Developer Portal, select the ThrobTech **Sandbox**. Add **Content Posting API**, enable **Direct Post**, confirm `video.publish` and `video.upload` under Scopes, and apply changes. Verify the owned test account is in Target users and leave Login Kit and its exact Web callback configured. A scope listed in the Portal does not confirm a live approval or a user grant.

After confirming access for this Sandbox, turn on the corresponding switches on the Sandbox deployment only:

```dotenv
TIKTOK_SANDBOX=true
TIKTOK_SANDBOX_DIRECT_POST=true
TIKTOK_SANDBOX_DRAFT_UPLOAD=true
TIKTOK_FFPROBE=ffprobe
```

Install FFmpeg's `ffprobe` and point `TIKTOK_FFPROBE` to its executable if needed. Run the added migrations, reload Laravel configuration, and restart the async queue worker. Use private staging storage shared with the worker and a queue visibility timeout longer than the posting job timeout of 80 seconds. Use Sandbox credentials and a separate database for the Sandbox deployment. Production OAuth remains profile-only. Reconnect the Sandbox test account to grant the new scopes. Each workflow is enabled independently from the token response. A provider scope denial disables that permission until the account is reauthorized or its grant is refreshed.

The composer accepts H.264 MP4 files up to 32 MiB and transfers each as a single documented `FILE_UPLOAD` chunk. It does not accept pull URLs, so media-domain verification is unnecessary for this transfer method. Direct Post rechecks creator capabilities and requires the user to choose **Only me**, then waits for TikTok to confirm. Draft upload waits for inbox delivery and directs the user to finish in TikTok. Public posting requires a separate audit and production rollout.
