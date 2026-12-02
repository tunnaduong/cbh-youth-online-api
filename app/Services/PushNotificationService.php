<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\ExpoPushToken;
use App\Models\Notification;
use App\Models\NotificationSubscription;
use App\Models\UserBlock;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/**
 * Service for sending push notifications using Web Push Protocol.
 */
class PushNotificationService
{
  /**
   * Send a push notification to a specific subscription.
   *
   * @param \App\Models\NotificationSubscription $subscription
   * @param \App\Models\Notification $notification
   * @return bool
   */
  public static function sendPushNotification(NotificationSubscription $subscription, Notification $notification): bool
  {
    if (!$subscription->isValid()) {
      Log::warning('Skipping push notification - subscription expired', [
        'subscription_id' => $subscription->id,
        'notification_id' => $notification->id,
      ]);
      return false;
    }

    try {
      $vapidPublicKey = config('services.vapid.public_key');
      $vapidPrivateKey = config('services.vapid.private_key');
      $vapidSubject = config('services.vapid.subject');

      if (!$vapidPublicKey || !$vapidPrivateKey) {
        Log::warning('VAPID keys not configured', [
          'subscription_id' => $subscription->id,
          'notification_id' => $notification->id,
        ]);
        return false;
      }

      // Create WebPush instance with VAPID keys
      $webPush = new WebPush([
        'VAPID' => [
          'subject' => $vapidSubject,
          'publicKey' => $vapidPublicKey,
          'privateKey' => $vapidPrivateKey,
        ],
      ]);

      // Build push subscription object
      $pushSubscription = Subscription::create([
        'endpoint' => $subscription->endpoint,
        'keys' => [
          'p256dh' => $subscription->p256dh,
          'auth' => $subscription->auth,
        ],
      ]);

      // Build notification payload
      $payload = self::buildNotificationPayload($notification);
      $payloadJson = json_encode($payload);

      // Send push notification
      $result = $webPush->sendOneNotification(
        $pushSubscription,
        $payloadJson
      );

      // Flush to ensure notification is sent
      $webPush->flush();

      // Check result
      if ($result->isSuccess()) {
        Log::info('Push notification sent successfully', [
          'subscription_id' => $subscription->id,
          'notification_id' => $notification->id,
        ]);
        return true;
      } else {
        Log::warning('Failed to send push notification', [
          'subscription_id' => $subscription->id,
          'notification_id' => $notification->id,
          'reason' => $result->getReason(),
        ]);

        // If subscription is invalid (410 or 404), delete it
        $statusCode = $result->getResponse()?->getStatusCode();
        if (in_array($statusCode, [404, 410])) {
          $subscription->delete();
          Log::info('Deleted invalid subscription', [
            'subscription_id' => $subscription->id,
          ]);
        }

        return false;
      }
    } catch (\Exception $e) {
      Log::error('Error sending push notification', [
        'subscription_id' => $subscription->id,
        'notification_id' => $notification->id,
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString(),
      ]);
      return false;
    }
  }

  /**
   * Send push notification to all valid subscriptions of a user.
   *
   * @param int $userId
   * @param \App\Models\Notification $notification
   * @return int Number of notifications sent successfully
   */
  public static function sendToUser(int $userId, Notification $notification): int
  {
    $sentCount = 0;

    // Send web push notifications
    $subscriptions = NotificationSubscription::where('user_id', $userId)
      ->where(function ($query) {
        $query
          ->whereNull('expires_at')
          ->orWhere('expires_at', '>', now());
      })
      ->get();

    foreach ($subscriptions as $subscription) {
      if (self::sendPushNotification($subscription, $notification)) {
        $sentCount++;
      }
    }

    // Send Expo push notifications
    $expoSentCount = self::sendExpoPushToUser($userId, $notification);
    $sentCount += $expoSentCount;

    return $sentCount;
  }

  /**
   * Build notification payload for push notification.
   *
   * @param \App\Models\Notification $notification
   * @return array
   */
  public static function buildNotificationPayload(Notification $notification): array
  {
    $actor = $notification->actor;
    $data = $notification->data ?? [];
    $isAnonymous = self::isAnonymousActor($notification);

    // Build notification message based on type
    $message = self::getNotificationMessage($notification);

    $payload = [
      'title' => $message,
      // A moderation notice's own note comes first (see createModerationActionNotification).
      'body' => !empty($data['note']) ? $data['note'] : ($data['comment_excerpt'] ?? $data['topic_title'] ?? $data['message'] ?? ''),
      'icon' => (!$isAnonymous && $actor) ? (config('app.url') . "/v1.0/users/{$actor->username}/avatar") : '/images/icon.png',
      'badge' => '/images/badge.png',
      'tag' => "notification-{$notification->id}",
      'data' => [
        'notification_id' => $notification->id,
        'type' => $notification->type,
        'url' => $data['url'] ?? '/',
        'actor' => (!$isAnonymous && $actor) ? [
          'id' => $actor->id,
          'username' => $actor->username,
          'profile_name' => $actor->profile->profile_name ?? $actor->username,
          'avatar_url' => config('app.url') . "/v1.0/users/{$actor->username}/avatar",
        ] : null,
      ],
      'requireInteraction' => false,
    ];

    // Add additional data from notification data
    if (isset($data['topic_id'])) {
      $payload['data']['topic_id'] = $data['topic_id'];
    }
    if (isset($data['comment_id'])) {
      $payload['data']['comment_id'] = $data['comment_id'];
    }

    return $payload;
  }

  /**
   * Determine whether the actor's identity should be masked.
   *
   * Only mask when the actor authored the anonymous content themselves
   * (e.g. their own reply/comment). Voters/likers are never anonymous, and
   * the anonymity of the post/comment being voted on must not hide them.
   *
   * @param \App\Models\Notification $notification
   * @return bool
   */
  private static function isAnonymousActor(Notification $notification): bool
  {
    $data = $notification->data ?? [];
    $anonymousActorTypes = ['comment_replied', 'topic_commented'];

    return !empty($data['is_anonymous']) && in_array($notification->type, $anonymousActorTypes, true);
  }

  /**
   * "Bài viết" / "Bình luận" / "Tin nhắn" / "Tin" for a moderation notice.
   */
  private static function moderatedContentLabel(?string $contentType): string
  {
    return match ($contentType) {
      'topic' => 'Bài viết',
      'comment' => 'Bình luận',
      'message' => 'Tin nhắn',
      'story' => 'Tin',
      default => 'Nội dung',
    };
  }

  /**
   * Get notification message based on type.
   *
   * @param \App\Models\Notification $notification
   * @return string
   */
  private static function getNotificationMessage(Notification $notification): string
  {
    $actor = $notification->actor;
    $isAnonymous = self::isAnonymousActor($notification);
    $actorName = $isAnonymous ? 'Người dùng ẩn danh' : ($actor ? ($actor->profile->profile_name ?? $actor->username) : 'Ai đó');

    $messages = [
      'topic_liked' => "{$actorName} đã thích bài viết của bạn",
      'comment_liked' => "{$actorName} đã thích bình luận của bạn",
      'comment_replied' => "{$actorName} đã trả lời bình luận của bạn",
      'topic_commented' => "{$actorName} đã bình luận bài viết của bạn",
      'mentioned' => "{$actorName} đã nhắc đến bạn",
      'message_reacted' => "{$actorName} đã bày tỏ cảm xúc " . ($notification->data['reaction_emoji'] ?? '👍') . ' với tin nhắn của bạn',
      'message_replied' => "{$actorName} đã trả lời tin nhắn của bạn",
      'added_to_group' => "{$actorName} đã thêm bạn vào nhóm " . ($notification->data['conversation_name'] ?? ''),
      'removed_from_group' => "{$actorName} đã xóa bạn khỏi nhóm " . ($notification->data['conversation_name'] ?? ''),
      'group_role_changed' => match ($notification->data['role'] ?? '') {
        'owner' => "{$actorName} đã chuyển quyền trưởng nhóm " . ($notification->data['conversation_name'] ?? '') . ' cho bạn',
        'member' => "{$actorName} đã gỡ vai trò phó nhóm của bạn trong nhóm " . ($notification->data['conversation_name'] ?? ''),
        default => "{$actorName} đã chỉ định bạn làm phó nhóm " . ($notification->data['conversation_name'] ?? ''),
      },
      'conversation_background_changed' => "{$actorName} đã đổi ảnh nền " . (($notification->data['conversation_type'] ?? '') === 'group' ? 'nhóm ' . ($notification->data['conversation_name'] ?? '') : 'cuộc trò chuyện'),
      'topic_pinned' => 'Bài viết của bạn đã được ghim',
      'topic_moved' => 'Bài viết của bạn đã được chuyển',
      'topic_closed' => 'Bài viết của bạn đã bị đóng',
      'rank_up' => 'Bạn đã được thăng hạng!',
      'badge_earned' => 'Bạn đã nhận được huy hiệu',
      'points_earned' => 'Bạn đã nhận được điểm thưởng',
      'points_gifted' => "{$actorName} đã tặng bạn " . number_format((int) ($notification->data['amount'] ?? 0)) . ' điểm',
      'content_reported' => 'Nội dung của bạn đã bị báo cáo',
      'content_hidden' => 'Nội dung của bạn đã bị ẩn',
      // Moderation notices from an admin (NotificationService::
      // createModerationActionNotification); content_type names what it was.
      'content_warning' => 'Cảnh cáo: ' . mb_strtolower(self::moderatedContentLabel($notification->data['content_type'] ?? null))
        . ' gần đây của bạn có nội dung không phù hợp với tiêu chuẩn cộng đồng',
      'content_deleted' => isset($notification->data['content_type'])
        ? self::moderatedContentLabel($notification->data['content_type']) . ' của bạn đã bị xóa vì vi phạm tiêu chuẩn cộng đồng'
        : 'Nội dung của bạn đã bị xóa',
      'content_pending_review' => (($notification->data['content_type'] ?? '') === 'story' ? 'Tin' : (isset($notification->data['comment_id']) ? 'Bình luận' : 'Bài viết'))
        . ' của bạn đang chờ kiểm duyệt',
      'content_approved' => (($notification->data['content_type'] ?? '') === 'story' ? 'Tin' : (isset($notification->data['comment_id']) ? 'Bình luận' : 'Bài viết'))
        . ' của bạn đã được duyệt',
      'content_rejected' => (($notification->data['content_type'] ?? '') === 'story' ? 'Tin' : (isset($notification->data['comment_id']) ? 'Bình luận' : 'Bài viết'))
        . ' của bạn không được duyệt',
      'study_material_purchased' => $actorName . ' đã mua tài liệu của bạn (+' . ($notification->data['price'] ?? 0) . ' điểm)',
      'study_material_rated' => $actorName . ' đã đánh giá ' . ($notification->data['rating'] ?? 0) . '/5 ⭐ cho tài liệu của bạn',
      'moderation_pending' => (match ($notification->data['content_type'] ?? '') { 'comment' => 'Bình luận', 'story' => 'Tin', default => 'Bài viết' })
        . ' của @' . ($notification->data['author_username'] ?? 'người dùng') . ' đang chờ kiểm duyệt',
      'new_post_from_following' => "{$actorName} vừa đăng bài viết mới: " . ($notification->data['topic_title'] ?? 'bài viết mới'),
      'system_message' => $notification->data['message'] ?? 'Bạn có thông báo mới',
    ];

    return $messages[$notification->type] ?? 'Bạn có thông báo mới';
  }

  /**
   * Send push notifications for chat messages to all participants.
   *
   * @param \App\Models\Conversation $conversation
   * @param array $messageData
   * @param int $senderId
   * @return int Number of notifications sent successfully
   */
  public static function sendChatPushNotifications(Conversation $conversation, array $messageData, int $senderId): int
  {
    try {
      Log::info('Sending chat push notifications', [
        'conversation_id' => $conversation->id,
        'message_id' => $messageData['id'] ?? null,
        'sender_id' => $senderId,
      ]);

      // Get all participants except the sender (only authenticated users, skip guests)
      // participants() relationship only returns valid AuthAccount records (no nulls due to foreign key)
      // But we need to filter out the sender - specify table name to avoid ambiguous column error
      $participants = $conversation
        ->participants()
        ->where('cyo_auth_accounts.id', '!=', $senderId)
        ->get()
        ->filter(function ($participant) use ($senderId) {
          // Double check: only authenticated users (not null and not sender)
          return $participant->id && $participant->id != $senderId;
        });

      Log::info('Found participants for push notification', [
        'conversation_id' => $conversation->id,
        'participants_count' => $participants->count(),
        'participant_ids' => $participants->pluck('id')->toArray(),
      ]);

      if ($participants->isEmpty()) {
        Log::info('No authenticated participants to send push notifications to', [
          'conversation_id' => $conversation->id,
        ]);
        return 0;
      }

      // A block in either direction should silence chat push notifications
      // too - sendMessage() already rejects the send outright for 1:1
      // private chats, but group/public chats have multiple recipients and
      // no single "reject the send" makes sense there, so filter per
      // participant instead.
      $blockedEitherWay = UserBlock::where(function ($q) use ($senderId, $participants) {
        $q->where('user_id', $senderId)->whereIn('blocked_user_id', $participants->pluck('id'));
      })->orWhere(function ($q) use ($senderId, $participants) {
        $q->where('blocked_user_id', $senderId)->whereIn('user_id', $participants->pluck('id'));
      })->get(['user_id', 'blocked_user_id'])
        ->flatMap(fn($row) => [$row->user_id, $row->blocked_user_id])
        ->unique()
        ->reject(fn($id) => $id === $senderId)
        ->values()
        ->all();

      // Participants who muted this conversation ("Tắt thông báo" on the chat list).
      $mutedIds = \App\Models\ConversationUserSetting::mutedUserIds(
        (int) $conversation->id,
        $participants->pluck('id')->map(fn($id) => (int) $id)->all()
      );

      $sentCount = 0;

      foreach ($participants as $participant) {
        // Skip if participant doesn't have valid id (should be filtered already, but double check)
        if (!$participant->id) {
          continue;
        }

        if (in_array($participant->id, $blockedEitherWay, true)) {
          continue;
        }

        if (in_array((int) $participant->id, $mutedIds, true)) {
          continue;
        }

        // Send web push notifications
        $subscriptions = NotificationSubscription::where('user_id', $participant->id)
          ->where(function ($query) {
            $query
              ->whereNull('expires_at')
              ->orWhere('expires_at', '>', now());
          })
          ->get();

        Log::info('Found subscriptions for participant', [
          'participant_id' => $participant->id,
          'subscriptions_count' => $subscriptions->count(),
        ]);

        foreach ($subscriptions as $subscription) {
          if (!$subscription->isValid()) {
            continue;
          }

          // Build chat push notification payload
          $sender = $messageData['sender'] ?? [];
          $senderName = $sender['profile_name'] ?? $sender['username'] ?? 'Ai đó';

          $title = $conversation->type === 'group' && $conversation->name
            ? "{$senderName} trong {$conversation->name}"
            : $senderName;

          $body = self::chatPushBody($messageData);

          $payload = [
            'title' => $title,
            'body' => $body,
            'icon' => $sender['avatar_url'] ?? '/images/icon.png',
            'badge' => '/images/badge.png',
            'tag' => "chat-{$conversation->id}-{$messageData['id']}",
            'data' => [
              'type' => 'chat_message',
              'conversation_id' => $conversation->id,
              'message_id' => $messageData['id'],
              'url' => "/chat?conversation={$conversation->id}",
            ],
            'requireInteraction' => false,
          ];

          // Send push notification using existing method
          if (self::sendRawPushNotification($subscription, $payload)) {
            $sentCount++;
          }
        }

        // Send Expo push notifications
        $expoSentCount = self::sendExpoChatPushNotification($participant->id, $messageData, $conversation);
        $sentCount += $expoSentCount;
      }

      Log::info('Chat push notifications sent', [
        'conversation_id' => $conversation->id,
        'message_id' => $messageData['id'] ?? null,
        'sent_count' => $sentCount,
      ]);

      return $sentCount;
    } catch (\Exception $e) {
      Log::error('Error sending chat push notifications', [
        'conversation_id' => $conversation->id,
        'message_id' => $messageData['id'] ?? null,
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString(),
      ]);
      return 0;
    }
  }

  /**
   * The one-line preview of a chat message shown as the push body (web push
   * and Expo push alike).
   *
   * A shared post (ChatController::sharePost) is stored as a text message
   * whose content is "<note>\n<url>" with the post in metadata.shared_topic,
   * so the raw content would show up as a bare link in the notification.
   * Chat clients render that message as "đã chia sẻ một bài viết" + a card,
   * and the push should read the same way.
   *
   * @param array $messageData
   * @return string
   */
  private static function chatPushBody(array $messageData): string
  {
    $content = trim((string) ($messageData['content'] ?? ''));

    $sharedTopic = $messageData['metadata']['shared_topic'] ?? null;
    if (is_array($sharedTopic)) {
      $url = (string) ($sharedTopic['url'] ?? '');
      $note = $url !== '' ? trim(str_replace($url, '', $content)) : '';
      $content = 'Đã chia sẻ một bài viết' . ($note !== '' ? ": {$note}" : '');
    }

    if (mb_strlen($content) > 50) {
      $content = mb_substr($content, 0, 50) . '...';
    }

    return $content;
  }

  /**
   * Send a raw push notification payload to a subscription.
   *
   * @param \App\Models\NotificationSubscription $subscription
   * @param array $payload
   * @return bool
   */
  private static function sendRawPushNotification(NotificationSubscription $subscription, array $payload): bool
  {
    if (!$subscription->isValid()) {
      Log::warning('Skipping push notification - subscription expired', [
        'subscription_id' => $subscription->id,
      ]);
      return false;
    }

    try {
      $vapidPublicKey = config('services.vapid.public_key');
      $vapidPrivateKey = config('services.vapid.private_key');
      $vapidSubject = config('services.vapid.subject');

      if (!$vapidPublicKey || !$vapidPrivateKey) {
        Log::warning('VAPID keys not configured', [
          'subscription_id' => $subscription->id,
        ]);
        return false;
      }

      // Create WebPush instance with VAPID keys
      $webPush = new WebPush([
        'VAPID' => [
          'subject' => $vapidSubject,
          'publicKey' => $vapidPublicKey,
          'privateKey' => $vapidPrivateKey,
        ],
      ]);

      // Build push subscription object
      $pushSubscription = Subscription::create([
        'endpoint' => $subscription->endpoint,
        'keys' => [
          'p256dh' => $subscription->p256dh,
          'auth' => $subscription->auth,
        ],
      ]);

      // Send push notification
      $payloadJson = json_encode($payload);

      Log::debug('Sending push notification payload', [
        'subscription_id' => $subscription->id,
        'payload' => $payload,
        'payload_json' => $payloadJson,
        'payload_length' => strlen($payloadJson),
      ]);

      $result = $webPush->sendOneNotification(
        $pushSubscription,
        $payloadJson
      );

      // Flush to ensure notification is sent
      $webPush->flush();

      // Check result
      if ($result->isSuccess()) {
        Log::info('Push notification sent successfully', [
          'subscription_id' => $subscription->id,
        ]);
        return true;
      } else {
        Log::warning('Failed to send push notification', [
          'subscription_id' => $subscription->id,
          'reason' => $result->getReason(),
        ]);

        // If subscription is invalid (410 or 404), delete it
        $statusCode = $result->getResponse()?->getStatusCode();
        if (in_array($statusCode, [404, 410])) {
          $subscription->delete();
          Log::info('Deleted invalid subscription', [
            'subscription_id' => $subscription->id,
          ]);
        }

        return false;
      }
    } catch (\Exception $e) {
      Log::error('Error sending push notification', [
        'subscription_id' => $subscription->id,
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString(),
      ]);
      return false;
    }
  }

  /**
   * Send Expo push notification to a user.
   *
   * @param int $userId
   * @param \App\Models\Notification $notification
   * @return int Number of notifications sent successfully
   */
  public static function sendExpoPushToUser(int $userId, Notification $notification): int
  {
    try {
      $tokens = ExpoPushToken::where('user_id', $userId)
        ->where('is_active', true)
        ->get();

      if ($tokens->isEmpty()) {
        return 0;
      }

      $payload = self::buildExpoNotificationPayload($notification);
      $sentCount = self::sendExpoPushNotifications($tokens->pluck('expo_push_token')->toArray(), $payload);

      // Update last_used_at for successfully sent tokens
      if ($sentCount > 0) {
        ExpoPushToken::where('user_id', $userId)
          ->where('is_active', true)
          ->whereIn('expo_push_token', $tokens->pluck('expo_push_token')->toArray())
          ->update(['last_used_at' => now()]);
      }

      return $sentCount;
    } catch (\Exception $e) {
      Log::error('Error sending Expo push notifications', [
        'user_id' => $userId,
        'notification_id' => $notification->id,
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString(),
      ]);
      return 0;
    }
  }

  /**
   * Send Expo push notification with custom title and body.
   *
   * @param int $userId
   * @param string $title
   * @param string $body
   * @param array $data
   * @return int Number of notifications sent successfully
   */
  public static function sendExpoPushToUserWithPayload(int $userId, string $title, string $body, array $data = []): int
  {
    try {
      $tokens = ExpoPushToken::where('user_id', $userId)
        ->where('is_active', true)
        ->get();

      if ($tokens->isEmpty()) {
        return 0;
      }

      $payload = [
        'to' => $tokens->pluck('expo_push_token')->toArray(),
        'title' => $title,
        'body' => $body,
        'channelId' => 'default',
        'data' => empty($data) ? (object) [] : $data,
        'sound' => 'default',
        'badge' => null,  // Will be set by app based on unread count
      ];

      $sentCount = self::sendExpoPushNotifications($tokens->pluck('expo_push_token')->toArray(), $payload);

      // Update last_used_at for successfully sent tokens
      if ($sentCount > 0) {
        ExpoPushToken::where('user_id', $userId)
          ->where('is_active', true)
          ->whereIn('expo_push_token', $tokens->pluck('expo_push_token')->toArray())
          ->update(['last_used_at' => now()]);
      }

      return $sentCount;
    } catch (\Exception $e) {
      Log::error('Error sending Expo push notifications with custom payload', [
        'user_id' => $userId,
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString(),
      ]);
      return 0;
    }
  }

  /**
   * Build Expo notification payload from Notification model.
   *
   * @param \App\Models\Notification $notification
   * @return array
   */
  private static function buildExpoNotificationPayload(Notification $notification): array
  {
    $actor = $notification->actor;
    $data = $notification->data ?? [];
    $isAnonymous = self::isAnonymousActor($notification);

    // Build notification message based on type
    $message = self::getNotificationMessage($notification);

    $payload = [
      'title' => $message,
      // A moderation notice's own note comes first (see createModerationActionNotification).
      'body' => !empty($data['note']) ? $data['note'] : ($data['comment_excerpt'] ?? $data['topic_title'] ?? $data['message'] ?? ''),
      'channelId' => 'default',
      'sound' => 'default',
      'badge' => null,  // Will be set by app based on unread count
      // Forward every id/field the Notification model stored for this type
      // (conversation_id, message_id, story_id, material_id, topic_id,
      // comment_id, etc. - whatever NotificationService::createAndPushNotification
      // was given) instead of allowlisting just topic_id/comment_id, so the
      // client always has whatever it needs to route the tap correctly.
      // Merged last so computed fields win over any same-named raw key.
      'data' => array_merge($data, [
        'notification_id' => $notification->id,
        'type' => $notification->type,
        'url' => $data['url'] ?? '/',
        'actor' => (!$isAnonymous && $actor) ? [
          'id' => $actor->id,
          'username' => $actor->username,
          'profile_name' => $actor->profile->profile_name ?? $actor->username,
          'avatar_url' => config('app.url') . "/v1.0/users/{$actor->username}/avatar",
        ] : null,
      ]),
    ];

    return $payload;
  }

  /**
   * Send Expo push notifications to multiple tokens.
   *
   * @param array $tokens Array of Expo push tokens
   * @param array $payload Notification payload (without 'to' field)
   * @return int Number of notifications sent successfully
   */
  private static function sendExpoPushNotifications(array $tokens, array $payload): int
  {
    if (empty($tokens)) {
      return 0;
    }

    try {
      // Expo Push API accepts up to 100 tokens per request
      $chunks = array_chunk($tokens, 100);
      $sentCount = 0;

      foreach ($chunks as $chunk) {
        $requestPayload = array_merge($payload, [
          'to' => $chunk,
        ]);

        Log::debug('Sending Expo push notifications', [
          'token_count' => count($chunk),
          'payload' => $requestPayload,
        ]);

        $response = Http::timeout(10)->post('https://exp.host/--/api/v2/push/send', $requestPayload);

        if ($response->successful()) {
          $responseData = $response->json();

          // Check for errors in response
          if (isset($responseData['data'])) {
            foreach ($responseData['data'] as $result) {
              if (isset($result['status']) && $result['status'] === 'ok') {
                $sentCount++;
              } else {
                // Handle errors (invalid token, etc.)
                if (isset($result['details']['error']) && $result['details']['error'] === 'DeviceNotRegistered') {
                  // Token is invalid, deactivate it
                  $token = $result['details']['expoPushToken'] ?? null;
                  if ($token) {
                    ExpoPushToken::where('expo_push_token', $token)
                      ->update(['is_active' => false]);
                    Log::info('Deactivated invalid Expo push token', [
                      'token' => $token,
                    ]);
                  }
                }
                Log::warning('Expo push notification failed', [
                  'result' => $result,
                ]);
              }
            }
          }
        } else {
          Log::error('Expo push API request failed', [
            'status' => $response->status(),
            'body' => $response->body(),
          ]);
        }
      }

      Log::info('Expo push notifications sent', [
        'total_tokens' => count($tokens),
        'sent_count' => $sentCount,
      ]);

      return $sentCount;
    } catch (\Exception $e) {
      Log::error('Error sending Expo push notifications', [
        'token_count' => count($tokens),
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString(),
      ]);
      return 0;
    }
  }

  /**
   * Broadcast a custom web push to every valid subscription of the given users.
   * Uses WebPush's batch queue so one flush sends the whole chunk.
   *
   * @param int[] $userIds
   * @return int Number of pushes delivered successfully
   */
  public static function broadcastWebPush(array $userIds, string $title, string $body, array $data = []): int
  {
    $vapidPublicKey = config('services.vapid.public_key');
    $vapidPrivateKey = config('services.vapid.private_key');
    if (!$vapidPublicKey || !$vapidPrivateKey || empty($userIds)) {
      return 0;
    }

    $subscriptions = NotificationSubscription::whereIn('user_id', $userIds)
      ->where(fn($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
      ->get();
    if ($subscriptions->isEmpty()) {
      return 0;
    }

    $payload = json_encode([
      'title' => $title,
      'body' => $body,
      'icon' => '/images/icon.png',
      'badge' => '/images/badge.png',
      'tag' => 'broadcast-' . ($data['broadcast_id'] ?? uniqid()),
      'data' => $data + ['url' => '/'],
      'requireInteraction' => false,
    ], JSON_UNESCAPED_UNICODE);

    try {
      $webPush = new WebPush([
        'VAPID' => [
          'subject' => config('services.vapid.subject'),
          'publicKey' => $vapidPublicKey,
          'privateKey' => $vapidPrivateKey,
        ],
      ]);

      foreach ($subscriptions as $subscription) {
        $webPush->queueNotification(Subscription::create([
          'endpoint' => $subscription->endpoint,
          'keys' => ['p256dh' => $subscription->p256dh, 'auth' => $subscription->auth],
        ]), $payload);
      }

      $sent = 0;
      $expiredEndpoints = [];
      foreach ($webPush->flush() as $report) {
        if ($report->isSuccess()) {
          $sent++;
        } elseif (in_array($report->getResponse()?->getStatusCode(), [404, 410])) {
          $expiredEndpoints[] = $report->getEndpoint();
        }
      }

      if ($expiredEndpoints) {
        NotificationSubscription::whereIn('endpoint', $expiredEndpoints)->delete();
      }

      return $sent;
    } catch (\Exception $e) {
      Log::error('Error broadcasting web push', ['error' => $e->getMessage()]);
      return 0;
    }
  }

  /**
   * Broadcast a custom Expo push to every active token of the given users.
   *
   * @param int[] $userIds
   * @return int Number of pushes accepted by Expo
   */
  public static function broadcastExpoPush(array $userIds, string $title, string $body, array $data = []): int
  {
    if (empty($userIds)) {
      return 0;
    }

    $tokens = ExpoPushToken::whereIn('user_id', $userIds)
      ->where('is_active', true)
      ->pluck('expo_push_token')
      ->unique()
      ->values()
      ->all();

    return self::sendExpoPushNotifications($tokens, [
      'title' => $title,
      'body' => $body,
      'channelId' => 'default',
      'sound' => 'default',
      'data' => empty($data) ? (object) [] : $data,
    ]);
  }

  /**
   * Send Expo push notifications for chat messages.
   *
   * @param int $userId
   * @param array $messageData
   * @param \App\Models\Conversation $conversation
   * @return int Number of notifications sent successfully
   */
  public static function sendExpoChatPushNotification(int $userId, array $messageData, Conversation $conversation): int
  {
    try {
      $tokens = ExpoPushToken::where('user_id', $userId)
        ->where('is_active', true)
        ->get();

      if ($tokens->isEmpty()) {
        return 0;
      }

      $sender = $messageData['sender'] ?? [];
      $senderName = $sender['profile_name'] ?? $sender['username'] ?? 'Ai đó';

      $title = $conversation->type === 'group' && $conversation->name
        ? "{$senderName} trong {$conversation->name}"
        : $senderName;

      $body = self::chatPushBody($messageData);

      $payload = [
        'to' => $tokens->pluck('expo_push_token')->toArray(),
        'title' => $title,
        'body' => $body,
        'sound' => 'default',
        // High priority so the phone wakes for it even in Doze (chat bubbles / instant notifications).
        'priority' => 'high',
        'data' => [
          'type' => 'chat_message',
          'conversation_id' => $conversation->id,
          'message_id' => $messageData['id'],
          'url' => "/chat?conversation={$conversation->id}",
        ],
      ];

      $sentCount = self::sendExpoPushNotifications($tokens->pluck('expo_push_token')->toArray(), $payload);

      // Update last_used_at for successfully sent tokens
      if ($sentCount > 0) {
        ExpoPushToken::where('user_id', $userId)
          ->where('is_active', true)
          ->whereIn('expo_push_token', $tokens->pluck('expo_push_token')->toArray())
          ->update(['last_used_at' => now()]);
      }

      return $sentCount;
    } catch (\Exception $e) {
      Log::error('Error sending Expo chat push notification', [
        'user_id' => $userId,
        'conversation_id' => $conversation->id,
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString(),
      ]);
      return 0;
    }
  }

  /**
   * Send Expo push notifications for incoming voice / video calls.
   *
   * @param int $userId
   * @param array $callData
   * @param \App\Models\Conversation $conversation
   * @return int Number of notifications sent successfully
   */
  public static function sendExpoCallPushNotification(int $userId, array $callData, Conversation $conversation): int
  {
    try {
      $caller = $callData['caller'] ?? [];
      $isGroup = $conversation->type === 'group';
      // Small copy of the call for the push payloads (APNs allows 5 KB for
      // VoIP, Expo 4 KB): the profile theme is not needed to ring.
      $slimCall = [
        'id' => $callData['id'] ?? null,
        'conversation_id' => $callData['conversation_id'] ?? $conversation->id,
        'type' => $callData['type'] ?? 'audio',
        'status' => $callData['status'] ?? 'ringing',
        'caller' => [
          'id' => $caller['id'] ?? null,
          'username' => $caller['username'] ?? null,
          'profile_name' => $caller['profile_name'] ?? null,
          'avatar_url' => $caller['avatar_url'] ?? null,
        ],
      ];
      $conversationName = $isGroup ? $conversation->name : null;

      // iOS: ring through CallKit with a VoIP push (needs APNS_* in .env).
      // Devices reached this way don't also get the ordinary notification.
      $voipSent = ApnsVoipService::sendIncomingCall($userId, [
        'aps' => new \stdClass(),
        'type' => 'incoming_call',
        'call_id' => $slimCall['id'],
        'conversation_id' => $conversation->id,
        'conversation_name' => $conversationName,
        'call' => $slimCall,
      ]);

      $tokens = ExpoPushToken::where('user_id', $userId)
        ->where('is_active', true)
        ->when($voipSent > 0, fn ($q) => $q->where(function ($q) {
          $q->whereNull('device_type')->orWhere('device_type', '!=', 'ios');
        }))
        ->get();

      if ($tokens->isEmpty()) {
        return $voipSent;
      }

      $callerName = $caller['profile_name'] ?? $caller['name'] ?? $caller['username'] ?? 'Ai đó';
      $callType = ($callData['type'] ?? 'audio') === 'video' ? 'video' : 'thoại';

      $title = $isGroup && $conversation->name
        ? "Cuộc gọi {$callType} nhóm: {$conversation->name}"
        : "Cuộc gọi {$callType} đến";

      $body = $isGroup && $conversation->name
        ? "{$callerName} đang gọi trong nhóm {$conversation->name}"
        : "{$callerName} đang gọi cho bạn";

      $payload = [
        'to' => $tokens->pluck('expo_push_token')->toArray(),
        'title' => $title,
        'body' => $body,
        'sound' => 'default',
        'priority' => 'high',
        'channelId' => 'calls',
        'categoryId' => 'incoming_call',
        '_displayInForeground' => true,
        'data' => [
          'type' => 'incoming_call',
          'call_id' => $callData['id'] ?? null,
          'conversation_id' => $conversation->id,
          'conversation_name' => $conversationName,
          // The Android app reads this to show its full-screen call screen.
          'call' => $slimCall,
          'url' => "/chat?conversation={$conversation->id}&call=" . ($callData['id'] ?? ''),
        ],
      ];

      $sentCount = self::sendExpoPushNotifications($tokens->pluck('expo_push_token')->toArray(), $payload);

      if ($sentCount > 0) {
        ExpoPushToken::where('user_id', $userId)
          ->where('is_active', true)
          ->whereIn('expo_push_token', $tokens->pluck('expo_push_token')->toArray())
          ->update(['last_used_at' => now()]);
      }

      return $sentCount + $voipSent;
    } catch (\Exception $e) {
      Log::error('Error sending Expo call push notification', [
        'user_id' => $userId,
        'call_id' => $callData['id'] ?? null,
        'conversation_id' => $conversation->id,
        'error' => $e->getMessage(),
      ]);
      return 0;
    }
  }

  /**
   * The caller hung up / nobody answered: tell the callee's devices. The
   * Android app removes its ringing full-screen call notification on
   * `call_cancelled`, and the text shows as a missed-call notification.
   * (iOS: the app closes CallKit itself from the socket event / poll.)
   */
  public static function sendCallCancelledPush(int $userId, array $callData, Conversation $conversation): int
  {
    try {
      $tokens = ExpoPushToken::where('user_id', $userId)->where('is_active', true)->get();
      if ($tokens->isEmpty()) {
        return 0;
      }

      $caller = $callData['caller'] ?? [];
      $callerName = $caller['profile_name'] ?? $caller['username'] ?? 'Ai đó';
      $isVideo = ($callData['type'] ?? 'audio') === 'video';

      $payload = [
        'title' => $isVideo ? 'Cuộc gọi video nhỡ' : 'Cuộc gọi nhỡ',
        'body' => $conversation->type === 'group' && $conversation->name
          ? "{$callerName} đã gọi trong nhóm {$conversation->name}"
          : "{$callerName} đã gọi cho bạn",
        'sound' => 'default',
        'priority' => 'high',
        'channelId' => 'default',
        'data' => [
          'type' => 'call_cancelled',
          'call_id' => $callData['id'] ?? null,
          'conversation_id' => $conversation->id,
          'url' => "/chat?conversation={$conversation->id}",
        ],
      ];

      return self::sendExpoPushNotifications($tokens->pluck('expo_push_token')->toArray(), $payload);
    } catch (\Throwable $e) {
      Log::warning('Error sending call cancelled push', [
        'user_id' => $userId,
        'call_id' => $callData['id'] ?? null,
        'error' => $e->getMessage(),
      ]);
      return 0;
    }
  }
}
