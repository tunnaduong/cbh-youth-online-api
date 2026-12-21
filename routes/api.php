<?php

use App\Http\Controllers\ActivityController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CallController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\ExamScoreController;
use App\Http\Controllers\TimetableController;
use App\Http\Controllers\ConfessionController;
use App\Http\Controllers\FeedbackController;
use App\Http\Controllers\FileUploadController;
use App\Http\Controllers\FollowController;
use App\Http\Controllers\ForgotPasswordController;
use App\Http\Controllers\ForumController;
use App\Http\Controllers\GameController;
use App\Http\Controllers\GameProxyController;
use App\Http\Controllers\CustomFrameController;
use App\Http\Controllers\CustomQuizController;
use App\Http\Controllers\QuizController;
use App\Http\Controllers\NameFontController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\PasskeyController;
use App\Http\Controllers\NotificationSettingsController;
use App\Http\Controllers\OnlineUserController;
use App\Http\Controllers\OtaController;
use App\Http\Controllers\PasswordResetController;
use App\Http\Controllers\PointsController;
use App\Http\Controllers\RecordingController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SEPayWebhookController;
use App\Http\Controllers\ShopController;
use App\Http\Controllers\StoryController;
use App\Http\Controllers\StudyMaterialCategoryController;
use App\Http\Controllers\StudyMaterialController;
use App\Http\Controllers\StudyMaterialRatingController;
use App\Http\Controllers\TopicsController;
use App\Http\Controllers\TwoFactorController;
use App\Http\Controllers\UserBlockController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserPointDeductionController;
use App\Http\Controllers\UserReportController;
use App\Http\Controllers\VerificationController;
use App\Http\Controllers\WalletController;
use App\Http\Controllers\UniversityController;
use App\Http\Controllers\YouthNewsController;
use App\Http\Controllers\DailyCheckinController;
use App\Http\Controllers\DeviceSessionController;
use App\Http\Controllers\PrintRequestController;
use App\Http\Controllers\WrappedController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
 * |--------------------------------------------------------------------------
 * | API Routes
 * |--------------------------------------------------------------------------
 * |
 * | Here is where you can register API routes for your application. These
 * | routes are loaded by the RouteServiceProvider and all of them will
 * | be assigned to the "api" middleware group. Make something great!
 * |
 */

Route::prefix('v1.0')->group(function () {
  // --- PUBLIC ROUTES ---
  // These routes are accessible to everyone, authenticated or not.

  // Home Route (optional auth so blocked users' posts can be hidden per viewer)
  Route::middleware('optional.auth')->get('/home', [ForumController::class, 'index']);

  // File and User Content (public read/avatar routes)
  Route::get('users/{username}/avatar', [UserController::class, 'getAvatar']);
  Route::get('users/{username}/cover', [UserController::class, 'getCoverPhoto']);
  Route::get('images/{path}', [\App\Http\Controllers\ImageVariantController::class, 'show'])
    ->where('path', '[A-Za-z0-9_-]+');

  // Share cards (og:image) for the web site's posts, profiles and pages
  Route::get('og/post/{id}', [\App\Http\Controllers\OgImageController::class, 'post'])->where('id', '[0-9]+');
  Route::get('og/profile/{username}', [\App\Http\Controllers\OgImageController::class, 'profile']);
  Route::get('og/page', [\App\Http\Controllers\OgImageController::class, 'page']);
  Route::get('/user-content/{id}', [FileUploadController::class, 'show']);

  // Authentication & Password Reset (rate-limited)
  Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:auth-register');
  Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:auth-login');
  Route::post('/login/oauth', [AuthController::class, 'loginWithProvider'])->middleware('throttle:auth-login');
  // Second step of a login for accounts with two-factor on. Guessing is
  // capped per account and per challenge in TwoFactorService; the throttle
  // here is only a coarse backstop.
  Route::post('/login/two-factor', [AuthController::class, 'loginTwoFactor'])->middleware('throttle:30,1');
  Route::post('/login/two-factor/resend', [AuthController::class, 'resendTwoFactorCode'])->middleware('throttle:30,1');
  // Two-factor by approval on a logged-in device: ask, then poll.
  Route::post('/login/two-factor/approval', [AuthController::class, 'startLoginApproval'])->middleware('throttle:10,1');
  Route::post('/login/two-factor/approval/status', [AuthController::class, 'loginApprovalStatus'])->middleware('throttle:60,1');
  // Passkey login: no password and no two-factor step.
  Route::post('/login/passkey/options', [AuthController::class, 'passkeyLoginOptions'])->middleware('throttle:30,1');
  Route::post('/login/passkey', [AuthController::class, 'passkeyLogin'])->middleware('throttle:30,1');
  Route::post('/login/passkey/redeem', [AuthController::class, 'redeemPasskeyLogin'])->middleware('throttle:30,1');

  // Name fonts hosted by this API: the list, and the .ttf files themselves
  // (served through Laravel so they carry CORS headers for the web).
  Route::get('/name-fonts', [NameFontController::class, 'index']);
  Route::get('/name-fonts/{file}', [NameFontController::class, 'show'])->where('file', '[A-Za-z0-9]+\.ttf');

  // Over-The-Air (OTA) Updates for mobile app (Expo Updates Protocol v1)
  Route::get('/ota/manifest', [OtaController::class, 'manifest']);
  Route::get('/ota/assets/{channel}/{runtimeVersion}/{updateId}/{path}', [OtaController::class, 'asset'])->where('path', '.*');
  Route::post('/oauth/exchange', [AuthController::class, 'exchangeOAuthCode']);
  Route::get('/oauth/callback', [AuthController::class, 'oauthCallback']);
  Route::post('/web-session/redeem', [AuthController::class, 'redeemWebHandoff'])->middleware('throttle:20,1');
  Route::post('/password/reset/verify', [ForgotPasswordController::class, 'reset'])->middleware('throttle:password-reset');
  Route::get('/email/verify/{verificationCode}', [VerificationController::class, 'verify']);
  Route::post('/password/reset', [ForgotPasswordController::class, 'sendResetLinkResponse'])->middleware('throttle:password-reset');
  Route::post('/password/email', [ForgotPasswordController::class, 'sendResetLinkEmail'])->middleware('throttle:password-reset');

  // Forum & Topic Browsing (optional auth: content from users blocked either
  // way relative to the viewer is dropped, guests see everything public)
  Route::middleware('optional.auth')->group(function () {
    Route::get('/forum/categories', [ForumController::class, 'getCategories']);
    Route::get('/forum/categories/{mainCategory}/subforums', [ForumController::class, 'getSubforums']);
    Route::get('/topics/pinned', [ForumController::class, 'getPinnedTopics']);
    Route::get('/topics/{id}/votes', [TopicsController::class, 'getVotes']);
    Route::get('/topics/{id}/comments', [TopicsController::class, 'getComments']);
    Route::get('/topics/{id}/related', [TopicsController::class, 'related']);
    Route::post('/topics/{id}/translate', [TopicsController::class, 'translate']);
    Route::get('/comments/{id}/votes', [TopicsController::class, 'getVotesForComment']);

    // Mention suggestions (accessible with optional auth)
    Route::get('/mention-suggestions', [TopicsController::class, 'mentionSuggestions']);
  });
  Route::get('/topics/sitemap', [TopicsController::class, 'getSitemapTopics']);
  Route::get('/topics/{id}/views', [TopicsController::class, 'getViews']);
  Route::post('/topics/{id}/views', [TopicsController::class, 'registerView']);
  Route::get('/post-url', [ForumController::class, 'getPostUrl']);

  // Universities (proxy to Cốc Cốc hoctap API)
  Route::get('/universities/options', [UniversityController::class, 'options']);
  Route::get('/universities/search', [UniversityController::class, 'search']);
  Route::get('/universities', [UniversityController::class, 'index']);

  // Class timetable demo (guests see this; vaolop.app format)
  Route::get('/timetable/demo', [TimetableController::class, 'demoSchedule']);

  // Exam score lookup (proxy to provincial Sở GD&ĐT sites, e.g. Ninh Bình)
  Route::middleware('throttle:30,1')->group(function () {
    Route::get('/exam-scores/ninh-binh-10/search', [ExamScoreController::class, 'grade10']);
    Route::get('/exam-scores/{source}/config', [ExamScoreController::class, 'config']);
    Route::get('/exam-scores/{source}/captcha', [ExamScoreController::class, 'captcha']);
    Route::post('/exam-scores/{source}/search', [ExamScoreController::class, 'search']);
  });

  // Games (browsing is public; starting/tracking a session requires auth, see below)
  Route::get('/games', [GameController::class, 'index']);
  Route::get('/games/random', [GameController::class, 'random']);
  Route::middleware('optional.auth')->group(function () {
    Route::get('/games/leaderboard', [GameController::class, 'leaderboard']);
    Route::get('/games/now-playing', [GameController::class, 'nowPlaying']);
    Route::get('/quiz/leaderboard', [QuizController::class, 'leaderboard']);
  });
  Route::get('/quiz/topics', [QuizController::class, 'topics']);
  Route::get('/quiz/{quizSetId}/preview', [QuizController::class, 'preview']);
  Route::get('/games/{slug}', [GameController::class, 'show']);

  // User Information
  Route::middleware('optional.auth')->group(function () {
    Route::get('/users/{username}/online-status', [UserController::class, 'getOnlineStatus']);
    Route::get('/users/top-active', [UserController::class, 'getTop8ActiveUsers']);
    Route::get('/users/ranking', [PointsController::class, 'getTopUsers']);
  });
  Route::get('/member-tiers', fn() => response()->json(\App\Models\AuthAccount::tiers()));

  // Search & Stories (optional auth so followers-only content stays visible to followers)
  Route::middleware('optional.auth')->group(function () {
    Route::get('search', [SearchController::class, 'search']);
    Route::get('search/suggestions', [SearchController::class, 'suggestions']);
    Route::get('stories', [StoryController::class, 'index']);
  });

  // Study Materials (public routes with optional auth to detect purchases)
  Route::match(['get', 'head'], '/study-materials/documents/view', [StudyMaterialController::class, 'viewDocument']);
  Route::middleware('optional.auth')->group(function () {
    Route::get('/study-materials', [StudyMaterialController::class, 'index']);
    Route::get('/study-materials/{id}', [StudyMaterialController::class, 'show']);
    Route::get('/study-materials/{id}/preview', [StudyMaterialController::class, 'getPreview']);
    Route::get('/users/{username}/study-materials', [StudyMaterialController::class, 'getUserMaterials']);
    Route::get('/study-materials/{id}/ratings', [StudyMaterialRatingController::class, 'getRatings']);
    Route::get('/study-material-categories', [StudyMaterialCategoryController::class, 'index']);
    Route::get('/study-material-categories/{id}', [StudyMaterialCategoryController::class, 'show']);
    Route::post('/study-materials/{id}/view', [StudyMaterialController::class, 'view']);
  });

  // Gift Shop (Public)
  Route::get('/shop/products', [ShopController::class, 'index']);
  Route::get('/shop/products/{id}', [ShopController::class, 'show']);
  Route::get('/shop/categories', [ShopController::class, 'categories']);

  // Webhook (public, no auth)
  Route::post('/webhooks/sepay', [SEPayWebhookController::class, 'handleWebhook']);

  // Push Notification VAPID Public Key (public endpoint)
  Route::get('/ads', [\App\Http\Controllers\AdSlotController::class, 'index']);
  Route::post('/ads/{id}/track', [\App\Http\Controllers\AdSlotController::class, 'track'])->middleware('throttle:120,1');
  Route::get('/notifications/vapid-public-key', [NotificationController::class, 'getVapidPublicKey']);

  // Public Chat (accessible to everyone, but can check auth if token provided)
  Route::middleware('optional.auth')->prefix('chat/public')->group(function () {
    Route::get('messages', [ChatController::class, 'getPublicChatMessages']);
    Route::post('messages', [ChatController::class, 'sendPublicMessage']);
    Route::get('participants', [ChatController::class, 'getPublicChatParticipants']);
    Route::get('media', [ChatController::class, 'getPublicChatMedia']);
  });

  // Group invite link preview (accessible to everyone — the web landing page needs
  // this before the visitor necessarily logs in; joining still requires auth below).
  Route::middleware('optional.auth')->get('chat/groups/invite/{token}', [ChatController::class, 'getGroupInvitePreview']);

  // In-app bug reports & suggestions (guests allowed, replaces the Google Form)
  Route::middleware(['optional.auth', 'throttle:feedback'])->post('/feedback', [FeedbackController::class, 'store']);

  // Confessions for CBH Youth Online Facebook page (guests allowed; logs auth user when signed in)
  Route::middleware(['optional.auth', 'throttle:confession'])->post('/confessions', [ConfessionController::class, 'store']);

  // Online Users (Public)
  Route::get('/online-users/stats', [OnlineUserController::class, 'getStats']);
  Route::get('/online-users/max', [OnlineUserController::class, 'getMaxOnline']);

  // --- OPTIONAL AUTHENTICATION ROUTES ---
  // These routes can be accessed by guests, but provide additional data for authenticated users.
  Route::middleware('optional.auth')->group(function () {
    Route::get('/wrapped', [WrappedController::class, 'show']);
    Route::get('/youth-news', [YouthNewsController::class, 'index']);

    // Recordings
    Route::get('/recordings', [RecordingController::class, 'index']);

    Route::get('/forum-data', function () {
      $user = auth()->user();

      $mainCategories = $user && $user->isStaff()
        ? \App\Models\ForumMainCategory::select('id', 'name', 'arrange')
          ->with([
            'subforums' => function ($query) {
              $query
                ->select('id', 'name', 'main_category_id', 'arrange')
                ->orderBy('arrange', 'asc');
            }
          ])
          ->orderBy('arrange', 'asc')
          ->get()
        : \App\Models\ForumMainCategory::select('id', 'name', 'arrange')
          ->with([
            'subforums' => function ($query) {
              $query
                ->select('id', 'name', 'main_category_id', 'arrange')
                ->orderBy('arrange', 'asc');
            }
          ])
          ->where('role_restriction', '!=', 'admin')
          ->orderBy('arrange', 'asc')
          ->get();

      return response()->json([
        'main_categories' => $mainCategories
      ]);
    });
    Route::get('/topics', [TopicsController::class, 'index']);
    Route::get('/topics/feed', [TopicsController::class, 'feed']);
    Route::get('/topics/{id}', [TopicsController::class, 'show']);
    Route::get('/comments/{commentId}/replies', [TopicsController::class, 'getReplies']);
    Route::get('/users/{username}/profile', [UserController::class, 'getProfile']);
    Route::get('/users/{username}/posts', [UserController::class, 'getUserPosts']);
    Route::get('/users/{username}/likes', [UserController::class, 'getUserLikes']);
    Route::get('/users/{username}/photos', [UserController::class, 'getUserPhotos']);
    Route::get('/users/{username}/videos', [UserController::class, 'getUserVideos']);
    Route::get('/forum/subforums', [ForumController::class, 'getSubforumsByRole']);
    Route::get('/forum/subforums/{subforum}/topics', [ForumController::class, 'getSubforumPosts']);
    Route::post('/online-users/track', [OnlineUserController::class, 'track']);
    Route::post('/online-status', [ActivityController::class, 'updateLastActivity']);
  });

  // --- AUTHENTICATION REQUIRED ROUTES ---
  // These routes require a valid Sanctum authentication token.
  Route::middleware(['auth:sanctum', 'not_banned', 'device_session'])->group(function () {
    // Game proxy ticket: ad-free game URL on game.chuyenbienhoa.com that loads/saves this player's progress
    Route::post('/games/{slug}/play-ticket', [GameProxyController::class, 'ticket']);

    // Class timetable, one per account, shared by the web and the app
    Route::get('/timetable', [TimetableController::class, 'show']);
    Route::put('/timetable', [TimetableController::class, 'update']);
    Route::delete('/timetable', [TimetableController::class, 'destroy']);
    Route::post('/timetable/ai-import', [TimetableController::class, 'aiImport'])->middleware('throttle:10,1');

    // User & Profile
    Route::get('/user', function (Request $request) {
      $user = $request->user()->load('profile');
      $userPoints = $user->getPoints();

      // Calculate user ranking
      $rank = \App\Models\AuthAccount::notStaff()
        ->where('points', '>', $userPoints)
        ->count() + 1;

      return response()->json([
        'id' => $user->id,
        'username' => $user->username,
        'email' => $user->email,
        'profile_name' => $user->profile->profile_name ?? null,
        'created_at' => $user->created_at,
        'updated_at' => $user->updated_at,
        'email_verified_at' => $user->email_verified_at ?? null,
        'verified' => $user->verified ?? false,
        'role' => $user->role ?? null,
        'total_points' => $userPoints,
        'rank' => $rank,
        'member_tier' => $user->getMemberTier(),
        'avatar_url' => $user->avatarUrl(),
        'cover_photo_url' => $user->profile->cover_photo ? $user->coverUrl() : null,
        'hide_email' => (bool) ($user->profile->hide_email ?? false),
      ]);
    });
    Route::get('/user/current-points', [UserController::class, 'getCurrentPoints']);
    Route::post('/points/gift', [PointsController::class, 'gift']);
    Route::post('/checkin', [DailyCheckinController::class, 'checkin']);
    Route::get('/checkin/status', [DailyCheckinController::class, 'status']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/web-session/handoff', [AuthController::class, 'createWebHandoff']);
    Route::post('/web-session/revoke', [AuthController::class, 'revokeWebHandoffs']);
    Route::post('/user/delete-account', [UserController::class, 'deleteAccount']);
    Route::post('/users/{username}/avatar', [UserController::class, 'updateAvatar']);
    Route::post('/users/{username}/cover', [UserController::class, 'updateCoverPhoto']);
    Route::put('/users/{username}/profile', [UserController::class, 'updateProfile']);
    // The member's own image as avatar / profile frame (Pro Plus).
    Route::post('/users/{username}/custom-frame', [CustomFrameController::class, 'store']);
    Route::delete('/users/{username}/custom-frame/{kind}', [CustomFrameController::class, 'destroy'])->where('kind', 'avatar|profile');
    Route::post('/password/change', [PasswordResetController::class, 'changePassword']);

    // Two-factor authentication settings
    Route::prefix('two-factor')->group(function () {
      Route::get('/', [TwoFactorController::class, 'status']);
      Route::post('/totp', [TwoFactorController::class, 'setupTotp']);
      Route::post('/email', [TwoFactorController::class, 'setupEmail']);
      Route::post('/device', [TwoFactorController::class, 'setupDevice']);
      // Logins waiting to be approved on this device
      Route::get('/approvals', [TwoFactorController::class, 'approvals']);
      Route::post('/approvals/{id}', [TwoFactorController::class, 'respondToApproval']);
      Route::post('/email/send', [TwoFactorController::class, 'sendEmailCode']);
      Route::post('/confirm', [TwoFactorController::class, 'confirm']);
      Route::post('/disable', [TwoFactorController::class, 'disable']);
      Route::post('/recovery-codes', [TwoFactorController::class, 'regenerateRecoveryCodes']);
      Route::delete('/trusted-devices', [TwoFactorController::class, 'forgetTrustedDevices']);
      Route::put('/social-login', [TwoFactorController::class, 'setSocialLogin']);
    });

    // Passkeys the account can log in with
    Route::get('/passkeys', [PasskeyController::class, 'index']);
    Route::post('/passkeys/options', [PasskeyController::class, 'options']);
    Route::post('/passkeys', [PasskeyController::class, 'store']);
    Route::delete('/passkeys/{id}', [PasskeyController::class, 'destroy'])->whereNumber('id');

    // Logged-in devices (one per Sanctum token)
    Route::get('/sessions', [DeviceSessionController::class, 'index']);
    Route::delete('/sessions', [DeviceSessionController::class, 'destroyOthers']);
    Route::delete('/sessions/{id}', [DeviceSessionController::class, 'destroy'])->whereNumber('id');
    Route::post('/email/resend-verification', [VerificationController::class, 'resend']);
    Route::post('/users/{username}/follow', [FollowController::class, 'follow']);
    Route::delete('/users/{username}/unfollow', [FollowController::class, 'unfollow']);

    // Quiz (AI-generated question sets)
    Route::post('/quiz/start', [QuizController::class, 'start'])->middleware('throttle:quiz-generate');
    Route::post('/quiz/custom', [CustomQuizController::class, 'store']);
    Route::post('/quiz/{quizSetId}/join', [QuizController::class, 'join']);
    Route::post('/quiz/{quizSetId}/restart', [QuizController::class, 'restart']);
    Route::post('/quiz/{quizSetId}/answer', [QuizController::class, 'answer']);
    Route::post('/quiz/{quizSetId}/submit', [QuizController::class, 'submit']);

    // Game play sessions (XP tracking)
    Route::post('/games/{slug}/sessions', [GameController::class, 'startSession']);
    Route::post('/games/sessions/{sessionId}/heartbeat', [GameController::class, 'heartbeat']);
    Route::post('/games/sessions/{sessionId}/end', [GameController::class, 'endSession']);

    // Notification Settings
    Route::get('/notification-settings', [NotificationSettingsController::class, 'getSettings']);
    Route::put('/notification-settings', [NotificationSettingsController::class, 'updateSettings']);

    // Notifications
    Route::prefix('notifications')->group(function () {
      Route::get('/', [NotificationController::class, 'index']);
      Route::get('/unread-count', [NotificationController::class, 'getUnreadCount']);
      Route::post('/{id}/read', [NotificationController::class, 'markAsRead']);
      Route::post('/read-all', [NotificationController::class, 'markAllAsRead']);
      Route::post('/seen', [NotificationController::class, 'markAllAsSeen']);

      // Push notification subscriptions (must be before /{id} route to avoid route conflict)
      Route::post('/subscribe', [NotificationController::class, 'subscribe']);
      Route::delete('/unsubscribe', [NotificationController::class, 'unsubscribe']);
      Route::get('/subscriptions', [NotificationController::class, 'getSubscriptions']);

      // Expo push token registration
      Route::prefix('expo')->group(function () {
        Route::post('/register', [NotificationController::class, 'registerExpoPushToken']);
        Route::delete('/unregister', [NotificationController::class, 'unregisterExpoPushToken']);
        Route::get('/tokens', [NotificationController::class, 'getExpoPushTokens']);
      });

      // iOS VoIP (PushKit) token: incoming calls ring through CallKit
      Route::prefix('voip')->group(function () {
        Route::post('/register', [NotificationController::class, 'registerVoipPushToken']);
        Route::delete('/unregister', [NotificationController::class, 'unregisterVoipPushToken']);
      });

      // Delete notification (must be after specific routes like /unsubscribe)
      Route::delete('/{id}', [NotificationController::class, 'destroy']);
    });

    // Topics & Content
    Route::post('/topics', [TopicsController::class, 'store']);
    Route::post('/topics/preview', [TopicsController::class, 'previewMarkdown']);
    Route::post('/topics/{id}/votes', [TopicsController::class, 'registerVote']);
    Route::get('/user/saved-topics', [TopicsController::class, 'getSavedTopics']);
    Route::post('/user/saved-topics', [TopicsController::class, 'saveTopicForUser']);
    Route::delete('/user/saved-topics/{id}', [TopicsController::class, 'destroySavedTopic']);
    Route::post('/user/hidden-topics', [TopicsController::class, 'hideTopicForUser']);
    Route::delete('/user/hidden-topics/{id}', [TopicsController::class, 'unhideTopicForUser']);
    Route::get('/user/archived-topics', [TopicsController::class, 'getArchivedTopics']);
    Route::post('/topics/{id}/archive', [TopicsController::class, 'archiveTopic']);
    Route::delete('/topics/{id}/archive', [TopicsController::class, 'unarchiveTopic']);
    Route::post('/upload', [FileUploadController::class, 'upload']);
    Route::delete('/user-content/{id}', [FileUploadController::class, 'destroy']);
    Route::delete('/topics/{id}', [TopicsController::class, 'destroyTopic']);
    Route::put('/topics/{id}', [TopicsController::class, 'update']);
    Route::delete('/topics/{id}/votes', [TopicsController::class, 'destroyTopicVote']);

    // Comments
    Route::post('/topics/{id}/comments', [TopicsController::class, 'addComment']);
    Route::put('/comments/{id}', [TopicsController::class, 'updateComment']);
    Route::delete('/comments/{id}', [TopicsController::class, 'destroyComment']);
    Route::post('/comments/{id}/votes', [TopicsController::class, 'voteOnComment']);
    Route::delete('/comments/{id}/votes', [TopicsController::class, 'destroyCommentVote']);

    // GIF picker proxy (GIPHY)
    Route::middleware('throttle:60,1')->prefix('gifs')->group(function () {
      Route::get('/trending', [\App\Http\Controllers\GifController::class, 'trending']);
      Route::get('/search', [\App\Http\Controllers\GifController::class, 'search']);
    });

    // Activity Feed
    Route::prefix('activities')->group(function () {
      Route::get('/', [ActivityController::class, 'getActivities']);
      Route::get('/liked', [ActivityController::class, 'getLikedPosts']);
      Route::get('/commented', [ActivityController::class, 'getCommentedPosts']);
      Route::get('/posts', [ActivityController::class, 'getCreatedPosts']);
    });

    // Student / class violation reports from the app's "Báo cáo vi phạm" flow
    Route::post('/violation-reports', [\App\Http\Controllers\ViolationReportController::class, 'store']);

    // User Reports
    Route::prefix('reports')->group(function () {
      Route::post('/', [UserReportController::class, 'store']);
      Route::middleware('role:admin')->group(function () {
        Route::get('/', [UserReportController::class, 'index']);
        Route::get('/stats', [UserReportController::class, 'getStats']);
        Route::post('/{report}/review', [UserReportController::class, 'review']);
        Route::delete('/{report}', [UserReportController::class, 'destroy']);
      });
    });

    // Own feedback history
    Route::get('/feedback/mine', [FeedbackController::class, 'mine']);

    // User Blocking
    Route::post('/users/block', [UserBlockController::class, 'store']);
    Route::post('/users/unblock', [UserBlockController::class, 'destroy']);
    Route::get('/users/blocked', [UserBlockController::class, 'index']);

    // Stories
    Route::post('stories', [StoryController::class, 'store']);
    Route::get('stories/archive', [StoryController::class, 'getArchive']);  // Must be before stories/{story}
    Route::get('stories/{story}', [StoryController::class, 'show']);
    Route::delete('stories/{story}', [StoryController::class, 'destroy']);
    Route::post('stories/{story}/view', [StoryController::class, 'markAsViewed']);
    Route::post('stories/{story}/react', [StoryController::class, 'react']);
    Route::delete('stories/{story}/react', [StoryController::class, 'removeReaction']);
    Route::post('stories/{story}/reply', [StoryController::class, 'reply']);
    Route::get('stories/{story}/viewers', [StoryController::class, 'getViewers']);

    // Chat
    Route::prefix('chat')->group(function () {
      Route::get('conversations', [ChatController::class, 'getConversations']);
      Route::get('conversations/{conversationId}/messages', [ChatController::class, 'getMessages']);
      Route::get('conversations/{conversationId}/media', [ChatController::class, 'getConversationMedia']);
      Route::post('conversations', [ChatController::class, 'createPrivateConversation']);
      Route::post('conversations/{conversationId}/messages', [ChatController::class, 'sendMessage']);
      Route::post('conversations/{conversationId}/read', [ChatController::class, 'markAsRead']);
      Route::post('conversations/{conversationId}/delivered', [ChatController::class, 'markAsDelivered']);
      Route::get('conversations/{conversationId}/settings', [ChatController::class, 'getConversationSettings']);
      Route::put('conversations/{conversationId}/settings', [ChatController::class, 'updateConversationSettings']);
      Route::delete('conversations/{conversationId}', [ChatController::class, 'deleteConversationForMe']);
      Route::delete('messages/{messageId}', [ChatController::class, 'deleteMessage']);
      Route::put('messages/{messageId}', [ChatController::class, 'editMessage']);
      Route::post('messages/{messageId}/recall', [ChatController::class, 'recallMessage']);
      Route::post('messages/{messageId}/reactions', [ChatController::class, 'reactToMessage']);
      Route::delete('messages/{messageId}/reactions', [ChatController::class, 'removeMessageReaction']);
      Route::post('messages/{messageId}/forward', [ChatController::class, 'forwardMessage']);
      Route::post('share/topic', [ChatController::class, 'sharePost']);
      Route::post('groups', [ChatController::class, 'createGroupConversation']);
      Route::get('groups/{conversationId}', [ChatController::class, 'getGroupDetails']);
      Route::get('groups/{conversationId}/seen', [ChatController::class, 'getGroupSeenReceipts']);
      Route::put('groups/{conversationId}', [ChatController::class, 'updateGroupConversation']);
      Route::put('groups/{conversationId}/permissions', [ChatController::class, 'updateGroupPermissions']);
      Route::delete('groups/{conversationId}', [ChatController::class, 'deleteGroupConversation']);
      Route::post('groups/{conversationId}/avatar', [ChatController::class, 'updateGroupAvatar']);
      Route::post('groups/{conversationId}/participants', [ChatController::class, 'addGroupParticipants']);
      Route::delete('groups/{conversationId}/participants/{userId}', [ChatController::class, 'removeGroupParticipant']);
      Route::post('groups/{conversationId}/leave', [ChatController::class, 'leaveGroupConversation']);
      Route::post('groups/{conversationId}/deputies', [ChatController::class, 'addGroupDeputy']);
      Route::delete('groups/{conversationId}/deputies/{userId}', [ChatController::class, 'removeGroupDeputy']);
      Route::post('groups/{conversationId}/transfer-ownership', [ChatController::class, 'transferGroupOwnership']);
      Route::get('groups/{conversationId}/invite-link', [ChatController::class, 'getGroupInviteLink']);
      Route::post('groups/{conversationId}/invite-link/regenerate', [ChatController::class, 'regenerateGroupInviteLink']);
      Route::post('groups/invite/{token}/join', [ChatController::class, 'joinGroupViaInvite']);
      Route::get('search/users', [ChatController::class, 'searchUserForChat']);
      Route::get('search/user-suggestions', [ChatController::class, 'searchUserSuggestions']);
      Route::get('conversations/{conversationId}/mention-suggestions', [ChatController::class, 'mentionSuggestions']);
      Route::get('conversations/{conversationId}/background', [ChatController::class, 'getConversationBackground']);
      Route::post('conversations/{conversationId}/background', [ChatController::class, 'uploadConversationBackground']);
      Route::post('conversations/{conversationId}/background/select', [ChatController::class, 'selectConversationBackground']);
      Route::delete('conversations/{conversationId}/background', [ChatController::class, 'resetConversationBackground']);

      // WebRTC Voice & Video Calls (exempt from 60/min api throttle due to trickle ICE bursts)
      Route::withoutMiddleware(['throttle:api'])->middleware(['throttle:calls'])->group(function () {
        Route::get('ice-servers', [CallController::class, 'iceServers']);
        Route::get('calls/ice-servers', [CallController::class, 'iceServers']);
        Route::get('calls/active', [CallController::class, 'activeCall']);
        Route::post('conversations/{conversationId}/call/initiate', [CallController::class, 'initiate']);
        Route::post('calls/{id}/answer', [CallController::class, 'answer']);
        Route::post('calls/{id}/reject', [CallController::class, 'reject']);
        Route::post('calls/{id}/end', [CallController::class, 'end']);
        Route::post('calls/{id}/signal', [CallController::class, 'signal']);
      });
    });

    // Study Materials
    Route::post('/study-materials', [StudyMaterialController::class, 'store']);
    Route::put('/study-materials/{id}', [StudyMaterialController::class, 'update']);
    Route::delete('/study-materials/{id}', [StudyMaterialController::class, 'destroy']);
    Route::post('/study-materials/{id}/purchase', [StudyMaterialController::class, 'purchase']);
    Route::get('/study-materials/{id}/download', [StudyMaterialController::class, 'download']);

    // Study Material Categories (admin only)
    Route::middleware('role:admin')->group(function () {
      Route::post('/study-material-categories', [StudyMaterialCategoryController::class, 'store']);
      Route::put('/study-material-categories/{id}', [StudyMaterialCategoryController::class, 'update']);
      Route::delete('/study-material-categories/{id}', [StudyMaterialCategoryController::class, 'destroy']);
    });

    // Study Material Ratings
    Route::post('/study-materials/{id}/ratings', [StudyMaterialRatingController::class, 'store']);
    Route::put('/ratings/{id}', [StudyMaterialRatingController::class, 'update']);
    Route::delete('/ratings/{id}', [StudyMaterialRatingController::class, 'destroy']);

    // Print Requests
    Route::get('/print-requests', [PrintRequestController::class, 'index']);
    Route::post('/print-requests', [PrintRequestController::class, 'store']);
    Route::get('/print-requests/{printRequest}', [PrintRequestController::class, 'show']);
    Route::put('/print-requests/{printRequest}', [PrintRequestController::class, 'update']);
    Route::post('/print-requests/{printRequest}/cancel', [PrintRequestController::class, 'cancel']);

    // Gift Shop Order
    Route::post('/shop/orders', [ShopController::class, 'storeOrder']);
    Route::get('/shop/my-orders', [ShopController::class, 'myOrders']);
    Route::get('/shop/orders/{id}/payment-status', [ShopController::class, 'paymentStatus']);
    Route::post('/shop/orders/{id}/cancel', [ShopController::class, 'cancelOrder']);
    Route::post('/shop/products/{id}/contact', [ShopController::class, 'contactShop']);
    Route::get('/shop/support/status', [ShopController::class, 'supportStatus']);
    Route::post('/shop/support/open', [ShopController::class, 'openSupport']);
    Route::put('/shop/support/{conversationId}/ai', [ShopController::class, 'setSupportAi'])->whereNumber('conversationId');
    Route::post('/shop/support/messages/{messageId}/order', [ShopController::class, 'confirmChatOrder'])->whereNumber('messageId');
    Route::get('/shop/cart', [ShopController::class, 'cart']);
    Route::put('/shop/cart', [ShopController::class, 'replaceCart']);

    // Student Verification (eKYC)
    Route::post('/student-verification', [\App\Http\Controllers\StudentVerificationController::class, 'submit']);
    Route::get('/student-verification/status', [\App\Http\Controllers\StudentVerificationController::class, 'status']);

    // Wallet
    Route::get('/wallet/balance', [WalletController::class, 'getBalance']);
    Route::get('/wallet/transactions', [WalletController::class, 'getTransactions']);
    Route::post('/wallet/deposit-request', [WalletController::class, 'createDepositRequest']);
    Route::post('/wallet/withdrawal-request', [WalletController::class, 'requestWithdrawal']);
    Route::get('/wallet/withdrawal-requests', [WalletController::class, 'getWithdrawalRequests']);
    Route::post('/wallet/withdrawal-requests/{id}/cancel', [WalletController::class, 'cancelWithdrawalRequest']);
    Route::get('/wallet/withdrawal-history', [WalletController::class, 'getWithdrawalHistory']);

    // Admin routes
    Route::middleware('role:admin')->group(function () {
      Route::put('/admin/topics/{id}/hide-from-latest', [\App\Http\Controllers\Admin\TopicModerationController::class, 'toggleHideFromLatest']);
    });

    Route::middleware('role:admin')->group(function () {
      Route::get('/admin/withdrawal-requests/pending', [AdminController::class, 'getPendingWithdrawals']);
      Route::post('/admin/withdrawal-requests/{id}/approve', [AdminController::class, 'approveWithdrawal']);
      Route::post('/admin/withdrawal-requests/{id}/reject', [AdminController::class, 'rejectWithdrawal']);
      Route::post('/admin/users/{id}/ban', [AdminController::class, 'banUser']);
      Route::post('/admin/users/{id}/unban', [AdminController::class, 'unbanUser']);
    });

    // Admin panel: audit log (read-only, except an entry's status)
    Route::middleware('role:admin')->prefix('admin')->controller(\App\Http\Controllers\Admin\AuditLogController::class)->group(function () {
      Route::get('/audit-logs', 'index');
      Route::get('/audit-logs/action-types', 'actionTypes');
      Route::patch('/audit-logs/{id}', 'updateStatus')->whereNumber('id');
    });

    // Admin: warn the author of a post / comment / chat message / story, or
    // remove it (Admin\ContentModerationController).
    Route::middleware('role:admin')->prefix('admin/moderation-actions')->controller(\App\Http\Controllers\Admin\ContentModerationController::class)->group(function () {
      Route::post('/warn', 'warn');
      Route::post('/remove', 'remove');
    });

    // Admin: student / class violation reports
    Route::middleware('role:admin')->prefix('admin/violation-reports')->controller(\App\Http\Controllers\ViolationReportController::class)->group(function () {
      Route::get('/', 'index');
      Route::post('/{id}/review', 'review');
      Route::delete('/{id}', 'destroy');
    });

    // Admin panel (Next.js /admin)
    Route::middleware('role:admin')->prefix('admin')->controller(\App\Http\Controllers\Admin\AdminPanelController::class)->group(function () {
      Route::get('/overview', 'overview');

      Route::get('/topics', 'topics');
      Route::patch('/topics/{id}', 'updateTopic');
      Route::delete('/topics/{id}', 'deleteTopic');

      Route::get('/forum/categories', [\App\Http\Controllers\Admin\ForumCategoryController::class, 'index']);
      Route::post('/forum/categories', [\App\Http\Controllers\Admin\ForumCategoryController::class, 'store']);
      Route::put('/forum/categories/{category}', [\App\Http\Controllers\Admin\ForumCategoryController::class, 'update']);
      Route::delete('/forum/categories/{category}', [\App\Http\Controllers\Admin\ForumCategoryController::class, 'destroy']);

      Route::get('/forum/subforums', [\App\Http\Controllers\Admin\ForumSubforumController::class, 'index']);
      Route::post('/forum/subforums', [\App\Http\Controllers\Admin\ForumSubforumController::class, 'store']);
      Route::put('/forum/subforums/{subforum}', [\App\Http\Controllers\Admin\ForumSubforumController::class, 'update']);
      Route::delete('/forum/subforums/{subforum}', [\App\Http\Controllers\Admin\ForumSubforumController::class, 'destroy']);

      Route::get('/comments', 'comments');
      Route::delete('/comments/{id}', 'deleteComment');

      Route::get('/users', 'users');
      Route::post('/users', 'createUser');
      Route::post('/users/{id}/impersonate', 'impersonateUser');
      Route::patch('/users/{id}', 'updateUser');
      Route::post('/users/{id}/reset-password', 'resetUserPassword');
      Route::post('/users/{id}/reset-two-factor', 'resetUserTwoFactor');
      Route::delete('/users/{id}/custom-frames/{kind}', [CustomFrameController::class, 'adminDestroy'])->where('kind', 'avatar|profile');
      Route::delete('/users/{id}', 'deleteUser');

      Route::get('/pending-deposits', 'pendingDeposits');
      Route::post('/pending-deposits/{id}/approve', 'approveDeposit');
      Route::post('/pending-deposits/{id}/expire', 'expireDeposit');
      Route::delete('/pending-deposits/{id}', 'deleteDeposit');

      Route::get('/withdrawal-requests', 'withdrawals');
      Route::delete('/withdrawal-requests/{id}', 'deleteWithdrawal');

      Route::get('/shop/categories', 'shopCategories');
      Route::post('/shop/categories', 'saveShopCategory');
      Route::put('/shop/categories/{id}', 'saveShopCategory');
      Route::delete('/shop/categories/{id}', 'deleteShopCategory');

      Route::get('/shop/products', 'shopProducts');
      Route::post('/shop/products', 'saveShopProduct');
      Route::put('/shop/products/{id}', 'saveShopProduct');
      Route::delete('/shop/products/{id}', 'deleteShopProduct');

      Route::get('/shop/orders', 'shopOrders');
      Route::patch('/shop/orders/{id}', 'updateShopOrder');
      Route::delete('/shop/orders/{id}', 'deleteShopOrder');

      Route::get('/student-verifications', [\App\Http\Controllers\StudentVerificationController::class, 'adminIndex']);
      Route::post('/student-verifications/{id}/approve', [\App\Http\Controllers\StudentVerificationController::class, 'adminApprove']);
      Route::post('/student-verifications/{id}/reject', [\App\Http\Controllers\StudentVerificationController::class, 'adminReject']);
      Route::post('/student-verifications/revoke/{userId}', [\App\Http\Controllers\StudentVerificationController::class, 'adminRevoke']);
      Route::delete('/student-verifications/{id}', [\App\Http\Controllers\StudentVerificationController::class, 'adminDestroy']);

      // AI moderation queue - content the moderation bot flagged for a human.
      Route::get('/moderation', [\App\Http\Controllers\Admin\ModerationController::class, 'index']);
      Route::get('/moderation/stats', [\App\Http\Controllers\Admin\ModerationController::class, 'stats']);
      Route::post('/moderation/{id}/approve', [\App\Http\Controllers\Admin\ModerationController::class, 'approve']);
      Route::post('/moderation/{id}/reject', [\App\Http\Controllers\Admin\ModerationController::class, 'reject']);
      Route::delete('/moderation/{id}', [\App\Http\Controllers\Admin\ModerationController::class, 'destroy']);

      // In-app feedback (bug reports & suggestions)
      Route::get('/feedback', [FeedbackController::class, 'adminIndex']);
      Route::get('/feedback/stats', [FeedbackController::class, 'adminStats']);
      Route::patch('/feedback/{id}', [FeedbackController::class, 'adminUpdate']);
      Route::delete('/feedback/{id}', [FeedbackController::class, 'adminDestroy']);

      // Confessions moderation (review, assign #CBHCFS number, auto-publish/schedule to Facebook page)
      Route::get('/confessions', [ConfessionController::class, 'adminIndex']);
      Route::get('/confessions/stats', [ConfessionController::class, 'adminStats']);
      Route::get('/confessions/settings', [ConfessionController::class, 'adminGetSettings']);
      Route::put('/confessions/settings', [ConfessionController::class, 'adminUpdateSettings']);
      Route::post('/confessions/settings/reset', [ConfessionController::class, 'adminResetSettings']);
      Route::post('/confessions/publish-batch', [ConfessionController::class, 'adminPublishBatchToFacebook']);
      Route::patch('/confessions/{id}', [ConfessionController::class, 'adminUpdate']);
      Route::post('/confessions/{id}/approve', [ConfessionController::class, 'adminApprove']);
      Route::post('/confessions/{id}/schedule', [ConfessionController::class, 'adminSchedule']);
      Route::post('/confessions/{id}/publish-facebook', [ConfessionController::class, 'adminPublishToFacebook']);
      Route::post('/confessions/{id}/mark-posted', [ConfessionController::class, 'adminMarkPosted']);
      Route::delete('/confessions/{id}', [ConfessionController::class, 'adminDestroy']);

      Route::get('/study-materials', 'studyMaterials');
      Route::patch('/study-materials/{id}', 'updateStudyMaterial');
      Route::delete('/study-materials/{id}', 'deleteStudyMaterial');

      // Print Requests
      Route::get('/print-requests', [\App\Http\Controllers\Admin\PrintRequestController::class, 'index']);
      Route::get('/print-requests/{printRequest}', [\App\Http\Controllers\Admin\PrintRequestController::class, 'show']);
      Route::get('/print-requests/{printRequest}/file', [\App\Http\Controllers\Admin\PrintRequestController::class, 'file']);
      Route::put('/print-requests/{printRequest}/status', [\App\Http\Controllers\Admin\PrintRequestController::class, 'updateStatus']);
      Route::post('/print-requests/{printRequest}/assign', [\App\Http\Controllers\Admin\PrintRequestController::class, 'assignStaff']);
      Route::delete('/print-requests/{printRequest}', [\App\Http\Controllers\Admin\PrintRequestController::class, 'destroy']);

      Route::get('/broadcasts', 'broadcasts');
      Route::get('/broadcasts/audience', 'broadcastAudience');
      Route::post('/broadcasts', 'sendBroadcast');
      Route::delete('/broadcasts/{id}', 'deleteBroadcast');

      Route::get('/conversations', 'conversations');
      Route::get('/conversations/{id}/messages', 'conversationMessages');
      Route::delete('/conversations/{id}', 'deleteConversation');
      Route::get('/messages/search', 'searchMessages');
      Route::get('/messages/access-logs', 'messageAccessLogs');
      Route::delete('/messages/{id}', 'deleteMessage');

      // Ad slots (web /admin/ads)
      Route::get('/ads', [\App\Http\Controllers\AdSlotController::class, 'adminIndex']);
      Route::post('/ads', [\App\Http\Controllers\AdSlotController::class, 'adminSave']);
      Route::put('/ads/{id}', [\App\Http\Controllers\AdSlotController::class, 'adminSave']);
      Route::delete('/ads/{id}', [\App\Http\Controllers\AdSlotController::class, 'adminDestroy']);

      // Mobile app launcher icon management & forced OTA auto-updates
      Route::post('/app-icon', [\App\Http\Controllers\AppConfigController::class, 'updateAppIcon']);
      Route::post('/app-ota', [\App\Http\Controllers\AppConfigController::class, 'updateAppOta']);
    });

    // SePay Webhook
    Route::post('/hooks/sepay-payment', [\SePay\SePay\Http\Controllers\SePayController::class, 'webhook']);
  });

  // App dynamic configuration & seasonal launcher icon directives
  Route::get('/app/config', [\App\Http\Controllers\AppConfigController::class, 'index']);
  Route::post('/admin/app-icon', [\App\Http\Controllers\AppConfigController::class, 'updateAppIcon']);
  Route::post('/admin/app-ota', [\App\Http\Controllers\AppConfigController::class, 'updateAppOta']);

  // OTA Deployment & Rollback (handles bearer token OTA_DEPLOY_TOKEN or role:admin)
  Route::post('/admin/ota/publish', [OtaController::class, 'publish']);
  Route::post('/admin/ota/rollback', [OtaController::class, 'rollback']);
  Route::get('/admin/ota/history', [OtaController::class, 'history']);
});

// Top-level OTA fallbacks in case client requests /ota/... without /v1.0 prefix
Route::get('/ota/manifest', [OtaController::class, 'manifest']);
Route::get('/ota/assets/{channel}/{runtimeVersion}/{updateId}/{path}', [OtaController::class, 'asset'])->where('path', '.*');
