<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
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

    /*
     * Google Calendar, for the one-way meal push in spec 4.8. The redirect
     * defaults to APP_URL so it is right in both environments without a second
     * variable to keep in step — it only has to match what is registered on the
     * OAuth client.
     */
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI', env('APP_URL').'/auth/google/callback'),
    ],

    /*
     * Recipe discovery. Every search costs quota, so results are cached —
     * see SerpApiRecipeSearch.
     */
    'serpapi' => [
        'key' => env('SERPAPI_KEY'),
    ],

    // Barcode lookups. Open Food Facts needs no key but asks for a contact in
    // the User-Agent; kept in the environment because the repository is
    // public. USDA is the fallback and is skipped when no key is set.
    'openfoodfacts' => [
        'contact' => env('OPEN_FOOD_FACTS_CONTACT'),
    ],

    'usda' => [
        'key' => env('USDA_FDC_API_KEY'),
    ],

];
