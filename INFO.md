# INFO — CBH Youth Online — API

> **For AI agents.** Project map for agents working in this repo: how it connects to the sibling repos, features, structure, setup, conventions and recent work. Humans: see `README.md`. Keep this file current - add to **Recent work** and update other sections whenever you change the repo.

- **Default branch: `main`** - work, commit and push there unless the user names another branch.
- **Find code via this file first**: check the project structure / features sections below before grepping the repo by hand.

Laravel 10 backend behind **https://api.chuyenbienhoa.com** for CBH Youth Online (Diễn đàn học sinh Chuyên Biên Hòa — THPT Chuyên Biên Hòa, Hà Nam). One JSON API serves every client.

> Deeper docs (read these instead of re-deriving): [POINTS_SYSTEM_README.md](POINTS_SYSTEM_README.md) (points/ranking), [PROFILE_THEME_SPEC.md](PROFILE_THEME_SPEC.md) (Discord-style profile customization), [PERFORMANCE_OPTIMIZATION_GUIDE.md](PERFORMANCE_OPTIMIZATION_GUIDE.md), [endpoint.txt](endpoint.txt) (full `route:list` dump dated 30/7/2026 — may lag `routes/api.php`).

## The four repos

| Repo (local path) | What | Talks to this API via |
|---|---|---|
| **cbh-youth-online-api** (this) | Laravel API, Filament admin, queues, websockets | — |
| [cbh-youth-online-next-js](https://github.com/tunnaduong/cbh-youth-online-next-js) | Web app **chuyenbienhoa.com** (Next.js), incl. `/admin` | axios, `Authorization: Bearer <token>`; token kept in the shared `auth_token` cookie |
| [cbh-youth-online-mobile](https://github.com/tunnaduong/cbh-youth-online-mobile) | Expo / React Native app | axios, token in AsyncStorage |
| [cbh-youth-online-gift-shop](https://github.com/tunnaduong/cbh-youth-online-gift-shop) | **giftshop.chuyenbienhoa.com** (Next.js 16) | `fetch`; reads the shared `.chuyenbienhoa.com` `auth_token` cookie |

- **All client routes are under `/v1.0`** (`routes/api.php`, `Route::prefix('v1.0')`). `routes/web.php` is a legacy Inertia/Blade site plus webhooks; clients don't use it.
- **Auth = Laravel Sanctum personal access tokens** (`$user->createToken(...)`), sent as bearer tokens. Tokens don't expire (`sanctum.expiration` is null). The user model is `App\Models\AuthAccount` (with `UserProfile`).
- **Realtime = Laravel Reverb** (Pusher protocol; clients use laravel-echo + pusher-js). Channels in `routes/channels.php`: private `App.Models.User.{id}`, presence `chat.{conversationId}`. Events in `app/Events` (MessageSent/Edited/Deleted/Recalled/Reacted/Read, AiTyping). Clients send `X-Socket-Id` so `broadcast()->toOthers()` skips the sender.
- **Push**: Expo push tokens (mobile) and Web Push/VAPID (web), via `PushNotificationService` / `NotificationService`; iOS VoIP (PushKit) tokens for incoming calls go straight to APNs (`ApnsVoipService`).

## Route access tiers (`routes/api.php`)

1. **Public** — login/register/OAuth/password reset, avatars/covers, file serving, gift-shop catalog, SePay webhook, VAPID key, feedback (throttled), web-session redeem.
2. **`optional.auth`** — works for guests, adds viewer-specific data when a token is sent (forum/topics, profiles, search, stories, study materials, games, public chat, group invite preview). Content from users blocked in either direction is filtered out.
3. **`auth:sanctum` + `not_banned` + `device_session`** — everything that writes or is personal (`device_session` keeps the token's device details current).
4. **`role:admin`** (`CheckRole` middleware; **teachers pass it too** - `teacher` has the same rights as `admin`, see `AuthAccount::STAFF_ROLES`) — moderation, report admin, broadcasts, deposit/withdrawal approval, student verifications, and `/v1.0/admin/*` (`Admin\AdminPanelController`), which the web `/admin` uses.

Middleware aliases live in `app/Http/Kernel.php` (`optional.auth`, `not_banned`, `role`, `device_session`).

## Features (domain → main code)

- **Auth & accounts** — `AuthController`: username/password login, register with email verification codes, Google/Facebook (Socialite + PKCE code exchange `POST /oauth/exchange`), Apple (`AppleIdTokenVerifier`), logout (revokes the current token), ban checks (`bannedResponse`), **web-session handoff** (mobile → web: `POST /web-session/handoff` gives a 60-second code, `POST /web-session/redeem` turns it into a separate token named `web-handoff:<app token id>`), **two-factor login** (email code or authenticator app, recovery codes, remembered devices; `TwoFactorController`, `TwoFactorService`, `TotpService`), **logged-in devices** (`DeviceSessionController`) and a new-device login email (`DeviceSessionService`). Password reset: `ForgotPasswordController`, `PasswordResetController`.
- **Users & profiles** — `UserController`, `ProfileController`, `FollowController`, `UserBlockController` (2-way block hides everything; blocked profile returns 404), profile photo gallery, liked-posts list (`GET /users/{username}/likes`), online status (`OnlineUserController`, `ActivityController`), account deletion.
- **Profile customization** — `ProfileThemeService`: avatar frames, name effects, profile effects/frames unlocked by points milestones, and from Pro Plus (2250) an uploaded image as avatar / profile frame (`CustomFrameService`, `CustomFrameController`); returned on authors of posts, comments, chat, rankings and notifications. Spec: PROFILE_THEME_SPEC.md.
- **Forum** — `ForumController`, `TopicsController`: main categories → categories → subforums; topics (posts) with images/video; nested comments (3 levels); votes, views, saved posts (`SavedPostsController`), hidden topics, archive/unarchive, hashtags (`HashtagService`), mentions (`MentionService`), home feed, related posts under a post (`GET /topics/{id}/related`).
- **Moderation** — `ContentModerationService` + `ModerationQueue`, `Admin\ModerationController`; admins are emailed when content enters the queue. Forum photos are checked by a vision model (`ImageModerationService`); anything not clearly fine waits in the queue. User reports: `UserReportController`. School monitoring reports / student violations: `MonitorReport`, `StudentViolation`.
- **Chat** — `ChatController`: 1-1 and group conversations, per-user list settings (pin, archive, mute, mark unread, delete for me — `ConversationUserSetting`), invite links, reactions, edit/recall/delete, read receipts, attachments (up to ~100MB), chat backgrounds, share-a-post messages with preview, public chat room, **AI chat** (`AiChatService`, `GenerateAiChatReply` job, key `CYO_AI_API`; Yoyo AI also leaves a praise comment under new member posts, `GeneratePostPraiseComment`; it can look up the school account's posts, `SchoolKnowledgeService`). Admin access to messages is logged (`AdminMessageAccessLog`).
- **Stories** — `StoryController`: 24h stories with overlays (text, stickers, mentions, links), music, reactions, viewers; `stories:cleanup-expired` runs hourly.
- **Points & wallet** — `PointsService`, `PointsController` (gift points `POST /points/gift`), `DailyCheckinController`, `UserPointDeductionController`, `WalletController`; deposits by **SePay** bank transfer (`PendingDeposit`, `SEPayWebhookController` / `SEPayWebhookService`), withdrawals (`WithdrawalRequest`, admin approve/reject). See POINTS_SYSTEM_README.md.
- **Gift shop** — `ShopController` + `ShopProduct/ShopProductVariant/ShopCategory/ShopOrder/ShopOrderItem`: public catalog, orders (points / QR / COD, optional map pin → `maps_url`), cancelling until an order ships (points refunded, transfers flagged for refund), shop support chat with an AI assistant that can show product photos, draw up an order slip the customer confirms (`POST /shop/support/messages/{id}/order`) and resend the QR to pay; also managed in Filament (`app/Filament/Resources`).
- **Student verification** — `StudentVerificationController` (student KYC; verified students get a shop discount).
- **Study materials** — `StudyMaterialController`, categories, ratings, purchases with points, preview generation (`GenerateStudyMaterialPreview`, pdfparser/phpword).
- **Document printing** — `PrintRequestController`, `Admin\PrintRequestController`: users submit documents to print with file, page count, delivery method (class / office); staff approve, assign, track printing and delivery status; full state machine with timestamps.
- **Quiz & games** — `QuizController` (AI-generated questions via Gemini keys `GEMINI_1..5`, `QuizGenerationService`; online only - no question bank, an AI failure returns 503), `CustomQuizController` (quizzes parsed from user documents), `GameController` (play sessions, leaderboard); `GameProxyController` / `GameProxyService`: games served from **game.chuyenbienhoa.com** without the Famobi ad stack, each player's save (localStorage + cookies) kept on the server and synced across devices (see Recent work).
- **Notifications** — `NotificationController`, `NotificationSettingsController`, Expo token register/unregister, web push subscribe; weekly newsletter (`newsletter:send-weekly`, Monday 08:00) with unsubscribe.
- **Share cards** — `OgImageController` + `OgImageService`: og:image JPEGs for posts, profiles and pages (`/v1.0/og/*`), used by the web's metadata.
- **Misc** — `SearchController`, `UniversityController` (proxies Cốc Cốc học tập), `ExamScoreController` (exam score lookup proxies, see Recent work), `TimetableController` (class timetable per account, `cyo_timetables`), `YouthNewsController`, `HelpCenterController`, `FeedbackController` (in-app bug reports/suggestions, guests allowed), `ConfessionController` (anonymous confessions for CBH Facebook page, `cyo_confessions`, plus `/admin/confessions/settings` Facebook footer customization backed by `AppSetting` / `ConfessionSettingsService`), `WrappedController` & `WrappedStatsService` (`GET /v1.0/wrapped`, annual community & personal Wrapped stats; `wrapped:send-email` + `WrappedSummaryMail` for bulk Year-in-Review emails), `FileUploadController` (`/upload`, `/user-content/{id}`), `ImageVariantController` + `ImageVariantService` (dynamic WebP image variants), `RecordingController`, `FacebookWebhookController`.
- **Admin** — Filament panel at `/admin` on this host (shop resources), plus the JSON admin API for the Next.js `/admin` (`Admin\*`, `AdminController`, `AdminBroadcast` + `SendAdminBroadcast` job). Staff can also create accounts by hand (`POST /admin/users`, email `<username>@tunnaduong.com`).
- **API docs** — `dedoc/scramble` (`config/scramble.php`).

## Project structure

```
app/
  Console/Commands/    artisan maintenance & one-off commands (backfills, compression, emails, points, cleanup)
  Console/Kernel.php   scheduler (weekly newsletter, hourly story cleanup)
  Events/              chat broadcast events (Reverb)
  Filament/Resources/  Filament admin resources (shop)
  Http/Controllers/    API controllers, one per domain; Admin/ = admin panel API
  Http/Middleware/     optional.auth, not_banned, role (CheckRole), …
  Jobs/                queued work: AI replies, media compression, previews, broadcasts
  Mail/, Notifications/  emails & notifications
  Models/              Eloquent models (AuthAccount = user)
  Services/            domain logic (points, moderation, push, quiz, AI, SePay, profile themes, …)
config/                incl. forum.php, sepay.php, reverb.php, octane.php, scramble.php, services.php (OAuth, VAPID, AI, Gemini keys)
database/              migrations (~170), factories, seeders
routes/api.php         ALL client endpoints (/v1.0)
routes/web.php         legacy Inertia site + webhooks; channels.php = broadcast auth
resources/             Blade views (emails, legacy app shell), lang
api/index.php          Vercel PHP entry (just requires public/index.php)
deploy/                nginx upload-size snippet, supervisor queue-worker config
scripts/setup-cron.sh  cron for points refresh (points:refresh-all every 30 min)
tests/                 PHPUnit (Feature: auth, profile, voting; Unit: ProfileThemeService, CustomFrameService, SchoolKnowledgeService, story overlay sanitizer, TotpService)
.rr.yaml, rr           RoadRunner binary + config (Laravel Octane)
```

## Setup & run

> `php` is **not installed** in the current dev container (Termux/PRoot): you can edit code but can't run artisan or tests here. Verify on a machine with PHP.

Requirements: PHP ^8.1, Composer, MySQL, Node (only for the legacy Vite/Inertia assets), optionally Redis (predis).

```bash
composer install
npm install                 # also runs patch-package
cp .env.example .env && php artisan key:generate
# fill DB_*, MAIL_*, REVERB_*, WEBRTC_TURN_SERVER + WEBRTC_TURN_SECRET (coturn, for calls), APNS_KEY_ID / APNS_TEAM_ID / APNS_PRIVATE_KEY_PATH (iOS CallKit call pushes), GOOGLE_*/FACEBOOK_*/APPLE_CLIENT_ID, VAPID_*, CYO_AI_API, IMAGE_MODERATION_API_KEY, GEMINI_1..5, SePay, RECAPTCHA_*; optional FORUM_SCHOOL_ACCOUNT (default DoanTruongCBH)
php artisan migrate
php artisan storage:link
php artisan serve           # or: php artisan octane:start (RoadRunner)
php artisan reverb:start    # websockets
php artisan queue:work      # QUEUE_CONNECTION=database: media compression, AI replies, broadcasts
php artisan schedule:work   # or cron: * * * * * php artisan schedule:run
php artisan test            # PHPUnit (phpunit.xml)
./vendor/bin/pint           # code style
```

Cache note: the web-session handoff, two-factor login challenges and emailed codes (and other features) store state in `Cache`, so the production `CACHE_DRIVER` must persist across requests (`file`/`redis`, never `array`).

## Deploy

- **Production**: aaPanel server at `/www/wwwroot/api.chuyenbienhoa.com`, nginx + PHP-FPM. Apply `deploy/nginx-upload-size.conf` (105MB bodies, 600s timeouts) and `deploy/supervisor-queue-worker.conf` (2 queue workers). Run `php artisan migrate` after pulling.
- `vercel.json` (vercel-php → `api/index.php`) is an alternative serverless target. It sets `CACHE_DRIVER=array`, which breaks Cache-based features such as the web-session handoff.

## Conventions

- 2-space indentation in PHP; comments explain *why*, not *what*.
- User-facing messages (validation, errors) are **Vietnamese**. Commit messages are Vietnamese or English, conventional style (`feat(scope): …`, `fix(scope): …`).
- `main` is pushed to directly (not protected); larger features sometimes go through PRs.
- New client endpoints go in `routes/api.php` under the right access tier. Keep response shapes stable: web, mobile and gift shop all consume them.

## Recent work (newest first)

- **Security hardening across payments, auth, uploads, study materials, PII, and Markdown** (`SEPayWebhookController`, `SEPayWebhookService`, `Handler`, `AuthServiceProvider`, `SecurityHeaders`, `VerifyCsrfToken`, `MarkdownHelper`, `FileUploadController`, `StudyMaterialController`, `TopicsController`, `UserController`, `AuthController`, `WalletController`, `AdminController`, `AdminPanelController`, `ShopController`, `PointsService`, `PrintRequestController`, `RecordingController`, `ChatController`, `ForgotPasswordController`, `PasswordResetController`, `RouteServiceProvider`, `config/{sanctum,session}.php`; not run locally — no PHP CLI; **run `php artisan migrate`** & set `SEPAY_WEBHOOK_TOKEN`, `APP_DEBUG=false` in prod `.env`): enforces `SEPAY_WEBHOOK_TOKEN` (`Apikey`/`Bearer`/`X-Webhook-Token`) + locked transactional duplicate checks for SePay deposits & shop orders (`cyo_shop_orders.sepay_transaction_id`); hides exception traces when `!app.debug`, restricts `/preview-mail`, `/view-tracking-test`, and `/docs/api` (`viewApiDocs`) to local/staff, and adds global security headers + restores CSRF on web routes; rebuilds allowlisted Markdown `<iframe>` embeds cleanly via `MarkdownHelper`; hides public `author.email`, redacts anonymous comment authors, and hides unauthenticated profile email/birthday/gender; requires auth on `/v1.0/upload` with safe `mimes` (no `.svg`), checks ownership on deletes/attachments/print requests/profile pictures, isolates paid study materials to private storage and masks `preview_key`/`file_path` unless purchased; locks rows in withdrawal/deposit/shop/material transactions; stops login/forgot-password enumeration, removes `withoutVerifying()`, verifies Google `aud`/`email_verified`, revokes old Sanctum tokens on password changes, sets 30-day Sanctum expiry + auth throttles, and removes committed `pull.log`/`relay-token`/`endpoint.txt`.

- **Ảnh WebP, resize và cache-busting theo yêu cầu** (`ImageVariantService`, `ImageVariantController`, avatar/cover, ảnh bài viết/comment/story, homepage web; `php -l`): thêm `GET /v1.0/images/{token}?size=full|WIDTHxHEIGHT&format=webp`; ảnh JPEG/PNG được chuyển sang WebP và biến thể được cache theo hash; `?size=300x300` tạo ảnh crop đúng kích thước, `?size=full` giữ kích thước gốc. Avatar/cover hỗ trợ `size` và giữ query `v` theo lần cập nhật hồ sơ để URL đổi ngay khi thay ảnh dù response cache bốn giờ; ảnh theo đường dẫn duy nhất cache một năm. URL API mặc định giữ định dạng gốc để tương thích ứng dụng mobile; web homepage yêu cầu WebP cho ảnh nổi bật 480x300, thumbnail 192x144 và avatar theo kích thước hiển thị. GIF động được resize bằng ImageMagick, giữ animation và vẫn trả định dạng GIF; SVG và AVIF giữ nguyên.

- **Calls: `call_type` signal + `seq` on socket signals** (`CallController::signal`, `Events/CallSignaled.php`, `tests/Feature/CallSignalTest.php`, `.env.example`; tests written but not run - no PHP here): `POST /v1.0/chat/calls/{id}/signal` accepts `type=call_type` with `{type:"video"}` (voice->video upgrade mid-call) and sets `cyo_calls.type = video`, so polls and the call message say video. `call.signaled` broadcasts now carry `seq` so clients drop stale `video_state`. Video has no HTTP-relay fallback: production needs TURN (`WEBRTC_TURN_*` or `CLOUDFLARE_TURN_*`).

- **Share cards (og:image) are drawn here now: `GET /v1.0/og/post/{id}`, `/v1.0/og/profile/{username}`, `/v1.0/og/page?title=&description=&label=`** (`OgImageService`, `OgImageController`, `resources/fonts/Inter/Inter-ExtraBold.ttf`; rendered locally against prod data with `php`, routes checked on prod after deploy; no migration): 1200x630 JPEG, same look as the web's old `next/og` cards. The web used to draw them on Cloudflare Workers, which went over the Workers CPU limit (`exceededCpu`, 0.8-2 s of CPU per card) and sent `200` with an empty body. GD + FreeType like `TopicCoverService`, drawn at 2x and scaled down (smooth text, circles, rounded corners). Data comes from the public endpoints through an in-process guest request (`/v1.0/topics/{id}`, `/v1.0/users/{u}/profile`), so private / followers-only / held / missing posts get the plain brand card; our own images are read from `public/storage` or answered in-process, never fetched through Cloudflare. Each card is cached 10 min (`og:v1:*`) and sent with `Cache-Control: public, max-age=3600, s-maxage=86400`. No file extension in the paths on purpose: aaPanel's nginx answers `*.jpg` as static files. The web's `getOgImageURL()` points here; its old `/api/og/*` addresses 308 to these.

- **Yoyo AI no longer waits 30-60 s when Gemini web stalls** (`AiChatService::streamRaw` / `streamFromGeminiApi`, env `CYO_AI_FIRST_TOKEN_TIMEOUT` default 4, `GEMINI_CHAT_MODEL` default `gemini-2.5-flash`): measured on prod, the chat proxy (Gemini's free web app, one Google account) answers its HTTP request in 0.3 s but sends the first word anywhere from 1.6 to 60 s later - Google holding that account's requests; the model (`gemini-auto`, flash, flash-lite) and temporary chats made no difference, and the proxy logged no retries. Now, when the proxy has sent no text after 4 s, its request is aborted (curl `XFERINFOFUNCTION`) and the reply streams from the official Gemini API (`streamGenerateContent?alt=sse`, keys `GEMINI_1..5` in random order, up to 3 tried; first word in 0.6-1.3 s). A proxy failure also goes there before the old non-streamed `requestRaw` last resort. Logs: `AI proxy sent no text in Ns; switching to the Gemini API.` / `AI reply streamed from the Gemini API in ...`. Yoyo sends ~1-25 replies a day, well inside the keys' free quota (shared with quiz generation). Blank env values fall back to the defaults.

- **No more "Yoyo đã trả lời tin nhắn của bạn" notifications** (`NotificationService::createMessageReplyNotification`): Yoyo quotes the message it answers, so every AI turn created a `message_replied` notification (+ push) and the notification list filled up with them. Replies from accounts with `is_ai` no longer create one; the reply still arrives in the chat and its chat push. Old ones were deleted from prod (`cyo_notifications` where `type = message_replied` and the actor is an AI account).

- **Yoyo AI: replies back to ~5-10 s, real token streaming** (`AiChatService::streamRaw`, `GenerateAiChatReply`, `deploy/laravel-worker-ai.service`, new env `CYO_AI_API_URL`; checked on prod against the real proxy; no migration). After the first streaming change replies took 134-251 s (5-12 s before). Causes, measured on prod: (1) the chat proxy (`gemini-web2api`, docker on the Pi, source in `/www/wwwroot/chat.api.chuyenbienhoa.com`, upstream github.com/javedhamzabwn/gemini-web2api) sent SSE with `Connection: keep-alive` and no length, so the socket stayed open ~125 s after `[DONE]` - **patched on the Pi** in `gemini_web2api/server.py` `_start_sse` (`Connection: close`, `close_connection = True`; backup `server.py.bak-20261206`; re-apply if the proxy is updated from upstream); (2) Guzzle's `stream` option reads through PHP's http wrapper, which handed nothing over before 8 KB or EOF - `streamRaw` now uses curl with a write callback, broadcasts each delta as it arrives (coalesced to ≤10/s, `reset` before the school-lookup second pass or a retry) and stops at `[DONE]`; the 6 s paced replay is gone; (3) one queue worker shared with media compression - the job now runs on queue `ai` with its own worker (`laravel-worker-ai.service`, `--queue=ai,default --sleep=1`, installed on the Pi). Prod `.env` has `CYO_AI_API_URL=http://127.0.0.1:5674/v1/chat/completions` (proxy on the same machine, skips Cloudflare: ~4.7 s vs ~9 s for the same answer). Gemini web's `<Elicitation ...>` follow-up tags are stripped; `**`, `#`, backticks are removed from the live bubble, split markers held until whole. Gemini web itself sends the first text after ~2.5-7 s, then the rest within 1-2 s.

- **Admin AI moderation & topics sorting by newest (`created_at`)** (`ModerationController::index`, `AdminPanelController::topics`, `tests/Unit/AdminListSortingTest.php`; `php -l` & PHPUnit 2/2 passed; no migration): updated `GET /v1.0/admin/moderation` (previously hardcoded `created_at asc`) and `GET /v1.0/admin/topics` (previously `id desc`) to accept `?sort=newest|oldest` (defaulting to `newest`: `orderBy('created_at', 'desc')->orderBy('id', 'desc')`).

- **Universal December CBH Wrapped & `@yoyo.ai` comment mentions** (`WrappedStatsService`, `WrappedController`, `SendWrappedEmail`, `TopicsController`, `tests/Unit/WrappedSeasonTest.php`; not run locally — no PHP CLI): removed hardcoded `2026` defaults/persona strings and added `isWrappedSeason()` / `activeWrappedYear()` (December in `Asia/Ho_Chi_Minh`); removed `where('is_ai', false)` from `TopicsController` mention resolution so `@yoyo.ai` highlights like a real user (notifications to AI remain skipped).
- **Yoyo AI `/ai` & `/summary` in comments with post + comment context** (`GenerateCommentAiReply`, `AiChatService::replyToComment`, `TopicsController::updateComment`, `tests/Unit/GenerateCommentAiReplyTest.php`; not run locally — no PHP CLI): `isAddressedToAi()` now triggers on `/ai` and `/summary` in addition to `@yoyo.ai` and replies to Yoyo AI; `GenerateCommentAiReply` gathers both the reply ancestor chain (`threadWithIds`) and up to 10 (or 25 for `/summary`) recent approved comments on the post (`postCommentsContext`), and `updateComment()` dispatches `GenerateCommentAiReply::dispatchFor()` when an edited comment adds a trigger.

- **Confession Facebook footer settings API (`GET/PUT /v1.0/admin/confessions/settings`, `POST .../reset`)** (`app/Models/AppSetting.php`, `database/migrations/2026_12_05_000001_create_cyo_app_settings_table.php`, `app/Services/ConfessionSettingsService.php`, `app/Services/FacebookPageService.php`, `app/Http/Controllers/ConfessionController.php`, `routes/api.php`, `tests/Unit/ConfessionFooterSettingsTest.php`; `php -l`, `artisan route:list`, and PHPUnit 3/3 passed; **run `php artisan migrate`** — also auto-creates `cyo_app_settings` on first use): added persistent `cyo_app_settings` (`confession_facebook_footer`) so admins can customize `footer_enabled`, `footer_divider`, `footer_caption` (supports `{{link}}` inline placeholder), `footer_link`, `footer_extra_text`, `footer_hashtags`, `footer_include_category_hashtag`, and `batch_separator`. `FacebookPageService` applies the cached settings consistently to single, batch, and scheduled Facebook Page posts; `GET /v1.0/admin/confessions/stats` includes `facebook_footer_settings`, and updates/resets log `ADMIN_UPDATE_CONFESSION_SETTINGS` / `ADMIN_RESET_CONFESSION_SETTINGS` to `cyo_audit_logs`.

- **CBH Wrapped 2026 bulk Year-in-Review email (`php artisan wrapped:send-email`)** (`app/Services/WrappedStatsService.php`, `app/Mail/WrappedSummaryMail.php`, `resources/views/emails/wrapped_summary.blade.php`, `app/Console/Commands/SendWrappedEmail.php`, `app/Http/Controllers/WrappedController.php`; `php -l` & Blade render verified): extracted `WrappedStatsService` from `WrappedController`, built Cloudflare Year-in-Review-inspired 2-column HTML email (`Nhìn lại một năm của bạn trên CBH Online tới rồi đây!`) with personal + community stats, top-viewed post, `cbh.onl/wrapped` CTA, and RFC 8058 `List-Unsubscribe` headers, plus `wrapped:send-email` Artisan command supporting `--daily-limit=450` (staggers overflow +25h for Gmail 500/day quota), `--delay-seconds`, `--test-to`, `--dry-run`, and `storage/app/wrapped_email_sent_{year}.json` idempotency ledger.
> Only the newest entries are kept here, so this file stays short enough to read in full. When adding one, drop the oldest; `git log -p -- INFO.md` has everything that was removed.
