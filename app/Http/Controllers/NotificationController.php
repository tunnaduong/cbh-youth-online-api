<?php

namespace App\Http\Controllers;

use App\Models\ExpoPushToken;
use App\Models\VoipPushToken;
use App\Models\Notification;
use App\Models\NotificationSubscription;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use App\Services\ProfileThemeService;

/**
 * Handles notification-related API requests.
 */
class NotificationController extends Controller
{
  /**
   * Get all notifications for the authenticated user.
   *
   * @param  \Illuminate\Http\Request  $request
   * @return \Illuminate\Http\JsonResponse
   */
  public function index(Request $request)
  {
    $user = Auth::user();

    $query = Notification::where('user_id', $user->id)
      ->with(['actor.profile', 'notifiable'])
      ->orderBy('created_at', 'desc');

    // Notifications created before a block (or by someone who blocked the
    // viewer since) must not keep surfacing that person.
    $this->excludeBlockedActors($query, (int) $user->id);

    // Filter by type if provided
    if ($request->has('type')) {
      $query->where('type', $request->type);
    }

    // Filter by read status if provided
    if ($request->has('read')) {
      if ($request->read === 'true' || $request->read === 1) {
        $query->read();
      } elseif ($request->read === 'false' || $request->read === 0) {
        $query->unread();
      }
    } else {
      // Default: show all
    }

    // Pagination
    $perPage = $request->get('per_page', 20);
    $perPage = min($perPage, 100);  // Limit max per page
    $notifications = $query->paginate($perPage);

    $notifications->getCollection()->transform(function ($notification) {
      return $this->formatNotification($notification);
    });

    return response()->json([
      'notifications' => $notifications->items(),
      'pagination' => [
        'current_page' => $notifications->currentPage(),
        'last_page' => $notifications->lastPage(),
        'per_page' => $notifications->perPage(),
        'total' => $notifications->total(),
      ],
    ]);
  }

  /**
   * Get the count of unread notifications.
   *
   * @return \Illuminate\Http\JsonResponse
   */
  public function getUnreadCount()
  {
    $user = Auth::user();

    $query = Notification::where('user_id', $user->id)->unread();
    $this->excludeBlockedActors($query, (int) $user->id);
    $count = $query->count();

    // `unseen_count`: unread ones that arrived since the user last opened the
    // notifications tab (`POST /notifications/seen`) - what the app's bell
    // badge shows. `unread_count` is unchanged for older clients / the web.
    $unseen = $count;
    if (self::hasSeenColumn()) {
      $unseenQuery = Notification::where('user_id', $user->id)->unread()->whereNull('seen_at');
      $this->excludeBlockedActors($unseenQuery, (int) $user->id);
      $unseen = $unseenQuery->count();
    }

    return response()->json([
      'unread_count' => $count,
      'unseen_count' => $unseen,
    ]);
  }

  /**
   * The user opened the notifications tab: clear the bell badge without
   * marking anything read (each notification stays unread until opened or
   * "mark all as read").
   *
   * @return \Illuminate\Http\JsonResponse
   */
  public function markAllAsSeen()
  {
    $user = Auth::user();

    $updated = 0;
    if (self::hasSeenColumn()) {
      $updated = Notification::where('user_id', $user->id)
        ->whereNull('seen_at')
        ->update(['seen_at' => now()]);
    }

    return response()->json([
      'message' => 'All notifications marked as seen',
      'updated_count' => $updated,
    ]);
  }

  /** `seen_at` exists only once the 2026_12_02_000003 migration has run. */
  private static function hasSeenColumn(): bool
  {
    static $has = null;
    if ($has === null) {
      try {
        $has = \Illuminate\Support\Facades\Schema::hasColumn('cyo_notifications', 'seen_at');
      } catch (\Throwable $e) {
        $has = false;
      }
    }
    return $has;
  }

  /**
   * Drop notifications whose actor is blocked either way relative to the
   * viewer. Actor-less (system) notifications are kept.
   *
   * @param  \Illuminate\Database\Eloquent\Builder  $query
   * @param  int  $viewerId
   * @return void
   */
  private function excludeBlockedActors($query, int $viewerId): void
  {
    $hidden = \App\Support\UserBlocks::eitherWayIds($viewerId);
    if (empty($hidden)) {
      return;
    }

    $query->where(function ($q) use ($hidden) {
      $q->whereNull('actor_id')->orWhereNotIn('actor_id', $hidden);
    });
  }

  /**
   * Get VAPID public key for push notifications.
   *
   * @return \Illuminate\Http\JsonResponse
   */
  public function getVapidPublicKey()
  {
    $publicKey = config('services.vapid.public_key');

    return response()->json([
      'public_key' => $publicKey,
    ]);
  }

  /**
   * Mark a specific notification as read.
   *
   * @param  int  $id
   * @return \Illuminate\Http\JsonResponse
   */
  public function markAsRead($id)
  {
    $user = Auth::user();

    $notification = Notification::where('id', $id)
      ->where('user_id', $user->id)
      ->firstOrFail();

    $notification->markAsRead();

    return response()->json([
      'message' => 'Notification marked as read',
      'notification' => $this->formatNotification($notification),
    ]);
  }

  /**
   * Mark all notifications as read for the authenticated user.
   *
   * @return \Illuminate\Http\JsonResponse
   */
  public function markAllAsRead()
  {
    $user = Auth::user();

    $updated = Notification::where('user_id', $user->id)
      ->whereNull('read_at')
      ->update(['read_at' => now()]);

    return response()->json([
      'message' => 'All notifications marked as read',
      'updated_count' => $updated,
    ]);
  }

  /**
   * Delete a specific notification.
   *
   * @param  int  $id
   * @return \Illuminate\Http\JsonResponse
   */
  public function destroy($id)
  {
    $user = Auth::user();

    $notification = Notification::where('id', $id)
      ->where('user_id', $user->id)
      ->firstOrFail();

    $notification->delete();

    return response()->json([
      'message' => 'Notification deleted',
    ]);
  }

  /**
   * Subscribe to push notifications.
   *
   * @param  \Illuminate\Http\Request  $request
   * @return \Illuminate\Http\JsonResponse
   */
  public function subscribe(Request $request)
  {
    Log::info('Push subscription request received', [
      'request_data' => $request->all(),
    ]);

    $request->validate([
      'endpoint' => 'required|string|url',
      'keys' => 'required|array',
      'keys.p256dh' => 'required|string',
      'keys.auth' => 'required|string',
      'expirationTime' => 'nullable|integer',
    ]);

    $user = Auth::user();

    if (!$user) {
      Log::warning('Push subscription request without authenticated user');
      return response()->json([
        'message' => 'Unauthorized',
      ], 401);
    }

    Log::info('Saving push subscription', [
      'user_id' => $user->id,
      'endpoint' => $request->endpoint,
    ]);

    try {
      $expiresAt = null;
      if ($request->has('expirationTime') && $request->expirationTime) {
        $expiresAt = now()->addSeconds($request->expirationTime);
      }

      // Check if subscription already exists for this user and endpoint
      // This prevents duplicates from race conditions
      $existingSubscription = NotificationSubscription::where('user_id', $user->id)
        ->where('endpoint', $request->endpoint)
        ->first();

      $isUpdate = $existingSubscription !== null;

      // Cleanup old subscriptions for this user (keep only the latest 3 subscriptions)
      // This prevents database bloat when browser creates new endpoints on each refresh
      $userSubscriptions = NotificationSubscription::where('user_id', $user->id)
        ->orderBy('created_at', 'desc')
        ->get();

      // If user has more than 3 subscriptions, delete the oldest ones
      if ($userSubscriptions->count() > 3) {
        $subscriptionsToDelete = $userSubscriptions->slice(3);
        $deletedCount = 0;
        foreach ($subscriptionsToDelete as $oldSubscription) {
          // Don't delete if it's the same endpoint we're about to update/create
          if ($oldSubscription->endpoint !== $request->endpoint) {
            $oldSubscription->delete();
            $deletedCount++;
          }
        }
        if ($deletedCount > 0) {
          Log::info('Cleaned up old push subscriptions', [
            'user_id' => $user->id,
            'deleted_count' => $deletedCount,
          ]);
        }
      }

      // Use updateOrCreate with user_id + endpoint as unique keys
      // This ensures only one subscription per user per endpoint
      $subscription = NotificationSubscription::updateOrCreate(
        [
          'user_id' => $user->id,
          'endpoint' => $request->endpoint,
        ],
        [
          'p256dh' => $request->keys['p256dh'],
          'auth' => $request->keys['auth'],
          'expires_at' => $expiresAt,
        ] + $this->webPushLogin($request)
      );

      // An endpoint is one browser: it now belongs to this account alone.
      // Without this, switching accounts in a browser left the previous
      // account's subscription in place and its pushes kept arriving there.
      NotificationSubscription::where('endpoint', $request->endpoint)
        ->where('user_id', '!=', $user->id)
        ->delete();

      if ($isUpdate) {
        Log::info('Push subscription updated', [
          'subscription_id' => $subscription->id,
          'user_id' => $user->id,
          'endpoint' => $subscription->endpoint,
        ]);
      } else {
        Log::info('Push subscription created', [
          'subscription_id' => $subscription->id,
          'user_id' => $user->id,
          'endpoint' => $subscription->endpoint,
        ]);
      }

      return response()->json([
        'message' => 'Subscription saved successfully',
        'subscription' => [
          'id' => $subscription->id,
          'endpoint' => $subscription->endpoint,
          'expires_at' => $subscription->expires_at ? $subscription->expires_at->toISOString() : null,
        ],
      ]);
    } catch (\Exception $e) {
      Log::error('Error saving push subscription', [
        'user_id' => $user->id,
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString(),
      ]);

      return response()->json([
        'message' => 'Failed to save subscription',
        'error' => $e->getMessage(),
      ], 500);
    }
  }

  /**
   * Unsubscribe from push notifications.
   *
   * @param  \Illuminate\Http\Request  $request
   * @return \Illuminate\Http\JsonResponse
   */
  public function unsubscribe(Request $request)
  {
    $user = Auth::user();

    if (!$user) {
      Log::warning('Unsubscribe attempt without authentication');
      return response()->json([
        'message' => 'Unsubscribed successfully',
      ], 200);  // Return success even if not authenticated
    }

    $endpoint = $request->input('endpoint');

    if ($endpoint) {
      // Unsubscribe specific endpoint
      $subscription = NotificationSubscription::where('user_id', $user->id)
        ->where('endpoint', $endpoint)
        ->first();

      if ($subscription) {
        $subscription->delete();
        Log::info('Push subscription deleted', [
          'subscription_id' => $subscription->id,
          'user_id' => $user->id,
          'endpoint' => $endpoint,
        ]);
      }
    } else {
      // Unsubscribe all subscriptions for user
      $deletedCount = NotificationSubscription::where('user_id', $user->id)->delete();
      Log::info('All push subscriptions deleted for user', [
        'user_id' => $user->id,
        'deleted_count' => $deletedCount,
      ]);
    }

    return response()->json([
      'message' => 'Unsubscribed successfully',
    ]);
  }

  /**
   * Get all push notification subscriptions for the authenticated user.
   *
   * @return \Illuminate\Http\JsonResponse
   */
  public function getSubscriptions()
  {
    $user = Auth::user();

    $subscriptions = NotificationSubscription::where('user_id', $user->id)
      ->get()
      ->map(function ($subscription) {
        return [
          'id' => $subscription->id,
          'endpoint' => $subscription->endpoint,
          'expires_at' => $subscription->expires_at ? $subscription->expires_at->toISOString() : null,
          'is_valid' => $subscription->isValid(),
        ];
      });

    return response()->json([
      'subscriptions' => $subscriptions,
    ]);
  }

  /**
   * Register an Expo push token.
   *
   * @param  \Illuminate\Http\Request  $request
   * @return \Illuminate\Http\JsonResponse
   */
  public function registerExpoPushToken(Request $request)
  {
    Log::info('Expo push token registration request received', [
      'request_data' => $request->all(),
    ]);

    $request->validate([
      'expo_push_token' => 'required|string',
      'device_type' => 'nullable|string|in:ios,android',
      'device_id' => 'nullable|string|max:255',
    ]);

    $user = Auth::user();

    if (!$user) {
      Log::warning('Expo push token registration request without authenticated user');
      return response()->json([
        'message' => 'Unauthorized',
      ], 401);
    }

    Log::info('Saving Expo push token', [
      'user_id' => $user->id,
      'expo_push_token' => $request->expo_push_token,
    ]);

    try {
      // Update or create based on the unique token
      // If the token exists (even for another user), claim it for the current user
      // This handles the case where multiple users log in on the same device
      $token = ExpoPushToken::updateOrCreate(
        [
          'expo_push_token' => $request->expo_push_token,
        ],
        [
          'user_id' => $user->id,
          'device_type' => $request->device_type,
          'device_id' => $request->device_id,
          'is_active' => true,
          'last_used_at' => now(),
        ] + $this->pushTokenLogin($request)
      );

      Log::info('Expo push token saved', [
        'token_id' => $token->id,
        'user_id' => $user->id,
        'expo_push_token' => $token->expo_push_token,
      ]);

      return response()->json([
        'message' => 'Expo push token registered successfully',
        'token' => [
          'id' => $token->id,
          'expo_push_token' => $token->expo_push_token,
          'device_type' => $token->device_type,
          'is_active' => $token->is_active,
        ],
      ]);
    } catch (\Exception $e) {
      Log::error('Error saving Expo push token', [
        'user_id' => $user->id,
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString(),
      ]);

      return response()->json([
        'message' => 'Failed to register Expo push token',
        'error' => $e->getMessage(),
      ], 500);
    }
  }

  /**
   * The login making a web push subscription, stored with it so that ending
   * the login also ends its pushes (NotificationSubscription::removeForLogins).
   * Empty until the column's migration has run.
   */
  private function webPushLogin(Request $request): array
  {
    if (!NotificationSubscription::linksToLogin()) {
      return [];
    }

    $current = $request->user()?->currentAccessToken();

    return [
      'access_token_id' => $current instanceof \Laravel\Sanctum\PersonalAccessToken ? (int) $current->id : null,
    ];
  }

  /**
   * The login registering a push token, stored with it so that ending the
   * login also stops its pushes (ExpoPushToken::deactivateForLogins). Empty
   * until the column's migration has run.
   */
  private function pushTokenLogin(Request $request): array
  {
    if (!ExpoPushToken::linksToLogin()) {
      return [];
    }

    $current = $request->user()?->currentAccessToken();

    return [
      'access_token_id' => $current instanceof \Laravel\Sanctum\PersonalAccessToken ? (int) $current->id : null,
    ];
  }

  /**
   * Register this iOS device's VoIP (PushKit) token, used to ring incoming
   * calls through CallKit. A token is one device: it moves to whoever signs in.
   */
  public function registerVoipPushToken(Request $request)
  {
    $request->validate([
      'voip_token' => 'required|string|max:200|regex:/^[0-9a-fA-F]+$/',
    ]);

    $user = Auth::user();
    $current = $request->user()?->currentAccessToken();

    $token = VoipPushToken::updateOrCreate(
      ['voip_token' => strtolower($request->voip_token)],
      [
        'user_id' => $user->id,
        'is_active' => true,
        'last_used_at' => now(),
        'access_token_id' => $current instanceof \Laravel\Sanctum\PersonalAccessToken ? (int) $current->id : null,
      ]
    );

    return response()->json([
      'message' => 'VoIP token registered successfully',
      'token' => ['id' => $token->id, 'is_active' => $token->is_active],
    ]);
  }

  public function unregisterVoipPushToken(Request $request)
  {
    $user = Auth::user();
    if ($user && $request->filled('voip_token')) {
      VoipPushToken::where('user_id', $user->id)
        ->where('voip_token', strtolower((string) $request->input('voip_token')))
        ->update(['is_active' => false]);
    }

    return response()->json(['message' => 'VoIP token unregistered successfully']);
  }

  /**
   * Unregister an Expo push token.
   *
   * @param  \Illuminate\Http\Request  $request
   * @return \Illuminate\Http\JsonResponse
   */
  public function unregisterExpoPushToken(Request $request)
  {
    $user = Auth::user();

    if (!$user) {
      Log::warning('Expo push token unregistration attempt without authentication');
      return response()->json([
        'message' => 'Unregistered successfully',
      ], 200);  // Return success even if not authenticated
    }

    $expoPushToken = $request->input('expo_push_token');

    if ($expoPushToken) {
      // Unregister specific token
      $token = ExpoPushToken::where('user_id', $user->id)
        ->where('expo_push_token', $expoPushToken)
        ->first();

      if ($token) {
        $token->deactivate();
        Log::info('Expo push token deactivated', [
          'token_id' => $token->id,
          'user_id' => $user->id,
          'expo_push_token' => $expoPushToken,
        ]);
      }
    } else {
      // Deactivate all tokens for user
      $deactivatedCount = ExpoPushToken::where('user_id', $user->id)
        ->where('is_active', true)
        ->update(['is_active' => false]);
      Log::info('All Expo push tokens deactivated for user', [
        'user_id' => $user->id,
        'deactivated_count' => $deactivatedCount,
      ]);
    }

    return response()->json([
      'message' => 'Expo push token unregistered successfully',
    ]);
  }

  /**
   * Get all Expo push tokens for the authenticated user.
   *
   * @return \Illuminate\Http\JsonResponse
   */
  public function getExpoPushTokens()
  {
    $user = Auth::user();

    $tokens = ExpoPushToken::where('user_id', $user->id)
      ->get()
      ->map(function ($token) {
        return [
          'id' => $token->id,
          'expo_push_token' => $token->expo_push_token,
          'device_type' => $token->device_type,
          'device_id' => $token->device_id,
          'is_active' => $token->is_active,
          'last_used_at' => $token->last_used_at ? $token->last_used_at->toISOString() : null,
          'created_at' => $token->created_at->toISOString(),
        ];
      });

    return response()->json([
      'tokens' => $tokens,
    ]);
  }

  /**
   * Format a notification for API response.
   *
   * @param  \App\Models\Notification  $notification
   * @return array
   */
  private function formatNotification(Notification $notification): array
  {
    $actor = $notification->actor;
    $isAnonymous = false;

    // Only mask the actor when the notifiable content was authored by the
    // actor themselves (e.g. their own reply/comment posted anonymously).
    // The anonymity of the *original* post/comment being liked or voted on
    // reflects the recipient's own choice, not the actor's, and must never
    // be used to hide who liked/voted on it.
    $anonymousActorTypes = ['comment_replied', 'topic_commented'];
    if (
      in_array($notification->type, $anonymousActorTypes, true) &&
      $notification->notifiable instanceof \App\Models\TopicComment &&
      $notification->notifiable->is_anonymous
    ) {
      $isAnonymous = true;
    }

    // For "mentioned" notifications inside an anonymous comment, hide the actor
    if (
      $notification->type === 'mentioned' &&
      !empty($notification->data['is_anonymous'])
    ) {
      $isAnonymous = true;
    }

    return [
      'id' => $notification->id,
      'type' => $notification->type,
      'data' => $notification->data,
      'read_at' => $notification->read_at ? $notification->read_at->toISOString() : null,
      'created_at' => $notification->created_at->toISOString(),
      'created_at_human' => $notification->created_at->diffForHumans(),
      'is_read' => $notification->isRead(),
      'actor' => ($actor && !$isAnonymous) ? [
        'id' => $actor->id,
        'username' => $actor->username,
        'profile_name' => $actor->profile->profile_name ?? $actor->username,
        'avatar_url' => $actor->avatarUrl(),
        'profile_theme' => ProfileThemeService::forAuthor($actor),
      ] : ($isAnonymous ? [
        'id' => null,
        'username' => 'Ẩn danh',
        'profile_name' => 'Người dùng ẩn danh',
        'avatar_url' => null,
      ] : null),
    ];
  }
}
