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

  'mailgun' => [
    'domain' => env('MAILGUN_DOMAIN'),
    'secret' => env('MAILGUN_SECRET'),
    'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
    'scheme' => 'https',
  ],

  'postmark' => [
    'token' => env('POSTMARK_TOKEN'),
  ],

  'ses' => [
    'key' => env('AWS_ACCESS_KEY_ID'),
    'secret' => env('AWS_SECRET_ACCESS_KEY'),
    'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
  ],

    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
        'redirect' => env('GOOGLE_REDIRECT_URI'),
    ],

    'facebook' => [
        'client_id' => env('FACEBOOK_CLIENT_ID'),
        'client_secret' => env('FACEBOOK_CLIENT_SECRET'),
        'redirect' => env('FACEBOOK_REDIRECT_URI'),
    ],

    // Facebook Page Graph API publishing for CBH Confession (/admin/confessions).
    // Requires a Page Access Token with `pages_manage_posts` & `pages_read_engagement`.
    'facebook_page' => [
        'page_id' => env('FACEBOOK_PAGE_ID'),
        'access_token' => env('FACEBOOK_PAGE_ACCESS_TOKEN'),
        'graph_version' => env('FACEBOOK_GRAPH_VERSION', 'v21.0'),
        'auto_publish_on_approve' => filter_var(env('FACEBOOK_AUTO_PUBLISH_ON_APPROVE', true), FILTER_VALIDATE_BOOLEAN),
        'media_base_url' => env('FACEBOOK_MEDIA_BASE_URL', 'https://api.chuyenbienhoa.com'),
        'site_confession_url' => env('FACEBOOK_CONFESSION_URL', 'https://www.chuyenbienhoa.com/confession'),
    ],

  // Cloudflare Turnstile on the web login (AuthController::passesBotCheck).
  // Empty = no check. The site key lives in the web app
  // (NEXT_PUBLIC_TURNSTILE_SITE_KEY).
  'turnstile' => [
    'secret' => env('TURNSTILE_SECRET_KEY'),
  ],

  'recaptcha' => [
    'site_key' => env('VITE_RECAPTCHA_SITE_KEY'),
    'secret_key' => env('RECAPTCHA_SECRET_KEY'),
  ],

  'vapid' => [
    'public_key' => env('VAPID_PUBLIC_KEY'),
    'private_key' => env('VAPID_PRIVATE_KEY'),
    'subject' => env('VAPID_SUBJECT', 'mailto:cbhyouthonline@gmail.com'),
  ],

  // Passkeys (WebAuthnService). rp_id is the domain passkeys are bound to and
  // must not change once users have registered; origins are the sites
  // allowed to run the passkey prompt (comma-separated).
  'webauthn' => [
    // The host the passkeys belong to. It is the www host on purpose: iOS and
    // Android only let the mobile app use passkeys of a host that serves
    // /.well-known/apple-app-site-association and assetlinks.json itself,
    // without a redirect - and the bare domain redirects to www.
    'rp_id' => env('WEBAUTHN_RP_ID', 'www.chuyenbienhoa.com'),
    // Earlier relying-party ids whose passkeys still verify (comma-separated).
    'rp_ids' => env('WEBAUTHN_RP_IDS', 'chuyenbienhoa.com'),
    'origins' => env('WEBAUTHN_ORIGINS', 'https://chuyenbienhoa.com,https://www.chuyenbienhoa.com'),
    // The Android app asks for passkeys natively; its "origin" is the hash of
    // the certificate the APK is signed with:
    // android:apk-key-hash:<base64url(sha256 of the certificate)>, one per
    // signing key, comma-separated. The defaults are the key the GitHub builds
    // are signed with (keystores/debug.keystore in the mobile repo) and the
    // Google Play app-signing key (what a Play Store install is signed with) -
    // the third one, read off an installed Play build (SHA-256 AB:F8:D1...51:EF);
    // the second was listed as that key earlier and is kept. The iOS
    // app needs nothing here: it reports https://chuyenbienhoa.com.
    'android_origins' => env('WEBAUTHN_ANDROID_ORIGINS', 'android:apk-key-hash:-sYXRdwJA3hvue3mKpYrOZ9zSPC7b4mbgzJmdZEDO5w,android:apk-key-hash:1cNWdqBAPG4h10frQqptUkU8cHVExgzXM_Sv2jWkMr4,android:apk-key-hash:q_jRCjb27MRYEle2lCqiN57ZHKsOkl8UEj6OUH0XUe8'),
  ],

  'chat_api' => [
    // The Chat with AI feature (AiChatService) uses this key/proxy. Key
    // lives in .env as CYO_AI_API - never commit it or return it from any
    // endpoint. Quiz generation (QuizGenerationService) no longer uses this -
    // see 'gemini' below.
    'key' => env('CYO_AI_API'),
    // Where AiChatService sends chat completions. Production runs the proxy
    // on the same machine, so CYO_AI_API_URL can point at it directly
    // (http://127.0.0.1:5674/v1/chat/completions) and skip Cloudflare.
    'url' => env('CYO_AI_API_URL', 'https://chat-api.chuyenbienhoa.com/v1/chat/completions'),
    // Seconds to wait for the proxy's first word before the reply streams
    // from the official Gemini API instead (Gemini's web app often stalls
    // 20-60 s before answering). 0 = always wait for the proxy.
    'first_token_timeout' => is_numeric(env('CYO_AI_FIRST_TOKEN_TIMEOUT')) ? (float) env('CYO_AI_FIRST_TOKEN_TIMEOUT') : 6.0,
  ],

  'image_moderation' => [
    // Photo check for forum posts and comments (ImageModerationService). Any
    // OpenAI-compatible chat endpoint with a vision model works; the default
    // is CometAPI with gemini-3-flash. The key lives in .env as
    // IMAGE_MODERATION_API_KEY - never commit it or return it from any
    // endpoint. Without a key every photo goes to the admin queue.
    'url' => env('IMAGE_MODERATION_API_URL', 'https://api.cometapi.com/v1/chat/completions'),
    'key' => env('IMAGE_MODERATION_API_KEY'),
    'model' => env('IMAGE_MODERATION_MODEL', 'gemini-3-flash'),
  ],

  'gemini' => [
    // Quiz question generation (QuizGenerationService) calls the Google AI
    // Studio API directly with one of these keys, picked at random each
    // request and rotated through on failure - spreads load/rate limits
    // across all 5 instead of hammering a single key. Keys live in .env as
    // GEMINI_1..GEMINI_5 - never commit them or return them from any
    // endpoint. Missing/blank entries are dropped, so this works fine with
    // fewer than 5 configured.
    'keys' => array_values(array_filter([
      env('GEMINI_1'),
      env('GEMINI_2'),
      env('GEMINI_3'),
      env('GEMINI_4'),
      env('GEMINI_5'),
    ])),
    // Model Yoyo AI falls back to when the chat proxy is slow or down
    // (AiChatService::streamFromGeminiApi).
    'chat_model' => env('GEMINI_CHAT_MODEL') ?: 'gemini-2.5-flash',
  ],

  'ota' => [
    'deploy_token' => env('OTA_DEPLOY_TOKEN'),
  ],

  // WebRTC calls. Read here, not with env() in the controller: after
  // `php artisan config:cache`, env() outside config files returns null.
  // APNs auth key for VoIP pushes (incoming calls through CallKit on iOS),
  // see App\Services\ApnsVoipService.
  'apns' => [
    'key_id' => env('APNS_KEY_ID'),
    'team_id' => env('APNS_TEAM_ID', '62H5L8QDTS'),
    'bundle_id' => env('APNS_BUNDLE_ID', 'com.fatties.youth'),
    'private_key_path' => env('APNS_PRIVATE_KEY_PATH'),
    'private_key' => env('APNS_PRIVATE_KEY'),
  ],

  'webrtc' => [
    'stun_servers' => env('WEBRTC_STUN_SERVERS'),
    // One or more TURN addresses separated by commas.
    'turn_server' => env('WEBRTC_TURN_SERVER'),
    // Either a shared secret (coturn `use-auth-secret` + `static-auth-secret`):
    // each client gets a login that expires, the secret never leaves the server...
    'turn_secret' => env('WEBRTC_TURN_SECRET'),
    'turn_ttl' => (int) env('WEBRTC_TURN_TTL', 86400),
    // ...or one fixed login (coturn `lt-cred-mech` + `user=name:password`).
    'turn_username' => env('WEBRTC_TURN_USERNAME'),
    'turn_password' => env('WEBRTC_TURN_PASSWORD'),
    // Cloudflare Realtime TURN (no server of our own, nothing to open on the
    // router): a TURN key's id and API token from the Cloudflare dashboard.
    'cloudflare_turn_key_id' => env('CLOUDFLARE_TURN_KEY_ID'),
    'cloudflare_turn_api_token' => env('CLOUDFLARE_TURN_API_TOKEN'),
  ],


  // Game proxy (GameProxyService): the host games are served from.
  'game_proxy' => [
    'host' => env('GAME_PROXY_HOST', 'game.chuyenbienhoa.com'),
  ],

  // GIPHY proxy for the in-app GIF picker (GifController). Keep the key on the
  // server so clients never embed or need an app update to rotate it.
  'giphy' => [
    'key' => env('GIPHY_API_KEY'),
    'base_url' => env('GIPHY_BASE_URL', 'https://api.giphy.com/v1/gifs'),
    'rating' => env('GIPHY_RATING', 'pg-13'),
  ],

];
