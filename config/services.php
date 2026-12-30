<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'google' => [
        'maps_api_key' => env('GOOGLE_MAPS_API_KEY', ''),
        'scraper_enabled' => env('BUSINESS_SCRAPER_ENABLED', true),
    ],

    'mailtrap' => [
        'api_token' => env('MAILTRAP_API_TOKEN'),
        'account_id' => env('MAILTRAP_ACCOUNT_ID', '174733'),
        'webhook_secret' => env('MAILTRAP_WEBHOOK_SECRET'),
        'domain' => env('MAILTRAP_DOMAIN'),
        'from_email' => env('MAILTRAP_FROM_EMAIL'),
        'from_name' => env('MAILTRAP_FROM_NAME'),
        'reply_to' => env('MAILTRAP_REPLY_TO'),
    ],

    'deepseek' => [
        'api_key' => env('DEEPSEEK_API_KEY'),
        'base_url' => env('DEEPSEEK_BASE_URL', 'https://api.deepseek.com'),
        'model' => env('DEEPSEEK_MODEL', 'deepseek-chat'),
    ],

    'openai' => [
        'api_key' => env('OPENAI_API_KEY'),
        'base_url' => env('OPENAI_BASE_URL', 'https://api.openai.com/v1'),
    ],

    'tiktok' => [
        'sandbox_direct_post' => env('TIKTOK_SANDBOX_DIRECT_POST', false),
        'sandbox_draft_upload' => env('TIKTOK_SANDBOX_DRAFT_UPLOAD', false),
        'ffprobe' => env('TIKTOK_FFPROBE', 'ffprobe'),
        'enabled' => env('TIKTOK_LOGIN_ENABLED', false),
        'sandbox' => env('TIKTOK_SANDBOX', false),
        'client_key' => env('TIKTOK_CLIENT_KEY'),
        'client_secret' => env('TIKTOK_CLIENT_SECRET'),
        'redirect_uri' => env('TIKTOK_REDIRECT_URI'),
        'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),
    ],

    'tiktok_business' => [
        'enabled' => env('TIKTOK_BUSINESS_ENABLED', false),
        'sandbox' => env('TIKTOK_BUSINESS_SANDBOX', true),
        'app_id' => env('TIKTOK_BUSINESS_APP_ID'),
        'app_secret' => env('TIKTOK_BUSINESS_APP_SECRET'),
        'advertiser_redirect_uri' => env('TIKTOK_BUSINESS_ADVERTISER_REDIRECT_URI'),
        'messaging_redirect_uri' => env('TIKTOK_BUSINESS_MESSAGING_REDIRECT_URI'),
        'accounts_redirect_uri' => env('TIKTOK_BUSINESS_ACCOUNTS_REDIRECT_URI'),
        'accounts_scopes' => env('TIKTOK_BUSINESS_ACCOUNTS_SCOPES', 'user.info.basic,user.info.profile,user.info.stats,video.list,comment.list,comment.list.manage,video.publish'),
        'webhook_secret' => env('TIKTOK_BUSINESS_WEBHOOK_SECRET'),
        'messaging_approved' => env('TIKTOK_BUSINESS_MESSAGING_APPROVED', false),
        'leads_approved' => env('TIKTOK_BUSINESS_LEADS_APPROVED', false),
        'accounts_approved' => env('TIKTOK_BUSINESS_ACCOUNTS_APPROVED', false),
        'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),
    ],

    'snapchat' => [
        'ads_enabled' => env('SNAPCHAT_ADS_ENABLED', false),
        'client_id' => env('SNAPCHAT_CLIENT_ID'),
        'client_secret' => env('SNAPCHAT_CLIENT_SECRET'),
        'redirect_uri' => env('SNAPCHAT_REDIRECT_URI'),
        'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),
    ],

    'facebook' => [
        'app_id' => env('FACEBOOK_APP_ID', '2165361860709832'),
        'app_secret' => env('FACEBOOK_APP_SECRET', 'a66ba3654348907576a7e71437c7fe3e'),
        'graph_version' => env('FACEBOOK_GRAPH_VERSION', 'v21.0'),
        'config_id' => env('FACEBOOK_CONFIG_ID', '1908588223842822'),
        'redirect_uri' => env('META_REDIRECT_URI', 'https://generic-turbofan-rundown.ngrok-free.dev/api/social/facebook/callback'),
        'webhook_verify_token' => env('FACEBOOK_WEBHOOK_VERIFY_TOKEN', env('WHATSAPP_WEBHOOK_VERIFY_TOKEN', 'crm-throbtech-verify-token')),
    ],

    'salla' => [
        'client_id' => env('SALLA_CLIENT_ID'),
        'client_secret' => env('SALLA_CLIENT_SECRET'),
        'redirect_uri' => env('SALLA_REDIRECT_URI'),
        'webhook_secret' => env('SALLA_WEBHOOK_SECRET'),
        'accounts_url' => env('SALLA_ACCOUNTS_URL', 'https://accounts.salla.sa'),
        'api_base_url' => env('SALLA_API_BASE_URL', 'https://api.salla.dev/admin/v2'),
        'scopes' => env('SALLA_OAUTH_SCOPES', 'offline_access'),
        'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),
    ],

    'zid' => [
        'client_id' => env('ZID_CLIENT_ID'),
        'client_secret' => env('ZID_CLIENT_SECRET'),
        'redirect_uri' => env('ZID_REDIRECT_URI'),
        'oauth_url' => env('ZID_OAUTH_URL', 'https://oauth.zid.sa'),
        'api_base_url' => env('ZID_API_BASE_URL', 'https://api.zid.sa'),
        'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),
    ],

    'shopify' => [
        'client_id' => env('SHOPIFY_CLIENT_ID'),
        'client_secret' => env('SHOPIFY_CLIENT_SECRET'),
        'redirect_uri' => env('SHOPIFY_REDIRECT_URI'),
        'webhook_secret' => env('SHOPIFY_WEBHOOK_SECRET', env('SHOPIFY_CLIENT_SECRET')),
        'api_version' => env('SHOPIFY_API_VERSION', '2025-01'),
        'scopes' => env('SHOPIFY_OAUTH_SCOPES', 'read_customers,read_orders,read_products,read_fulfillments,read_inventory'),
        'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),
    ],

];
