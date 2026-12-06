<?php

namespace App\Services;

use App\Mail\StudyMaterialPurchasedMail;
use App\Mail\StudyMaterialRatedMail;
use App\Mail\ForumInteractionMail;
use App\Models\Message;
use App\Models\Notification;
use App\Models\NotificationSettings;
use App\Models\Story;
use App\Models\Topic;
use App\Models\TopicComment;
use App\Models\UserBlock;
use App\Services\PushNotificationService;

/**
 * Service for creating and managing notifications.
 */
class NotificationService
{
  /**
   * Create a notification and send push notification if subscription exists.
   *
   * @param array $notificationData
   * @return Notification|null
   */
  private static function createAndPushNotification(array $notificationData): ?Notification
  {
    $recipientId = $notificationData['user_id'] ?? null;
    $actorId = $notificationData['actor_id'] ?? null;

    // A block (in either direction) should silence all notifications between
    // the two users - otherwise someone the recipient blocked can still page
    // them via comments/reactions/votes/mentions/replies, which defeats the
    // point of blocking.
    if ($recipientId && $actorId && $recipientId !== $actorId && self::isBlockedEitherWay($recipientId, $actorId)) {
      return null;
    }

    $notification = Notification::create($notificationData);

    if ($notification) {
      // Send push notification asynchronously (don't wait for it)
      try {
        PushNotificationService::sendToUser($notification->user_id, $notification);
      } catch (\Exception $e) {
        // Log error but don't fail notification creation
        \Illuminate\Support\Facades\Log::error('Failed to send push notification', [
          'notification_id' => $notification->id,
          'error' => $e->getMessage(),
        ]);
      }

      self::sendInteractionEmail($notification);
    }

    return $notification;
  }

  private static function isBlockedEitherWay(int $userIdA, int $userIdB): bool
  {
    return UserBlock::where(function ($q) use ($userIdA, $userIdB) {
      $q->where('user_id', $userIdA)->where('blocked_user_id', $userIdB);
    })->orWhere(function ($q) use ($userIdA, $userIdB) {
      $q->where('user_id', $userIdB)->where('blocked_user_id', $userIdA);
    })->exists();
  }

  private static function sendInteractionEmail(Notification $notification): void
  {
    $socialTypes = [
      'topic_liked', 'topic_downvoted', 'comment_liked', 'comment_downvoted',
      'topic_commented', 'comment_replied', 'mentioned', 'followed', 'new_post_from_following',
    ];
    $contactTypes = ['direct_message', 'message_replied'];
    $setting = in_array($notification->type, $contactTypes, true)
      ? 'notify_email_contact'
      : (in_array($notification->type, $socialTypes, true) ? 'notify_email_social' : null);

    if (!$setting) {
      return;
    }

    // Yoyo AI replying to a message (every /ai answer, and every turn of a
    // private 1-on-1 chat with it - see ChatController::maybeTriggerAi())
    // creates a message_replied notification like any other reply, but it
    // isn't a real person reaching out - emailing the user about it every
    // single time is just noise, not a "someone contacted you" moment. The
    // in-app/push notification still goes through unaffected; only the
    // email is skipped here.
    if (optional($notification->actor)->is_ai) {
      return;
    }

    $recipient = $notification->user;
    $settings = NotificationSettings::where('user_id', $recipient->id)->first();
    if (($settings && !$settings->{$setting}) || !$recipient->email) {
      return;
    }

    try {
      \Illuminate\Support\Facades\Mail::to($recipient->email)
        ->queue(new ForumInteractionMail($notification, $recipient));
    } catch (\Throwable $e) {
      \Illuminate\Support\Facades\Log::error('Failed to send forum interaction email', [
        'notification_id' => $notification->id,
        'error' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Check if a user should receive notifications based on their settings.
   *
   * @param int $userId
   * @param string $type
   * @return bool
   */
  protected static function shouldNotify(int $userId, string $type): bool
  {
    $settings = NotificationSettings::where('user_id', $userId)->first();

    if (!$settings) {
      // Default to notify if no settings exist
      return true;
    }

    // If user has disabled all notifications
    if ($settings->notify_type === 'none') {
      return false;
    }

    // If user only wants direct mentions
    if ($settings->notify_type === 'direct_mentions') {
      return in_array($type, ['mentioned']);
    }

    // Default: notify for all types
    return true;
  }

  /**
   * Create a notification for a topic being liked.
   *
   * @param Topic $topic
   * @param int $actorId User who liked the topic
   * @return Notification|null
   */
  public static function createTopicLikedNotification(Topic $topic, int $actorId, int $voteValue = 1): ?Notification
  {
    // Don't notify if user likes their own topic
    if ($topic->user_id === $actorId) {
      return null;
    }

    $type = $voteValue === -1 ? 'topic_downvoted' : 'topic_liked';
    if (!self::shouldNotify($topic->user_id, $type)) {
      return null;
    }

    return self::createAndPushNotification([
      'user_id' => $topic->user_id,
      'actor_id' => $actorId,
      'type' => $type,
      'notifiable_type' => Topic::class,
      'notifiable_id' => $topic->id,
      'data' => [
        'topic_id' => $topic->id,
        'topic_title' => $topic->title,
        'vote_value' => $voteValue,
        'url' => $topic->getUrl(),
      ],
    ]);
  }

  /**
   * Create a notification for a comment being liked.
   *
   * @param TopicComment $comment
   * @param int $actorId User who liked the comment
   * @return Notification|null
   */
  public static function createCommentLikedNotification(TopicComment $comment, int $actorId, int $voteValue = 1): ?Notification
  {
    // Don't notify if user likes their own comment
    if ($comment->user_id === $actorId) {
      return null;
    }

    $type = $voteValue === -1 ? 'comment_downvoted' : 'comment_liked';
    if (!self::shouldNotify($comment->user_id, $type)) {
      return null;
    }

    $topic = $comment->topic;
    $commentExcerpt = mb_substr(strip_tags($comment->comment ?? $comment->comment_html ?? ''), 0, 100);

    return self::createAndPushNotification([
      'user_id' => $comment->user_id,
      'actor_id' => $actorId,
      'type' => $type,
      'notifiable_type' => TopicComment::class,
      'notifiable_id' => $comment->id,
      'data' => [
        'comment_id' => $comment->id,
        'topic_id' => $topic->id,
        'topic_title' => $topic->title,
        'comment_excerpt' => $commentExcerpt,
        'vote_value' => $voteValue,
        'is_anonymous' => (bool) $comment->is_anonymous,
        'url' => $topic->getUrl() . "#comment-{$comment->id}",
      ],
    ]);
  }

  /**
   * Create a notification for a comment being replied to.
   *
   * @param TopicComment $reply The reply comment
   * @param TopicComment $parentComment The comment being replied to
   * @param int $actorId User who created the reply
   * @return Notification|null
   */
  public static function createCommentRepliedNotification(TopicComment $reply, TopicComment $parentComment, int $actorId): ?Notification
  {
    // Don't notify if user replies to their own comment
    if ($parentComment->user_id === $actorId) {
      return null;
    }

    if (!self::shouldNotify($parentComment->user_id, 'comment_replied')) {
      return null;
    }

    $topic = $reply->topic;
    $replyExcerpt = mb_substr(strip_tags($reply->comment ?? $reply->comment_html ?? ''), 0, 100);

    return self::createAndPushNotification([
      'user_id' => $parentComment->user_id,
      'actor_id' => $actorId,
      'type' => 'comment_replied',
      'notifiable_type' => TopicComment::class,
      'notifiable_id' => $reply->id,
      'data' => [
        'reply_id' => $reply->id,
        'parent_comment_id' => $parentComment->id,
        'topic_id' => $topic->id,
        'topic_title' => $topic->title,
        'reply_excerpt' => $replyExcerpt,
        'is_anonymous' => (bool) $reply->is_anonymous,
        'url' => $topic->getUrl() . "#comment-{$reply->id}",
      ],
    ]);
  }

  /**
   * Create a notification for a topic being commented on.
   *
   * @param Topic $topic
   * @param TopicComment $comment The new comment
   * @param int $actorId User who created the comment
   * @return Notification|null
   */
  public static function createTopicCommentedNotification(Topic $topic, TopicComment $comment, int $actorId): ?Notification
  {
    // Don't notify if user comments on their own topic
    if ($topic->user_id === $actorId) {
      return null;
    }

    if (!self::shouldNotify($topic->user_id, 'topic_commented')) {
      return null;
    }

    $commentExcerpt = mb_substr(strip_tags($comment->comment ?? $comment->comment_html ?? ''), 0, 100);

    return self::createAndPushNotification([
      'user_id' => $topic->user_id,
      'actor_id' => $actorId,
      'type' => 'topic_commented',
      'notifiable_type' => TopicComment::class,
      'notifiable_id' => $comment->id,
      'data' => [
        'comment_id' => $comment->id,
        'topic_id' => $topic->id,
        'topic_title' => $topic->title,
        'comment_excerpt' => $commentExcerpt,
        'is_anonymous' => (bool) $comment->is_anonymous,
        'url' => $topic->getUrl() . "#comment-{$comment->id}",
      ],
    ]);
  }

  /**
   * Notify all followers of a user that they posted a new topic.
   * Skips anonymous posts, private posts, and followers who have blocked (or been blocked by) the author.
   */
  public static function notifyFollowersNewPost(\App\Models\Topic $topic): void
  {
    // Don't notify for anonymous, private or pending/rejected posts
    if ($topic->anonymous || $topic->privacy === 'private' || in_array($topic->status ?? 'approved', ['pending', 'rejected'])) {
      return;
    }

    $authorId = $topic->user_id;

    // Load followers in chunks to avoid memory issues on large follow lists
    \App\Models\Follower::where('followed_id', $authorId)
      ->select('follower_id')
      ->chunk(200, function ($followers) use ($topic, $authorId) {
        foreach ($followers as $follower) {
          $followerId = $follower->follower_id;

          // Skip if either side has blocked the other
          $blocked = \App\Models\UserBlock::where(function ($q) use ($authorId, $followerId) {
            $q->where('user_id', $authorId)->where('blocked_user_id', $followerId);
          })->orWhere(function ($q) use ($authorId, $followerId) {
            $q->where('user_id', $followerId)->where('blocked_user_id', $authorId);
          })->exists();

          if ($blocked) {
            continue;
          }

          if (!self::shouldNotify($followerId, 'new_post_from_following')) {
            continue;
          }

          self::createAndPushNotification([
            'user_id' => $followerId,
            'actor_id' => $authorId,
            'type' => 'new_post_from_following',
            'notifiable_type' => \App\Models\Topic::class,
            'notifiable_id' => $topic->id,
            'data' => [
              'topic_id' => $topic->id,
              'topic_title' => $topic->title,
              'url' => $topic->getUrl(),
            ],
          ]);
        }
      });
  }

  public static function createFollowedNotification(int $followedUserId, int $actorId): ?Notification
  {
    if ($followedUserId === $actorId || !self::shouldNotify($followedUserId, 'followed')) {
      return null;
    }

    return self::createAndPushNotification([
      'user_id' => $followedUserId,
      'actor_id' => $actorId,
      'type' => 'followed',
      'notifiable_type' => \App\Models\AuthAccount::class,
      'notifiable_id' => $actorId,
      'data' => [
        'url' => '/profile',
      ],
    ]);
  }

  /**
   * Create a notification for a user being mentioned.
   *
   * @param int $mentionedUserId
   * @param mixed $mentionable The entity where mention occurred (Topic or TopicComment)
   * @param int $actorId User who mentioned
   * @return Notification|null
   */
  public static function createMentionedNotification(int $mentionedUserId, $mentionable, int $actorId): ?Notification
  {
    // Don't notify if user mentions themselves
    if ($mentionedUserId === $actorId) {
      return null;
    }

    if (!self::shouldNotify($mentionedUserId, 'mentioned')) {
      return null;
    }

    $data = ['url' => '/'];
    $notifiableType = null;
    $notifiableId = null;

    if ($mentionable instanceof Topic) {
      $data = [
        'topic_id' => $mentionable->id,
        'topic_title' => $mentionable->title,
        'url' => $mentionable->getUrl(),
      ];
      $notifiableType = Topic::class;
      $notifiableId = $mentionable->id;
    } elseif ($mentionable instanceof TopicComment) {
      $topic = $mentionable->topic;
      $data = [
        'comment_id' => $mentionable->id,
        'topic_id' => $topic->id,
        'topic_title' => $topic->title,
        'is_anonymous' => (bool) $mentionable->is_anonymous,
        'url' => $topic->getUrl() . "#comment-{$mentionable->id}",
      ];
      $notifiableType = TopicComment::class;
      $notifiableId = $mentionable->id;
    }

    return self::createAndPushNotification([
      'user_id' => $mentionedUserId,
      'actor_id' => $actorId,
      'type' => 'mentioned',
      'notifiable_type' => $notifiableType,
      'notifiable_id' => $notifiableId,
      'data' => $data,
    ]);
  }

  /**
   * Create a notification for a user being mentioned in a chat message.
   *
   * @param int $mentionedUserId
   * @param Message $message The message where mention occurred
   * @param int $actorId User who mentioned
   * @return Notification|null
   */
  public static function createMentionedInMessageNotification(int $mentionedUserId, Message $message, int $actorId): ?Notification
  {
    if ($mentionedUserId === $actorId) {
      return null;
    }

    if (!self::shouldNotify($mentionedUserId, 'mentioned')) {
      return null;
    }

    return self::createAndPushNotification([
      'user_id' => $mentionedUserId,
      'actor_id' => $actorId,
      'type' => 'mentioned',
      'notifiable_type' => Message::class,
      'notifiable_id' => $message->id,
      'data' => [
        'message_id' => $message->id,
        'conversation_id' => $message->conversation_id,
        'content_excerpt' => $message->content ? \Illuminate\Support\Str::limit($message->content, 100) : null,
        'url' => '/chat?conversation=' . $message->conversation_id,
      ],
    ]);
  }

  /**
   * Create a notification for a user being added to a group conversation.
   *
   * @param int $userId The user who was added
   * @param \App\Models\Conversation $conversation
   * @param int $actorId User who added them
   * @return Notification|null
   */
  public static function createAddedToGroupNotification(int $userId, \App\Models\Conversation $conversation, int $actorId): ?Notification
  {
    if ($userId === $actorId) {
      return null;
    }

    if (!self::shouldNotify($userId, 'added_to_group')) {
      return null;
    }

    return self::createAndPushNotification([
      'user_id' => $userId,
      'actor_id' => $actorId,
      'type' => 'added_to_group',
      'notifiable_type' => \App\Models\Conversation::class,
      'notifiable_id' => $conversation->id,
      'data' => [
        'conversation_id' => $conversation->id,
        'conversation_name' => $conversation->name,
        'url' => '/chat?conversation=' . $conversation->id,
      ],
    ]);
  }

  /**
   * Create a notification for a user being removed from a group conversation.
   *
   * @param int $userId The user who was removed
   * @param \App\Models\Conversation $conversation
   * @param int $actorId User who removed them
   * @return Notification|null
   */
  public static function createRemovedFromGroupNotification(int $userId, \App\Models\Conversation $conversation, int $actorId): ?Notification
  {
    if ($userId === $actorId) {
      return null;
    }

    if (!self::shouldNotify($userId, 'removed_from_group')) {
      return null;
    }

    return self::createAndPushNotification([
      'user_id' => $userId,
      'actor_id' => $actorId,
      'type' => 'removed_from_group',
      'notifiable_type' => \App\Models\Conversation::class,
      'notifiable_id' => $conversation->id,
      'data' => [
        'conversation_id' => $conversation->id,
        'conversation_name' => $conversation->name,
      ],
    ]);
  }

  /**
   * Create a notification for a user being promoted/transferred to a group leadership
   * role (deputy or owner).
   *
   * @param int $userId The user whose role changed
   * @param \App\Models\Conversation $conversation
   * @param int $actorId User who made the change
   * @param string $role 'deputy' or 'owner'
   * @return Notification|null
   */
  public static function createGroupRoleChangedNotification(int $userId, \App\Models\Conversation $conversation, int $actorId, string $role): ?Notification
  {
    if ($userId === $actorId) {
      return null;
    }

    if (!self::shouldNotify($userId, 'group_role_changed')) {
      return null;
    }

    return self::createAndPushNotification([
      'user_id' => $userId,
      'actor_id' => $actorId,
      'type' => 'group_role_changed',
      'notifiable_type' => \App\Models\Conversation::class,
      'notifiable_id' => $conversation->id,
      'data' => [
        'conversation_id' => $conversation->id,
        'conversation_name' => $conversation->name,
        'role' => $role,
        'url' => '/chat?conversation=' . $conversation->id,
      ],
    ]);
  }

  /**
   * Create a notification for a conversation's chat background being changed
   * (private or group — never the public chat, which has no background).
   *
   * @param int $userId The participant being notified
   * @param \App\Models\Conversation $conversation
   * @param int $actorId User who changed the background
   * @return Notification|null
   */
  public static function createConversationBackgroundChangedNotification(int $userId, \App\Models\Conversation $conversation, int $actorId): ?Notification
  {
    if ($userId === $actorId) {
      return null;
    }

    if (!self::shouldNotify($userId, 'conversation_background_changed')) {
      return null;
    }

    return self::createAndPushNotification([
      'user_id' => $userId,
      'actor_id' => $actorId,
      'type' => 'conversation_background_changed',
      'notifiable_type' => \App\Models\Conversation::class,
      'notifiable_id' => $conversation->id,
      'data' => [
        'conversation_id' => $conversation->id,
        'conversation_name' => $conversation->name,
        'conversation_type' => $conversation->type,
        'url' => '/chat?conversation=' . $conversation->id,
      ],
    ]);
  }

  /**
   * Create a notification for a topic being pinned.
   *
   * @param Topic $topic
   * @return Notification|null
   */
  public static function createTopicPinnedNotification(Topic $topic): ?Notification
  {
    if (!self::shouldNotify($topic->user_id, 'topic_pinned')) {
      return null;
    }

    return self::createAndPushNotification([
      'user_id' => $topic->user_id,
      'actor_id' => null,  // System action
      'type' => 'topic_pinned',
      'notifiable_type' => Topic::class,
      'notifiable_id' => $topic->id,
      'data' => [
        'topic_id' => $topic->id,
        'topic_title' => $topic->title,
        'url' => $topic->getUrl(),
      ],
    ]);
  }

  /**
   * Create a notification for a topic being moved.
   *
   * @param Topic $topic
   * @param string $oldSubforumName
   * @param string $newSubforumName
   * @return Notification|null
   */
  public static function createTopicMovedNotification(Topic $topic, string $oldSubforumName, string $newSubforumName): ?Notification
  {
    if (!self::shouldNotify($topic->user_id, 'topic_moved')) {
      return null;
    }

    return self::createAndPushNotification([
      'user_id' => $topic->user_id,
      'actor_id' => null,  // System action
      'type' => 'topic_moved',
      'notifiable_type' => Topic::class,
      'notifiable_id' => $topic->id,
      'data' => [
        'topic_id' => $topic->id,
        'topic_title' => $topic->title,
        'old_subforum' => $oldSubforumName,
        'new_subforum' => $newSubforumName,
        'url' => $topic->getUrl(),
      ],
    ]);
  }

  /**
   * Create a notification for a topic being closed.
   *
   * @param Topic $topic
   * @return Notification|null
   */
  public static function createTopicClosedNotification(Topic $topic): ?Notification
  {
    if (!self::shouldNotify($topic->user_id, 'topic_closed')) {
      return null;
    }

    return self::createAndPushNotification([
      'user_id' => $topic->user_id,
      'actor_id' => null,  // System/admin action
      'type' => 'topic_closed',
      'notifiable_type' => Topic::class,
      'notifiable_id' => $topic->id,
      'data' => [
        'topic_id' => $topic->id,
        'topic_title' => $topic->title,
        'url' => $topic->getUrl(),
      ],
    ]);
  }

  /**
   * Create a system notification (rank up, badge, points, etc.).
   *
   * @param int $userId
   * @param string $type (rank_up, badge_earned, points_earned, etc.)
   * @param array $data Additional data
   * @return Notification|null
   */
  public static function createSystemNotification(int $userId, string $type, array $data = []): ?Notification
  {
    if (!self::shouldNotify($userId, $type)) {
      return null;
    }

    return self::createAndPushNotification([
      'user_id' => $userId,
      'actor_id' => null,  // System action
      'type' => $type,
      'notifiable_type' => null,
      'notifiable_id' => null,
      'data' => $data,
    ]);
  }

  /**
   * Create a notification about the state of a user's own content:
   * reported/hidden/deleted, and the AI moderation outcomes
   * (content_pending_review, content_approved, content_rejected).
   *
   * @param int $userId
   * @param string $type
   * @param mixed $content Topic or TopicComment
   * @param string $reason
   * @return Notification|null
   */
  public static function createContentModerationNotification(int $userId, string $type, $content, string $reason = ''): ?Notification
  {
    if (!self::shouldNotify($userId, $type)) {
      return null;
    }

    $data = ['reason' => $reason];

    // A story: no post to name or link to. `content_type` tells the clients
    // to word the notice for a story and open the user's own stories.
    if ($content instanceof \App\Models\Story) {
      return self::createAndPushNotification([
        'user_id' => $userId,
        'actor_id' => null,  // Admin action
        'type' => $type,
        'notifiable_type' => get_class($content),
        'notifiable_id' => $content->id,
        'data' => $data + [
          'content_type' => 'story',
          'story_id' => $content->id,
        ],
      ]);
    }

    $topic = $content instanceof TopicComment ? $content->topic : $content;

    if ($content instanceof TopicComment) {
      $data['comment_id'] = $content->id;
    }

    // A comment whose post is gone has nothing to link to - still worth
    // telling the author about, so fall through with no topic metadata
    // rather than dereferencing a null topic.
    if ($topic) {
      $data['topic_id'] = $topic->id;
      $data['topic_title'] = $topic->title;
      // An anonymous post lives under the literal /anonymous/ path, so the
      // clients must not build its URL from the author's real username -
      // that link 404s even for the author themselves.
      $data['topic_is_anonymous'] = (bool) $topic->anonymous;
      $authorUsername = $topic->anonymous ? 'anonymous' : ($topic->user?->username ?? 'unknown');
      $data['topic_author_username'] = $authorUsername;
      // Built here rather than via Topic::getUrl(), which always uses the
      // real username - the push-notification click handler follows this
      // `url` verbatim, so it has to be the /anonymous/ one too.
      $data['url'] = "/{$authorUsername}/posts/{$topic->id}-" . $topic->getSlug()
        . ($content instanceof TopicComment ? "#comment-{$content->id}" : '');
    }

    return self::createAndPushNotification([
      'user_id' => $userId,
      'actor_id' => null,  // Admin action
      'type' => $type,
      'notifiable_type' => get_class($content),
      'notifiable_id' => $content->id,
      'data' => $data,
    ]);
  }

  /**
   * An admin's moderation notice to a content's author: `content_warning`
   * (the content stays, the author is warned and the notice links to it) or
   * `content_deleted` (the content was removed; no link, only what it was).
   * Works for posts, comments, chat messages and stories. Always delivered,
   * whatever the user's notification settings - it is an official notice.
   *
   * @param string $type content_warning|content_deleted
   * @param string $contentType topic|comment|message|story
   * @param mixed  $content Topic|TopicComment|Message|Story (still loaded, even when about to be deleted)
   * @param string $note the admin's own words, optional
   */
  public static function createModerationActionNotification(int $userId, string $type, string $contentType, $content, string $note = ''): ?Notification
  {
    $linkable = $type === 'content_warning';
    $data = ['content_type' => $contentType, 'note' => $note];

    if ($content instanceof TopicComment || $content instanceof Topic) {
      $topic = $content instanceof TopicComment ? $content->topic : $content;
      $text = $content instanceof TopicComment ? $content->comment : $content->title;
      $data['excerpt'] = mb_substr(trim(strip_tags((string) $text)), 0, 120);
      if ($topic) {
        $data['topic_title'] = $topic->title;
      }
      if ($linkable && $topic) {
        $authorUsername = $topic->anonymous ? 'anonymous' : ($topic->user?->username ?? 'unknown');
        $data['topic_id'] = $topic->id;
        $data['topic_is_anonymous'] = (bool) $topic->anonymous;
        $data['topic_author_username'] = $authorUsername;
        $data['url'] = "/{$authorUsername}/posts/{$topic->id}-" . $topic->getSlug();
        if ($content instanceof TopicComment) {
          $data['comment_id'] = $content->id;
          $data['url'] .= "#comment-{$content->id}";
        }
      }
    } elseif ($content instanceof Message) {
      $data['excerpt'] = mb_substr(trim(strip_tags((string) $content->content)), 0, 120);
      if ($linkable) {
        $data['conversation_id'] = $content->conversation_id;
        $data['message_id'] = $content->id;
        $data['url'] = "/chat?conversation={$content->conversation_id}&message={$content->id}";
      }
    } elseif ($content instanceof Story) {
      if ($linkable) {
        $data['story_id'] = $content->id;
      }
      $data['url'] = '/';
    }

    $data['url'] = $data['url'] ?? '/';
    // Body of the push (and a fallback text for old clients): the admin's
    // note when there is one, else what the content said.
    $data['message'] = $note !== '' ? $note : ($data['excerpt'] ?? '');

    return self::createAndPushNotification([
      'user_id' => $userId,
      'actor_id' => null, // Admin action
      'type' => $type,
      'notifiable_type' => $linkable ? get_class($content) : null,
      'notifiable_id' => $linkable ? $content->id : null,
      'data' => $data,
    ]);
  }

  /**
   * Create a welcome notification for a user.
   *
   * @param int $userId
   * @return Notification|null
   */
  public static function createWelcomeNotification(int $userId): ?Notification
  {
    return self::createAndPushNotification([
      'user_id' => $userId,
      'actor_id' => null,  // System action
      'type' => 'system_message',
      'notifiable_type' => null,
      'notifiable_id' => null,
      'data' => [
        'message' => 'Chào mừng bạn đến với Diễn đàn học sinh Chuyên Biên Hòa! Hãy cùng chia sẻ, học hỏi và kết nối với những người bạn tuyệt vời nơi đây.',
        'url' => '/',
      ],
    ]);
  }

  /**
   * Parse mentions from text (@username).
   *
   * @param string $text
   * @return array Array of usernames (without @)
   */
  public static function parseMentions(string $text): array
  {
    preg_match_all('/@([\w.-]+)/', $text, $matches);
    return array_unique($matches[1] ?? []);
  }

  /**
   * Resolve @mention tokens in text to validated user records.
   *
   * @param string $text Raw message/comment text
   * @param array|null $allowedUserIds If set, only users whose IDs are in this list are returned (e.g. conversation participants)
   * @return array<array{username:string,user_id:int}> Valid mentioned users
   */
  public static function resolveMentions(string $text, ?array $allowedUserIds = null): array
  {
    $usernames = self::parseMentions($text);
    if (empty($usernames)) {
      return [];
    }

    $result = [];

    // Handle @all as a special reserved mention
    if (in_array('all', $usernames)) {
      $result[] = ['username' => 'all', 'user_id' => null];
    }

    $regularUsernames = array_filter($usernames, fn($u) => $u !== 'all');

    if (!empty($regularUsernames)) {
      $query = \App\Models\AuthAccount::whereIn('username', $regularUsernames)
        ->where('is_ai', false)
        ->with('profile')
        ->select('id', 'username');

      if ($allowedUserIds !== null) {
        $query->whereIn('id', $allowedUserIds);
      }

      foreach ($query->get() as $u) {
        $result[] = ['username' => $u->username, 'user_id' => $u->id];
      }
    }

    return $result;
  }

  /**
   * Create a notification for a story being reacted to.
   *
   * @param Story $story
   * @param int $actorId User who reacted to the story
   * @param string $reactionType Type of reaction (like, love, haha, wow, sad, angry)
   * @return Notification|null
   */
  public static function createStoryReactionNotification(Story $story, int $actorId, string $reactionType): ?Notification
  {
    // Don't notify if user reacts to their own story
    if ($story->user_id === $actorId) {
      return null;
    }

    if (!self::shouldNotify($story->user_id, 'story_reacted')) {
      return null;
    }

    // Map reaction types to emoji for display
    $reactionEmojis = [
      'like' => '👍',
      'love' => '❤️',
      'haha' => '😆',
      'wow' => '😮',
      'sad' => '😢',
      'angry' => '😡',
    ];

    return self::createAndPushNotification([
      'user_id' => $story->user_id,
      'actor_id' => $actorId,
      'type' => 'story_reacted',
      'notifiable_type' => Story::class,
      'notifiable_id' => $story->id,
      'data' => [
        'story_id' => $story->id,
        'reaction_type' => $reactionType,
        'reaction_emoji' => $reactionEmojis[$reactionType] ?? '👍',
        'url' => '/',  // Will navigate to story in mobile app
      ],
    ]);
  }

  /**
   * Create a notification for a user tagged with a mention sticker on a story.
   *
   * Uses the existing 'mentioned' type (so notification settings and the
   * clients' mention handling apply) and carries story_id so the apps can
   * open the story itself.
   *
   * @param Story $story The story the mention sticker is on
   * @param int $mentionedUserId User that was tagged
   * @param int $actorId User who posted the story
   * @return Notification|null
   */
  public static function createStoryMentionNotification(Story $story, int $mentionedUserId, int $actorId): ?Notification
  {
    if ($mentionedUserId === $actorId) {
      return null;
    }

    if (!self::shouldNotify($mentionedUserId, 'mentioned')) {
      return null;
    }

    return self::createAndPushNotification([
      'user_id' => $mentionedUserId,
      'actor_id' => $actorId,
      'type' => 'mentioned',
      'notifiable_type' => Story::class,
      'notifiable_id' => $story->id,
      'data' => [
        'story_id' => $story->id,
        'url' => '/',  // Will navigate to the story in the mobile app
      ],
    ]);
  }

  /**
   * Create a notification for a chat message being reacted to.
   *
   * @param Message $message
   * @param int $actorId User who reacted to the message
   * @param string $reactionType Type of reaction (like, love, haha, wow, sad, angry)
   * @return Notification|null
   */
  public static function createMessageReactionNotification(Message $message, int $actorId, string $reactionType): ?Notification
  {
    // Don't notify if user reacts to their own message, or the message has no owner (guest message)
    if (!$message->user_id || $message->user_id === $actorId) {
      return null;
    }

    if (!self::shouldNotify($message->user_id, 'message_reacted')) {
      return null;
    }

    // Map reaction types to emoji for display
    $reactionEmojis = [
      'like' => '👍',
      'love' => '❤️',
      'haha' => '😆',
      'wow' => '😮',
      'sad' => '😢',
      'angry' => '😡',
    ];

    return self::createAndPushNotification([
      'user_id' => $message->user_id,
      'actor_id' => $actorId,
      'type' => 'message_reacted',
      'notifiable_type' => Message::class,
      'notifiable_id' => $message->id,
      'data' => [
        'message_id' => $message->id,
        'conversation_id' => $message->conversation_id,
        'reaction_type' => $reactionType,
        'reaction_emoji' => $reactionEmojis[$reactionType] ?? '👍',
        'message_content' => $message->content ? \Illuminate\Support\Str::limit($message->content, 100) : null,
        'url' => '/chat?conversation=' . $message->conversation_id,
      ],
    ]);
  }

  /**
   * Create a notification when someone replies to a user's message in a conversation.
   *
   * @param Message $originalMessage The message being replied to
   * @param Message $replyMessage The new reply message
   * @param int $actorId User who sent the reply
   * @return Notification|null
   */
  public static function createMessageReplyNotification(Message $originalMessage, Message $replyMessage, int $actorId): ?Notification
  {
    // Don't notify if user replies to their own message or original has no owner (guest)
    if (!$originalMessage->user_id || $originalMessage->user_id === $actorId) {
      return null;
    }

    // Yoyo AI answers every message by quoting it, so a "Yoyo đã trả lời tin
    // nhắn của bạn" notification would pile up after every single turn. The
    // reply already shows in the chat (and its chat push), so AI accounts
    // never create this notification.
    if (\App\Models\AuthAccount::whereKey($actorId)->value('is_ai')) {
      return null;
    }

    if (!self::shouldNotify($originalMessage->user_id, 'message_replied')) {
      return null;
    }

    return self::createAndPushNotification([
      'user_id' => $originalMessage->user_id,
      'actor_id' => $actorId,
      'type' => 'message_replied',
      'notifiable_type' => Message::class,
      'notifiable_id' => $replyMessage->id,
      'data' => [
        'reply_message_id' => $replyMessage->id,
        'original_message_id' => $originalMessage->id,
        'conversation_id' => $originalMessage->conversation_id,
        'original_content' => $originalMessage->content ? \Illuminate\Support\Str::limit($originalMessage->content, 100) : null,
        'reply_content' => $replyMessage->content ? \Illuminate\Support\Str::limit($replyMessage->content, 100) : null,
        'url' => '/chat?conversation=' . $originalMessage->conversation_id,
      ],
    ]);
  }

  /**
   * Create a notification for a story being replied to.
   *
   * @param Story $story
   * @param Message $message The reply message
   * @param int $actorId User who replied to the story
   * @return Notification|null
   */
  public static function createStoryReplyNotification(Story $story, Message $message, int $actorId): ?Notification
  {
    // Don't notify if user replies to their own story
    if ($story->user_id === $actorId) {
      return null;
    }

    if (!self::shouldNotify($story->user_id, 'story_replied')) {
      return null;
    }

    $messageExcerpt = mb_substr($message->content, 0, 100);

    return self::createAndPushNotification([
      'user_id' => $story->user_id,
      'actor_id' => $actorId,
      'type' => 'story_replied',
      'notifiable_type' => Message::class,
      'notifiable_id' => $message->id,
      'data' => [
        'story_id' => $story->id,
        'message_id' => $message->id,
        'conversation_id' => $message->conversation_id,
        'message_excerpt' => $messageExcerpt,
        'url' => '/chat?conversation=' . $message->conversation_id,  // Will navigate to conversation in mobile app
      ],
    ]);
  }

  /**
   * Create a notification for a study material being purchased.
   *
   * @param \App\Models\StudyMaterial $material
   * @param \App\Models\AuthAccount $buyer
   * @return Notification|null
   */
  public static function createStudyMaterialPurchasedNotification(\App\Models\StudyMaterial $material, \App\Models\AuthAccount $buyer): ?Notification
  {
    // Don't notify if user buys their own material (should be prevented by controller anyway)
    if ($material->user_id === $buyer->id) {
      return null;
    }

    if (!self::shouldNotify($material->user_id, 'study_material_purchased')) {
      return null;
    }

    $notification = self::createAndPushNotification([
      'user_id' => $material->user_id,
      'actor_id' => $buyer->id,
      'type' => 'study_material_purchased',
      'notifiable_type' => \App\Models\StudyMaterial::class,
      'notifiable_id' => $material->id,
      'data' => [
        'material_id' => $material->id,
        'material_title' => $material->title,
        'buyer_name' => $buyer->profile->profile_name ?? $buyer->username,
        'price' => $material->price,
        'url' => "/explore/study-materials/{$material->id}",
      ],
    ]);

    // Send Email if settings allow
    $settings = NotificationSettings::where('user_id', $material->user_id)->first();
    if (!$settings || $settings->notify_email_social) {
      try {
        $author = \App\Models\AuthAccount::find($material->user_id);
        if ($author && $author->email) {
          \Illuminate\Support\Facades\Mail::to($author->email)
            ->queue(new \App\Mail\StudyMaterialPurchasedMail($material, $buyer));
        }
      } catch (\Exception $e) {
        \Illuminate\Support\Facades\Log::error('Failed to send purchase email notification', [
          'error' => $e->getMessage(),
        ]);
      }
    }

    return $notification;
  }

  /**
   * Create a notification for a member receiving gifted points.
   *
   * @param int $recipientId
   * @param int $senderId
   * @param int $amount
   * @param string $message Optional note from the sender
   * @param Topic|null $topic Topic the gift was made from, if any
   * @return Notification|null
   */
  public static function createPointsGiftedNotification(int $recipientId, int $senderId, int $amount, string $message = '', ?Topic $topic = null): ?Notification
  {
    if ($recipientId === $senderId) {
      return null;
    }

    if (!self::shouldNotify($recipientId, 'points_gifted')) {
      return null;
    }

    return self::createAndPushNotification([
      'user_id' => $recipientId,
      'actor_id' => $senderId,
      'type' => 'points_gifted',
      'notifiable_type' => $topic ? Topic::class : null,
      'notifiable_id' => $topic?->id,
      'data' => [
        'amount' => $amount,
        'message' => $message !== '' ? $message : null,
        'topic_id' => $topic?->id,
        'topic_title' => $topic?->title,
        'url' => '/wallet',
      ],
    ]);
  }

  /**
   * Create a notification for a study material being rated.
   *
   * @param \App\Models\StudyMaterial $material
   * @param \App\Models\AuthAccount $rater
   * @param \App\Models\StudyMaterialRating $rating
   * @return Notification|null
   */
  public static function createStudyMaterialRatedNotification(\App\Models\StudyMaterial $material, \App\Models\AuthAccount $rater, \App\Models\StudyMaterialRating $rating): ?Notification
  {
    // Don't notify if user rates their own material
    if ($material->user_id === $rater->id) {
      return null;
    }

    if (!self::shouldNotify($material->user_id, 'study_material_rated')) {
      return null;
    }

    $notification = self::createAndPushNotification([
      'user_id' => $material->user_id,
      'actor_id' => $rater->id,
      'type' => 'study_material_rated',
      'notifiable_type' => \App\Models\StudyMaterial::class,
      'notifiable_id' => $material->id,
      'data' => [
        'material_id' => $material->id,
        'material_title' => $material->title,
        'rater_name' => $rater->profile->profile_name ?? $rater->username,
        'rating' => $rating->rating,
        'comment' => $rating->comment,
        'url' => "/explore/study-materials/{$material->id}",
      ],
    ]);

    // Send Email if settings allow
    $settings = NotificationSettings::where('user_id', $material->user_id)->first();
    if (!$settings || $settings->notify_email_social) {
      try {
        $author = \App\Models\AuthAccount::find($material->user_id);
        if ($author && $author->email) {
          \Illuminate\Support\Facades\Mail::to($author->email)
            ->queue(new \App\Mail\StudyMaterialRatedMail($material, $rater, $rating));
        }
      } catch (\Exception $e) {
        \Illuminate\Support\Facades\Log::error('Failed to send rating email notification', [
          'error' => $e->getMessage(),
        ]);
      }
    }

    return $notification;
  }

  /**
   * Tell every admin that a post/comment is sitting in the moderation queue
   * waiting on a human.
   *
   * The content itself is still hidden at this point, so the notification
   * deliberately links to /admin/moderation rather than to the post: the
   * queue is where an admin can actually act on it. Keeping `topic_id` out
   * of `data` is what makes the clients route there (see
   * buildNotificationTargetUrl on web / notificationRouting on mobile).
   *
   * The author is skipped when they are an admin themselves - nobody needs
   * to be paged about their own post - but the other admins still get it.
   *
   * @param  \App\Models\Topic|\App\Models\TopicComment  $content
   * @param  string  $contentType  'topic' | 'comment'
   * @param  string  $reason       The AI's reason for flagging it
   * @return void
   */
  public static function notifyAdminsPendingModeration($content, string $contentType, string $reason = ''): void
  {
    // Only what the alert itself needs to read - the queue page already
    // carries the full snapshot, so there's no point copying the content
    // into a notification row per admin.
    $data = [
      'content_type' => $contentType,
      'content_id' => $content->id,
      'author_username' => $content->user?->username,
      'reason' => $reason,
      'url' => '/admin/moderation',
    ];

    $admins = \App\Models\AuthAccount::staff()
      ->where('id', '!=', $content->user_id)
      ->get();

    $baseUrl = rtrim(config('app.ui_url', env('APP_UI_URL', 'http://localhost:3000')), '/');

    foreach ($admins as $admin) {
      try {
        self::createAndPushNotification([
          'user_id' => $admin->id,
          'actor_id' => null,  // System action
          'type' => 'moderation_pending',
          'notifiable_type' => get_class($content),
          'notifiable_id' => $content->id,
          'data' => $data,
        ]);
      } catch (\Throwable $e) {
        // Never let a failed admin alert break the user's post/comment.
        \Illuminate\Support\Facades\Log::error('Failed to notify admin of pending moderation', [
          'admin_id' => $admin->id,
          'content_type' => $contentType,
          'content_id' => $content->id,
          'error' => $e->getMessage(),
        ]);
      }

      if ($admin->email) {
        try {
          \Illuminate\Support\Facades\Mail::to($admin->email)->queue(new \App\Mail\AdminModerationPendingMail(
            $admin,
            $contentType,
            $content->user?->username,
            $reason,
            $baseUrl . '/admin/moderation',
          ));
        } catch (\Throwable $e) {
          \Illuminate\Support\Facades\Log::error('Failed to send admin moderation pending email', [
            'admin_id' => $admin->id,
            'content_type' => $contentType,
            'content_id' => $content->id,
            'error' => $e->getMessage(),
          ]);
        }
      }
    }
  }

  /**
   * Notify all admins about a system event.
   *
   * @param string $title
   * @param string $message
   * @param array $data
   * @return void
   */
  public static function notifyAdmins(string $title, string $message, array $data = []): void
  {
    $admins = \App\Models\AuthAccount::staff()->get();

    foreach ($admins as $admin) {
      self::createAndPushNotification([
        'user_id' => $admin->id,
        'actor_id' => null,
        'type' => 'system_alert',
        'notifiable_type' => null,
        'notifiable_id' => null,
        'data' => array_merge([
          'title' => $title,
          'message' => $message,
          'url' => '/admin/dashboard'
        ], $data),
      ]);

      // Send Email to Admin (Mockup/Placeholder)

      /*
       * try {
       *    if ($admin->email) {
       *        \Illuminate\Support\Facades\Mail::raw($message, function ($msg) use ($admin, $title) {
       *            $msg->to($admin->email)->subject('[Admin Alert] ' . $title);
       *        });
       *    }
       * } catch (\Exception $e) {
       *     \Illuminate\Support\Facades\Log::error('Failed to send admin email alert', ['error' => $e->getMessage()]);
       * }
       */
    }
  }
}
