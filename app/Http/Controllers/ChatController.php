<?php

namespace App\Http\Controllers;

use App\Events\MessageDeleted;
use App\Events\MessageEdited;
use App\Jobs\ProcessImageCompression;
use App\Jobs\ProcessVideoCompression;
use App\Events\MessageReacted;
use App\Events\MessageRead;
use App\Events\MessageRecalled;
use App\Events\MessageSent;
use App\Models\AuthAccount;
use App\Models\Conversation;
use App\Models\ConversationUserSetting;
use App\Models\Message;
use App\Models\MessageReaction;
use App\Models\NotificationSettings;
use App\Models\Topic;
use App\Models\ConversationBackgroundHistory;
use App\Models\UserBlock;
use App\Support\UserBlocks;
use App\Models\UserContent;
use App\Services\NotificationService;
use App\Services\PushNotificationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use App\Services\ProfileThemeService;

/**
 * Handles all chat-related functionalities, including conversations and messages.
 */
class ChatController extends Controller
{
  /**
   * Get all conversations for the authenticated user.
   *
   * @return \Illuminate\Http\JsonResponse
   */
  public function getConversations()
  {
    $user = Auth::user();
    // Private conversations with a participant blocked in EITHER direction
    // are dropped entirely below (the blocked side must not keep seeing the
    // thread either). Group/public chats stay visible - their "latest
    // message" preview still needs to skip a message from someone blocked,
    // otherwise it leaks the blocked user's text even though opening the
    // conversation itself already hides it.
    $blockedEitherWayIds = UserBlocks::eitherWayIds((int) $user->id);

    // The viewer's own list settings (pin / archive / mute / unread / delete
    // for me), keyed by conversation id. Every chat comes back with its
    // is_archived flag (other screens - forward, share, "message this user" -
    // look conversations up in this list); ?archived=1 / ?archived=0 limits it
    // to the archived / inbox ones.
    ConversationUserSetting::ensureTable();
    $listSettings = ConversationUserSetting::where('user_id', $user->id)->get()->keyBy('conversation_id');
    $archivedView = request()->has('archived') ? request()->boolean('archived') : null;

    $conversations = Conversation::whereHas('participants', function ($query) use ($user) {
      $query->where('user_id', $user->id);
    })
      ->orderBy('updated_at', 'desc')
      ->with(['participants.profile', 'latestMessage.user.profile', 'backgroundContent'])
      ->get()
      ->filter(function ($conversation) use ($blockedEitherWayIds, $user) {
        if ($conversation->type === 'private') {
          foreach ($conversation->participants as $participant) {
            if ($participant->id !== $user->id && in_array((int) $participant->id, $blockedEitherWayIds, true)) {
              return false;
            }
          }
        }
        return true;
      })
      ->values()  // Reset keys after filter
      ->map(function ($conversation) use ($user, $blockedEitherWayIds, $listSettings) {
        $setting = $listSettings->get($conversation->id);
        $clearedAt = $setting?->cleared_at;
        // Private chats only ever show "the other person", so participants
        // there deliberately excludes you. Groups need the real member count
        // (including yourself) — otherwise it always reads one member short
        // compared to Group Info, which does include you.
        $displayParticipants = $conversation->type === 'group'
          ? $conversation->participants->reject(fn($p) => in_array((int) $p->id, $blockedEitherWayIds, true))->values()
          : $conversation->participants->where('id', '!=', $user->id)->values();

        $previewMessage = $this->previewSafeLatestMessage($conversation, $blockedEitherWayIds);
        // "Deleted for me": nothing from before the delete shows in the preview.
        if ($previewMessage && $clearedAt && $previewMessage->created_at && $previewMessage->created_at->lte($clearedAt)) {
          $previewMessage = null;
        }

        return [
          'id' => $conversation->id,
          'type' => $conversation->type,
          'name' => $conversation->type === 'group' ? $conversation->name : null,
          'avatar_url' => $conversation->type === 'group' && $conversation->avatar_url
            ? $this->absoluteStorageUrl($conversation->avatar_url)
            : null,
          'background_url' => $conversation->is_public
            ? null
            : $this->absoluteStorageUrl($conversation->backgroundContent->file_path ?? null),
          'participants' => $displayParticipants->map(function ($participant) {
            return [
              'id' => $participant->id,
              'username' => $participant->username,
              'profile_name' => $participant->profile->profile_name ?? $participant->username,
              'avatar_url' => $participant->avatarUrl(),
              'profile_theme' => ProfileThemeService::forAuthor($participant),
            ];
          }),
          'latest_message' => $previewMessage ? [
            'content' => $previewMessage->content,
            'type' => $previewMessage->type,
            'metadata' => $previewMessage->metadata,
            'sender' => $previewMessage->user
              ? $previewMessage->user->username
              : ($previewMessage->type === 'system' ? 'system' : ($previewMessage->guest_name ?? 'Ẩn danh')),
            // A private (1-on-1) conversation's thread header shows the
            // other participant's name, and this preview omits any sender
            // prefix for their messages on the assumption there's only ever
            // one possible "not me" sender there - which stops being true
            // when Yoyo AI also posts into that same conversation (e.g. a
            // reply to someone's /ai). Without these, the AI's reply reads
            // as if the human partner said it.
            'sender_is_ai' => $previewMessage->user ? (bool) $previewMessage->user->is_ai : false,
            'sender_profile_name' => $previewMessage->user
              ? ($previewMessage->user->profile->profile_name ?? $previewMessage->user->username)
              : null,
            'is_myself' => $previewMessage->user_id === $user->id,
            'is_read' => $this->isMessageReadByOthers($conversation, $previewMessage, $user->id),
            'read_at' => $previewMessage->read_at ? $previewMessage->read_at->toISOString() : null,
            'is_recalled' => (bool) $previewMessage->is_recalled,
            'created_at' => $previewMessage->created_at ? $previewMessage->created_at->toISOString() : null,
            'created_at_human' => $previewMessage->created_at ? $previewMessage->created_at->diffForHumans() : null,
          ] : null,
          'unread_count' => $conversation->unreadMessagesCount($user->id, $clearedAt),
          '_latest_at' => $conversation->latestMessage?->created_at,
        ];
      });

    // Always include the public chat "Tán gẫu linh tinh" for all users
    $publicChat = Conversation::where('is_public', true)
      ->with(['participants.profile', 'latestMessage.user.profile'])
      ->first();

    if ($publicChat) {
      // Check if public chat is already in the conversations list
      $publicChatExists = $conversations->contains(function ($conv) use ($publicChat) {
        return $conv['id'] === $publicChat->id;
      });

      if (!$publicChatExists) {
        // Get all participants (for public chat, we don't exclude the current user)
        $allParticipants = $publicChat->participants->map(function ($participant) {
          return [
            'id' => $participant->id,
            'username' => $participant->username,
            'profile_name' => $participant->profile->profile_name ?? $participant->username,
            'avatar_url' => $participant->avatarUrl(),
            'profile_theme' => ProfileThemeService::forAuthor($participant),
          ];
        });

        // Add public chat to conversations
        $publicPreviewMessage = $this->previewSafeLatestMessage($publicChat, $blockedEitherWayIds);
        $publicChatData = [
          'id' => $publicChat->id,
          'type' => $publicChat->type,
          'name' => $publicChat->name,
          'avatar_url' => null,
          'participants' => $allParticipants,
          'latest_message' => $publicPreviewMessage ? [
            'content' => $publicPreviewMessage->content,
            'type' => $publicPreviewMessage->type,
            'metadata' => $publicPreviewMessage->metadata,
            'sender' => $publicPreviewMessage->user ? $publicPreviewMessage->user->username : ($publicPreviewMessage->guest_name ?? 'Ẩn danh'),
            'sender_is_ai' => $publicPreviewMessage->user ? (bool) $publicPreviewMessage->user->is_ai : false,
            'sender_profile_name' => $publicPreviewMessage->user
              ? ($publicPreviewMessage->user->profile->profile_name ?? $publicPreviewMessage->user->username)
              : null,
            'is_myself' => $publicPreviewMessage->user_id === $user->id,
            'is_read' => $this->isMessageReadByOthers($publicChat, $publicPreviewMessage, $user->id),
            'read_at' => $publicPreviewMessage->read_at ? $publicPreviewMessage->read_at->toISOString() : null,
            'is_recalled' => (bool) $publicPreviewMessage->is_recalled,
            'created_at' => $publicPreviewMessage->created_at ? $publicPreviewMessage->created_at->toISOString() : null,
            'created_at_human' => $publicPreviewMessage->created_at ? $publicPreviewMessage->created_at->diffForHumans() : null,
          ] : null,
          'unread_count' => $publicChat->unreadMessagesCount($user->id),
          '_latest_at' => $publicChat->latestMessage?->created_at,
        ];

        // Prepend public chat to the beginning of the list
        $conversations = $conversations->prepend($publicChatData);
      }
    }

    $conversations = $this->applyListSettings($conversations, $listSettings, $archivedView);

    return response()->json($conversations->values());
  }

  /**
   * Applies the viewer's list settings to the formatted conversations list:
   * drops conversations deleted-for-me with nothing new since, optionally keeps
   * only the archived (or only the non-archived) ones, adds the per-user flags, bumps
   * "marked as unread" chats to an unread count of at least 1, and moves
   * pinned chats to the top (most recently pinned first).
   */
  private function applyListSettings($conversations, $listSettings, ?bool $archivedView)
  {
    $result = $conversations
      ->map(function ($item) use ($listSettings) {
        $setting = $listSettings->get($item['id']);
        $latestAt = $item['_latest_at'] ?? null;
        unset($item['_latest_at']);

        $isArchived = $setting ? $setting->isArchivedFor($latestAt) : false;
        $isPinned = $setting && $setting->pinned_at !== null;
        $isMuted = $setting ? $setting->isMuted() : false;
        $markedUnread = $setting ? (bool) $setting->marked_unread : false;

        $item['is_pinned'] = $isPinned;
        $item['pinned_at'] = $isPinned ? $setting->pinned_at->toISOString() : null;
        $item['is_archived'] = $isArchived;
        $item['is_muted'] = $isMuted;
        $item['muted_until'] = $isMuted ? $setting->muted_until->toISOString() : null;
        $item['is_muted_forever'] = $isMuted && $setting->isMutedForever();
        $item['is_marked_unread'] = $markedUnread;
        if ($markedUnread && ($item['unread_count'] ?? 0) < 1) {
          $item['unread_count'] = 1;
        }

        // Deleted for me and no new message since -> gone from the list.
        $item['_hidden'] = $setting && $setting->cleared_at !== null && $item['latest_message'] === null;

        return $item;
      })
      ->filter(fn($item) => !$item['_hidden'] && ($archivedView === null || $item['is_archived'] === $archivedView))
      ->map(function ($item) {
        unset($item['_hidden']);
        return $item;
      })
      ->values();

    // Stable sort: pinned first (newest pin first), the rest keep their order.
    $pinned = $result->filter(fn($item) => $item['is_pinned'])
      ->sortByDesc(fn($item) => $item['pinned_at'])
      ->values();
    $rest = $result->reject(fn($item) => $item['is_pinned'])->values();

    return $pinned->concat($rest)->values();
  }

  /**
   * Conversation the viewer may change their own list settings for: one they
   * take part in, or the public chat.
   */
  private function conversationForListSettings($conversationId, $user): ?Conversation
  {
    $conversation = Conversation::find($conversationId);
    if (!$conversation || !$conversation->isAccessibleBy($user->id)) {
      return null;
    }

    return $conversation;
  }

  private function formatListSettings(?ConversationUserSetting $setting, Conversation $conversation): array
  {
    $latestAt = $conversation->latestMessage?->created_at;
    $isMuted = $setting ? $setting->isMuted() : false;

    return [
      'conversation_id' => $conversation->id,
      'is_pinned' => $setting && $setting->pinned_at !== null,
      'pinned_at' => $setting?->pinned_at?->toISOString(),
      'is_archived' => $setting ? $setting->isArchivedFor($latestAt) : false,
      'is_muted' => $isMuted,
      'muted_until' => $isMuted ? $setting->muted_until->toISOString() : null,
      'is_muted_forever' => $isMuted && $setting->isMutedForever(),
      'is_marked_unread' => $setting ? (bool) $setting->marked_unread : false,
    ];
  }

  /**
   * GET /chat/conversations/{id}/settings - the viewer's list settings.
   */
  public function getConversationSettings($conversationId)
  {
    ConversationUserSetting::ensureTable();
    $user = Auth::user();
    $conversation = $this->conversationForListSettings($conversationId, $user);
    if (!$conversation) {
      return response()->json(['message' => 'Không tìm thấy cuộc trò chuyện.'], 404);
    }

    $setting = ConversationUserSetting::where('conversation_id', $conversation->id)
      ->where('user_id', $user->id)
      ->first();

    return response()->json($this->formatListSettings($setting, $conversation));
  }

  /**
   * PUT /chat/conversations/{id}/settings - change the viewer's own list
   * settings for one conversation. Every field is optional:
   *   pinned: bool, archived: bool, unread: bool,
   *   muted: bool + mute_minutes: int|null (null/absent = until turned back on).
   */
  public function updateConversationSettings(Request $request, $conversationId)
  {
    ConversationUserSetting::ensureTable();
    $user = Auth::user();
    $conversation = $this->conversationForListSettings($conversationId, $user);
    if (!$conversation) {
      return response()->json(['message' => 'Không tìm thấy cuộc trò chuyện.'], 404);
    }

    $validated = $request->validate([
      'pinned' => 'sometimes|boolean',
      'archived' => 'sometimes|boolean',
      'unread' => 'sometimes|boolean',
      'muted' => 'sometimes|boolean',
      'mute_minutes' => 'nullable|integer|min:1|max:525600',
    ]);

    $setting = ConversationUserSetting::firstOrNew([
      'conversation_id' => $conversation->id,
      'user_id' => $user->id,
    ]);

    if (array_key_exists('pinned', $validated)) {
      if ($validated['pinned']) {
        $pinnedCount = ConversationUserSetting::where('user_id', $user->id)
          ->whereNotNull('pinned_at')
          ->where('conversation_id', '!=', $conversation->id)
          ->count();
        if (!$setting->pinned_at && $pinnedCount >= 10) {
          return response()->json(['message' => 'Bạn chỉ có thể ghim tối đa 10 cuộc trò chuyện.', 'code' => 'pin_limit'], 422);
        }
        $setting->pinned_at = $setting->pinned_at ?? now();
        // A pinned chat lives in the inbox.
        $setting->archived_at = null;
      } else {
        $setting->pinned_at = null;
      }
    }

    if (array_key_exists('archived', $validated)) {
      if ($validated['archived']) {
        $setting->archived_at = now();
        $setting->pinned_at = null;
      } else {
        $setting->archived_at = null;
      }
    }

    if (array_key_exists('unread', $validated)) {
      $setting->marked_unread = (bool) $validated['unread'];
      if (!$validated['unread']) {
        $this->markReadForViewer($conversation, $user);
      }
    }

    if (array_key_exists('muted', $validated)) {
      if ($validated['muted']) {
        $minutes = $validated['mute_minutes'] ?? null;
        $setting->muted_until = $minutes
          ? now()->addMinutes((int) $minutes)
          : Carbon::parse(ConversationUserSetting::MUTED_FOREVER);
      } else {
        $setting->muted_until = null;
      }
    }

    $setting->save();

    return response()->json($this->formatListSettings($setting, $conversation));
  }

  /**
   * DELETE /chat/conversations/{id} - "delete for me": hides the whole
   * history from the viewer (the others keep theirs) and drops the chat from
   * the list until someone sends a new message. Not for the public chat.
   */
  public function deleteConversationForMe($conversationId)
  {
    ConversationUserSetting::ensureTable();
    $user = Auth::user();
    $conversation = Conversation::find($conversationId);
    if (!$conversation || !$conversation->hasParticipant($user->id)) {
      return response()->json(['message' => 'Không tìm thấy cuộc trò chuyện.'], 404);
    }
    if ($conversation->is_public) {
      return response()->json(['message' => 'Không thể xóa nhóm chat chung.'], 422);
    }

    $setting = ConversationUserSetting::firstOrNew([
      'conversation_id' => $conversation->id,
      'user_id' => $user->id,
    ]);
    $setting->cleared_at = now();
    $setting->pinned_at = null;
    $setting->archived_at = null;
    $setting->marked_unread = false;
    $setting->save();

    $conversation->participants()
      ->where('user_id', $user->id)
      ->update(['last_read_at' => now()]);

    return response()->json(['message' => 'Đã xóa cuộc trò chuyện.']);
  }

  /**
   * Moves the viewer's own read bookmark (and, with read receipts on, marks
   * the others' messages read) - shared by "mark as read" from the list.
   */
  private function markReadForViewer(Conversation $conversation, $user): void
  {
    if (!$conversation->hasParticipant($user->id)) {
      return;
    }

    $conversation
      ->participants()
      ->where('user_id', $user->id)
      ->update(['last_read_at' => now()]);

    $settings = NotificationSettings::where('user_id', $user->id)->first();
    $readReceiptsEnabled = $settings ? ($settings->chat_read_receipts ?? true) : true;
    if ($readReceiptsEnabled) {
      $updated = $conversation
        ->messages()
        ->where('user_id', '!=', $user->id)
        ->whereNull('read_at')
        ->update(['read_at' => now()]);
      if ($updated > 0) {
        broadcast(new MessageRead($conversation->id, $user->id))->toOthers();
      }
    }
  }

  /**
   * Clears "mark as unread" once the viewer actually opens / reads the chat.
   */
  private function clearMarkedUnread(int $conversationId, int $userId): void
  {
    ConversationUserSetting::ensureTable();
    ConversationUserSetting::where('conversation_id', $conversationId)
      ->where('user_id', $userId)
      ->where('marked_unread', true)
      ->update(['marked_unread' => false]);
  }

  /**
   * When the viewer deleted this conversation for themselves, the moment they
   * did (messages up to it are hidden from them), else null.
   */
  private function clearedAtFor(int $conversationId, int $userId)
  {
    ConversationUserSetting::ensureTable();
    return ConversationUserSetting::where('conversation_id', $conversationId)
      ->where('user_id', $userId)
      ->value('cleared_at');
  }

  /**
   * Returns the conversation's latest message, skipping over one from a
   * user blocked in either direction (falls back to the newest message
   * that isn't), so the conversations-list preview can't leak text from
   * someone the viewer can't otherwise see/open in this conversation.
   */
  private function previewSafeLatestMessage(Conversation $conversation, array $blockedEitherWayIds)
  {
    $latest = $conversation->latestMessage;
    if (!$latest || empty($blockedEitherWayIds) || !in_array($latest->user_id, $blockedEitherWayIds, true)) {
      return $latest;
    }

    return $conversation->messages()
      ->whereNotIn('user_id', $blockedEitherWayIds)
      ->orderBy('created_at', 'desc')
      ->with('user.profile')
      ->first();
  }

  /**
   * Determine whether the given latest message (sent by the viewer) has
   * been read by at least one other participant in the conversation.
   */
  private function isMessageReadByOthers(Conversation $conversation, $message, $userId): bool
  {
    if (!$message || (int) $message->user_id !== (int) $userId) {
      return false;
    }

    if ($message->read_at !== null) {
      return true;
    }

    if (!$message->created_at) {
      return false;
    }

    $createdAt = $message->created_at instanceof Carbon
      ? $message->created_at
      : Carbon::parse($message->created_at);

    if ($conversation->relationLoaded('participants')) {
      foreach ($conversation->participants as $participant) {
        if ((int) $participant->id === (int) $userId) {
          continue;
        }
        $lastRead = $participant->pivot?->last_read_at;
        if ($lastRead && Carbon::parse($lastRead)->gte($createdAt)) {
          return true;
        }
      }
    }

    return false;
  }

  /**
   * Get messages for a specific conversation.
   *
   * @param  int  $conversationId
   * @return \Illuminate\Http\JsonResponse
   */
  public function getMessages($conversationId)
  {
    $user = Auth::user();
    $conversation = Conversation::findOrFail($conversationId);

    // Allow access to public chat "Tán gẫu linh tinh" even if user is not a participant
    $isPublicChat = $conversation->is_public;

    $this->autoJoinShopSupportAdmin($conversation, $user);

    if (!$isPublicChat && !$conversation->hasParticipant($user->id)) {
      return response()->json(['message' => 'Unauthorized'], 403);
    }

    // A private thread with someone blocked either way no longer exists as
    // far as this viewer is concerned (it's also dropped from the list).
    if ($this->isPrivateConversationBlocked($conversation, (int) $user->id)) {
      return response()->json(['message' => 'Không tìm thấy cuộc trò chuyện.'], 404);
    }

    // For participant-restricted mention resolution (private/group, non-public)
    $participantIds = $isPublicChat ? null : $conversation->participants()->pluck('cyo_auth_accounts.id')->toArray();

    $clearedAt = $this->clearedAtFor((int) $conversation->id, (int) $user->id);
    $visibleMessages = function () use ($conversation, $user, $clearedAt) {
      $query = $this->messagesWithoutBlockedSenders($conversation->messages(), (int) $user->id);
      // "Deleted for me": the history before the delete is gone for this viewer.
      if ($clearedAt) {
        $query->where('created_at', '>', $clearedAt);
      }
      return $query;
    };

    $perPage = 50;
    $totalMessages = $visibleMessages()->count();
    $lastPage = (int) max(1, ceil($totalMessages / $perPage));
    $page = (int) request()->get('page', 1);
    $page = max(1, min($page, $lastPage));

    // Calculate the offset from the end
    $offset = max(0, $totalMessages - ($page * $perPage));
    $limit = max(0, min($perPage, $totalMessages - (($page - 1) * $perPage)));

    $rawMessages = $visibleMessages()
      ->with(['user.profile', 'reactions.user.profile', 'replyTo.user.profile'])
      ->orderBy('created_at', 'asc')
      ->skip($offset)
      ->take($limit)
      ->get();

    // Batch-resolve @mentions for all messages in one DB query
    $allMentionedUsernames = [];
    foreach ($rawMessages as $msg) {
      if ($msg->content && !$msg->is_recalled) {
        foreach (NotificationService::parseMentions($msg->content) as $un) {
          $allMentionedUsernames[] = $un;
        }
      }
    }
    $allMentionedUsernames = array_unique($allMentionedUsernames);
    $resolvedUsers = [];
    // @all is a reserved virtual mention — always resolve it
    if (in_array('all', $allMentionedUsernames)) {
      $resolvedUsers['all'] = ['username' => 'all', 'user_id' => null];
    }
    $regularMentionedUsernames = array_filter($allMentionedUsernames, fn($u) => $u !== 'all');
    if (!empty($regularMentionedUsernames)) {
      $q = \App\Models\AuthAccount::whereIn('username', $regularMentionedUsernames)->where('is_ai', false)->select('id', 'username');
      if ($participantIds !== null) {
        $q->whereIn('id', $participantIds);
      }
      foreach ($q->get() as $u) {
        $resolvedUsers[strtolower($u->username)] = ['username' => $u->username, 'user_id' => $u->id];
      }
    }

    $messages = $rawMessages->map(function ($message) use ($user, $resolvedUsers) {
        $isSystem = $message->type === 'system';
        $isGuest = !$isSystem && ($message->guest_name !== null || $message->user_id === null);
        $isMyself = !$isGuest && !$isSystem && $message->user_id !== null && $message->user_id === $user->id;

        // Determine sender information
        $senderData = [
          'id' => null,
          'username' => 'Ẩn danh',
          'profile_name' => 'Ẩn danh',
          'avatar_url' => null,
          'is_ai' => false,
        ];

        if ($isSystem) {
          $senderData['username'] = 'system';
          $senderData['profile_name'] = 'Hệ thống';
        } elseif ($isGuest) {
          $senderData['username'] = $message->guest_name ?? 'Ẩn danh';
          $senderData['profile_name'] = $message->guest_name ?? 'Ẩn danh';
        } elseif ($message->user) {
          try {
            $senderData['id'] = $message->user->id;
            $senderData['username'] = $message->user->username ?? 'Ẩn danh';
            $senderData['is_ai'] = (bool) $message->user->is_ai;

            // Safely access profile - use null coalescing to avoid errors
            $profile = $message->user->profile ?? null;
            $senderData['profile_name'] = ($profile && isset($profile->profile_name))
              ? $profile->profile_name
              : ($message->user->username ?? 'Ẩn danh');

            if ($message->user->username) {
              $senderData['avatar_url'] = $message->user->avatarUrl();
              $senderData['profile_theme'] = ProfileThemeService::forAuthor($message->user);
            }
          } catch (\Exception $e) {
            // Fallback if any error occurs accessing user properties
            $senderData['username'] = 'Ẩn danh';
            $senderData['profile_name'] = 'Ẩn danh';
          }
        }

        // Resolve mentions for this message from the pre-fetched map
        $msgMentions = [];
        if (!$message->is_recalled && $message->content) {
          foreach (NotificationService::parseMentions($message->content) as $un) {
            $key = strtolower($un);
            if (isset($resolvedUsers[$key])) {
              $msgMentions[] = $resolvedUsers[$key];
            }
          }
        }

        return [
          'id' => $message->id,
          'content' => $message->is_recalled ? null : $message->content,
          'type' => $message->type,
          'file_url' => ($message->is_recalled || !$message->file_url) ? null : $this->absoluteStorageUrl($message->file_url),
          'file_urls' => ($message->is_recalled || !$message->file_urls) ? null : array_map(fn($p) => $this->absoluteStorageUrl($p), $message->file_urls),
          'is_edited' => $message->is_edited,
          'is_recalled' => (bool) $message->is_recalled,
          'is_forwarded' => (bool) $message->is_forwarded,
          'is_myself' => $isMyself,
          'is_guest' => $isGuest,
          'sender' => $senderData,
          'created_at' => $message->created_at ? $message->created_at->toISOString() : null,
          'created_at_human' => $message->created_at ? $message->created_at->diffForHumans() : null,
          'read_at' => $message->read_at?->toISOString(),
          'metadata' => $message->is_recalled ? null : $message->metadata,
          'reply_to' => $this->formatReplyTo($message->replyTo),
          'reactions' => $this->formatReactions($message, $user->id),
          'mentions' => $msgMentions,
        ];
      });

    // Calculate pagination data
    $hasMorePages = $page < $lastPage;

    $paginationData = [
      'current_page' => $page,
      'has_more_pages' => $hasMorePages,
      'data' => $messages->values()->all(),
      'first_page_url' => url("/v1.0/chat/conversations/{$conversationId}/messages?page=1"),
      'from' => $offset + 1,
      'last_page' => $lastPage,
      'last_page_url' => url("/v1.0/chat/conversations/{$conversationId}/messages?page={$lastPage}"),
      'next_page_url' => $hasMorePages ? url("/v1.0/chat/conversations/{$conversationId}/messages?page=" . ($page + 1)) : null,
      'path' => url("/v1.0/chat/conversations/{$conversationId}/messages"),
      'per_page' => $perPage,
      'prev_page_url' => $page > 1 ? url("/v1.0/chat/conversations/{$conversationId}/messages?page=" . ($page - 1)) : null,
      'to' => $offset + $limit,
      'total' => $totalMessages,
    ];

    // Mark messages as read - gated behind the same chat_read_receipts
    // setting markAsRead() already respects. This runs on every ordinary
    // "open a conversation" load (unlike markAsRead(), which is a separate
    // explicit call from the client), so leaving it ungated made disabling
    // read receipts silently ineffective for the actual common path.
    $settings = NotificationSettings::where('user_id', $user->id)->first();
    $readReceiptsEnabled = $settings ? ($settings->chat_read_receipts ?? true) : true;

    if ($readReceiptsEnabled) {
      $conversation
        ->messages()
        ->where('user_id', '!=', $user->id)
        ->whereNull('read_at')
        ->update(['read_at' => now()]);
    }

    // The reader's own bookmark, whatever the setting: the unread count is
    // counted from it (Conversation::unreadMessagesCount). It used to be
    // inside the check above, so with read receipts off the count never went
    // back to 0. Others don't learn anything from it - seenBy() leaves out
    // members who turned read receipts off.
    $conversation
      ->participants()
      ->where('user_id', $user->id)
      ->update(['last_read_at' => now()]);
    $this->clearMarkedUnread((int) $conversation->id, (int) $user->id);

    return response()->json($paginationData);
  }

  /**
   * Messenger-style per-conversation "Gallery": every photo/video, file, or
   * link ever shared in this chat, grouped by type. Images/videos/files are
   * already distinguished by `messages.type`; links have no dedicated column
   * so text messages are scanned for URLs on the fly.
   *
   * @param  int  $conversationId
   * @return \Illuminate\Http\JsonResponse
   */
  public function getConversationMedia($conversationId)
  {
    $user = Auth::user();
    $conversation = Conversation::findOrFail($conversationId);

    $isPublicChat = $conversation->is_public;
    if (!$isPublicChat && !$conversation->hasParticipant($user->id)) {
      return response()->json(['message' => 'Unauthorized'], 403);
    }

    return $this->buildMediaResponse($conversation, $user);
  }

  /**
   * Same Gallery feature as getConversationMedia(), for the singleton
   * app-wide public chat - mirrors getPublicChatMessages()'s optional-auth,
   * no-conversationId-param shape (the web/mobile public chat UI has no
   * conversation id to pass, unlike a private/group chat).
   */
  public function getPublicChatMedia()
  {
    $user = Auth::guard('sanctum')->user() ?? Auth::user();
    $conversation = Conversation::where('is_public', true)->first();

    if (!$conversation) {
      return response()->json(['message' => 'Public chat not found'], 404);
    }

    return $this->buildMediaResponse($conversation, $user);
  }

  /**
   * @param  \App\Models\Conversation  $conversation
   * @param  \App\Models\AuthAccount|null  $user
   * @return \Illuminate\Http\JsonResponse
   */
  private function buildMediaResponse(Conversation $conversation, $user)
  {
    $type = request()->get('type', 'image');
    if (!in_array($type, ['image', 'video', 'file', 'link'], true)) {
      return response()->json(['message' => 'Invalid type'], 422);
    }

    $perPage = 30;

    $baseQuery = $conversation
      ->messages()
      ->where('is_recalled', false);
    if ($user) {
      $baseQuery = $this->messagesWithoutBlockedSenders($baseQuery, (int) $user->id);
      $clearedAt = $this->clearedAtFor((int) $conversation->id, (int) $user->id);
      if ($clearedAt) {
        $baseQuery->where('created_at', '>', $clearedAt);
      }
    }

    if ($type === 'link') {
      $baseQuery->where('type', 'text')->where('content', 'like', '%http%');
    } else {
      $baseQuery->where('type', $type);
    }

    $total = (clone $baseQuery)->count();
    $lastPage = (int) max(1, ceil($total / $perPage));
    $page = (int) request()->get('page', 1);
    $page = max(1, min($page, $lastPage));

    $rows = $baseQuery
      ->with('user.profile')
      ->orderBy('created_at', 'desc')
      ->skip(($page - 1) * $perPage)
      ->take($perPage)
      ->get();

    if ($type === 'link') {
      // A candidate row (content LIKE '%http%') might not actually contain a
      // well-formed URL, or might contain several - expand to one entry per
      // extracted URL rather than one per message.
      $items = [];
      foreach ($rows as $message) {
        foreach (self::extractUrls((string) $message->content) as $url) {
          $items[] = [
            'message_id' => $message->id,
            'url' => $url,
            'content' => $message->content,
            'created_at' => $message->created_at,
            'user' => $this->formatMediaSender($message->user),
          ];
        }
      }
    } else {
      $items = $rows->map(function ($message) use ($type) {
        return [
          'message_id' => $message->id,
          'type' => $type,
          'file_url' => $message->file_url ? $this->absoluteStorageUrl($message->file_url) : null,
          'file_urls' => $message->file_urls ? array_map(fn($p) => $this->absoluteStorageUrl($p), $message->file_urls) : null,
          'thumbnail_url' => $message->metadata['thumbnail_url'] ?? null,
          'content' => $message->content,
          'created_at' => $message->created_at,
          'user' => $this->formatMediaSender($message->user),
        ];
      })->values()->all();
    }

    return response()->json([
      'data' => $items,
      'current_page' => $page,
      'last_page' => $lastPage,
      'total' => $total,
      'per_page' => $perPage,
    ]);
  }

  /**
   * Extract every http(s) URL from a message's plain-text content.
   *
   * @return array<int, string>
   */
  private static function extractUrls(string $content): array
  {
    preg_match_all('/https?:\/\/\S+/i', $content, $matches);
    // Trim common trailing punctuation a URL regex greedily swallows
    // ("check this out: https://example.com." -> drop the period).
    return array_map(fn($url) => rtrim($url, '.,!?)"\''), $matches[0] ?? []);
  }

  /**
   * @param  \App\Models\AuthAccount|null  $user
   * @return array|null
   */
  private function formatMediaSender($user)
  {
    if (!$user) {
      return null;
    }

    return [
      'id' => $user->id,
      'username' => $user->username,
      'profile_name' => $user->profile->profile_name ?? $user->username,
      'avatar_url' => $user->avatarUrl(),
      'profile_theme' => ProfileThemeService::forAuthor($user),
    ];
  }

  /**
   * Create a new private conversation.
   *
   * @param  \Illuminate\Http\Request  $request
   * @return \Illuminate\Http\JsonResponse
   */
  public function createPrivateConversation(Request $request)
  {
    $request->validate([
      'participant_id' => 'required|exists:cyo_auth_accounts,id'
    ]);

    $user = Auth::user();
    $participantId = (int) $request->participant_id;

    if ($this->isBlockedEitherWay((int) $user->id, $participantId)) {
      return response()->json(['message' => 'Không tìm thấy người dùng.'], 404);
    }

    $conversation = $this->findOrCreatePrivateConversation($user->id, $participantId);

    return response()->json(['conversation_id' => $conversation->id], $conversation->wasRecentlyCreated ? 201 : 200);
  }

  /**
   * Lets any admin read/reply in a shop-support thread (see
   * ShopController::contactShop()) even if they were granted the admin role
   * after the thread was created and so were never attached as a
   * participant - attaching them here, on their first visit, is what makes
   * them show up in the thread's participant list and their own inbox from
   * then on, mirroring the public chat's auto-join-on-first-message pattern.
   *
   * @param  \App\Models\Conversation  $conversation
   * @param  \App\Models\AuthAccount  $user
   * @return void
   */
  private function autoJoinShopSupportAdmin(Conversation $conversation, AuthAccount $user): void
  {
    if ($conversation->is_shop_support && $user->isStaff() && !$conversation->hasParticipant($user->id)) {
      $conversation->participants()->attach($user->id, ['role' => 'member']);
    }
  }

  /**
   * Find the existing 1-on-1 private conversation between two users, or create one.
   *
   * @param  int  $userAId
   * @param  int  $userBId
   * @return \App\Models\Conversation
   */
  private function findOrCreatePrivateConversation(int $userAId, int $userBId): Conversation
  {
    $existingConversation = Conversation::whereHas('participants', function ($query) use ($userAId) {
      $query->where('user_id', $userAId);
    })->whereHas('participants', function ($query) use ($userBId) {
      $query->where('user_id', $userBId);
    })->where('type', 'private')->first();

    if ($existingConversation) {
      return $existingConversation;
    }

    $conversation = Conversation::create(['type' => 'private']);
    $conversation->participants()->attach([$userAId, $userBId]);

    return $conversation;
  }

  /**
   * Send a message to a conversation.
   *
   * @param  \Illuminate\Http\Request  $request
   * @param  int  $conversationId
   * @return \Illuminate\Http\JsonResponse
   */
  public function sendMessage(Request $request, $conversationId)
  {
    $type = $request->input('type');

    $fileRules = ['nullable', 'file'];
    if ($type === 'video') {
      $fileRules[] = 'max:102400';  // 100MB max for video
      $fileRules[] = 'mimes:mp4,mov,avi,webm';
    } elseif ($type === 'image') {
      $fileRules[] = 'max:10240';  // 10MB max for image
      $fileRules[] = 'mimes:jpeg,png,jpg,gif,webp,heic,heif';
    } else {
      $fileRules[] = 'max:25600';  // 25MB max for other safe files
      $fileRules[] = 'mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,txt,zip,rar,7z,mp3,wav,ogg,m4a,jpeg,png,jpg,gif,webp,mp4,mov,avi,webm';
    }

    // Multi-attachment support (image/video only): same per-file rules as the
    // single 'file' field, minus 'nullable' since array items are required-if-present.
    $filesItemRules = array_values(array_filter($fileRules, fn($r) => $r !== 'nullable'));

    $request->validate([
      'content' => 'required_without_all:file,files|string',
      'type' => 'required|in:text,image,video,file',
      'file' => $fileRules,
      'files' => 'nullable|array|max:10',
      'files.*' => $filesItemRules,
      'reply_to_message_id' => 'nullable|integer|exists:cyo_conversation_messages,id',
    ]);

    $user = Auth::user();
    $conversation = Conversation::findOrFail($conversationId);

    if ($conversation->type === 'private') {
      $otherParticipant = $conversation->participants()->where('cyo_auth_accounts.id', '!=', $user->id)->first();
      if ($otherParticipant) {
        $isBlocked = UserBlock::where('user_id', $user->id)->where('blocked_user_id', $otherParticipant->id)->exists();
        if ($isBlocked) {
          return response()->json(['message' => 'Bạn đã chặn người dùng này.'], 403);
        }
        // Also block the reverse direction - otherwise someone who has been
        // blocked can still message the person who blocked them.
        $blockedByOther = UserBlock::where('user_id', $otherParticipant->id)->where('blocked_user_id', $user->id)->exists();
        if ($blockedByOther) {
          return response()->json(['message' => 'Bạn không thể nhắn tin cho người dùng này.'], 403);
        }
      }
    }

    // Allow access to public chat "Tán gẫu linh tinh" even if user is not a participant
    $isPublicChat = $conversation->is_public;

    $this->autoJoinShopSupportAdmin($conversation, $user);

    if (!$isPublicChat && !$conversation->hasParticipant($user->id)) {
      return response()->json(['message' => 'Unauthorized'], 403);
    }

    // Auto-add user to public chat participants if they're not already a participant
    if ($isPublicChat && !$conversation->hasParticipant($user->id)) {
      $conversation->participants()->attach($user->id, [
        'last_read_at' => now(),
      ]);
    }

    // Validate that reply_to message belongs to the same conversation
    if ($request->reply_to_message_id) {
      $replyTarget = Message::find($request->reply_to_message_id);
      if (!$replyTarget || (int) $replyTarget->conversation_id !== (int) $conversationId) {
        return response()->json(['message' => 'Tin nhắn được trả lời không thuộc cuộc trò chuyện này.'], 422);
      }
      if ($replyTarget->is_recalled) {
        return response()->json(['message' => 'Không thể trả lời tin nhắn đã bị thu hồi.'], 422);
      }
    }

    $messageData = [
      'conversation_id' => $conversationId,
      'user_id' => $user->id,
      'content' => $request->content,
      'type' => $request->type,
      'reply_to_message_id' => $request->reply_to_message_id,
    ];

    // Handle multiple attachments (image/video only). When 'files[]' is present, it takes
    // precedence over the legacy singular 'file' field.
    if ($request->hasFile('files') && in_array($request->type, ['image', 'video'], true)) {
      $fileUrls = [];

      foreach ($request->file('files') as $file) {
        if ($request->type === 'image' && \App\Services\HeicImageConverter::isHeic($file)) {
          $converted = \App\Services\HeicImageConverter::convertAndStore($file, 'chat_files');
          if ($converted === null) {
            return response()->json(['message' => 'Không thể xử lý ảnh HEIC này, vui lòng thử ảnh khác.'], 422);
          }
          $path = $converted['path'];
        } else {
          $path = $file->store('chat_files', 'public');
        }

        $fileUrls[] = $path;

        // Server-side compression is obsolete: the web and mobile clients
        // compress photos and videos before uploading. Kept, not deleted.
        // if ($request->type === 'video') {
        //   ProcessVideoCompression::dispatch($path);
        // } elseif ($request->type === 'image') {
        //   ProcessImageCompression::dispatch($path);
        // }
      }

      $messageData['file_urls'] = $fileUrls;
      $messageData['file_url'] = $fileUrls[0] ?? null;

      if ($request->type === 'video' && $messageData['file_url']) {
        $thumbnailUrl = $this->createVideoFirstFrame($messageData['file_url']);
        if ($thumbnailUrl) {
          $messageData['metadata'] = ['thumbnail_url' => $thumbnailUrl];
        }
      }
    } elseif ($request->hasFile('file')) {
      $file = $request->file('file');

      if ($request->type === 'image' && \App\Services\HeicImageConverter::isHeic($file)) {
        $converted = \App\Services\HeicImageConverter::convertAndStore($file, 'chat_files');
        if ($converted === null) {
          return response()->json(['message' => 'Không thể xử lý ảnh HEIC này, vui lòng thử ảnh khác.'], 422);
        }
        $path = $converted['path'];
      } else {
        $path = $file->store('chat_files', 'public');
      }

      $messageData['file_url'] = $path;

      if ($request->type === 'video') {
        // Obsolete: compressed by the client before upload. Kept, not deleted.
        // ProcessVideoCompression::dispatch($path);
        $thumbnailUrl = $this->createVideoFirstFrame($path);
        if ($thumbnailUrl) {
          $messageData['metadata'] = ['thumbnail_url' => $thumbnailUrl];
        }
      } elseif ($request->type === 'image') {
        // Obsolete: compressed by the client before upload. Kept, not deleted.
        // ProcessImageCompression::dispatch($path);
      }
    }

    $message = Message::create($messageData);

    $messageData = $this->finalizeAndBroadcastMessage($conversation, $message, $user);

    $this->maybeTriggerAi($conversation, $message);

    return response()->json($messageData, 201);
  }

  /**
   * Decide whether a just-sent message should invoke the Yoyo AI assistant,
   * and if so dispatch the async job that calls Groq and posts the reply.
   *
   * The AI is only ever involved via an explicit trigger:
   *   - a message starting with "/ai" (analyze this message + its reply chain)
   *   - a message starting with "/summary" (summarize recent conversation history)
   *   - the standalone message "/help" (instant pregenerated tutorial, no AI call)
   *   - a plain reply directed at a previous Yoyo AI message (continue the conversation)
   *   - ANY message at all, if this is a private 1-on-1 conversation with the
   *     AI itself (see isPrivateAiConversation()) - a user who found @yoyo.ai
   *     via "new conversation" search gets a normal back-and-forth chat with
   *     it, without needing to type /ai or reply every time. This exception
   *     is scoped to that one conversation only; every other chat (group,
   *     the public room) keeps the explicit-trigger-only behavior above.
   * A plain message with no command and no reply-to-AI never involves the AI
   * anywhere else.
   *
   * @param  \App\Models\Conversation  $conversation
   * @param  \App\Models\Message  $message
   * @return void
   */
  private function maybeTriggerAi(Conversation $conversation, Message $message): void
  {
    if ($message->user_id === null || (bool) $message->user->is_ai) {
      return;  // never let the AI (or a system message) trigger itself
    }

    $content = trim((string) $message->content);

    // Gift shop support thread: every text message from the customer gets an
    // AI answer while the thread's AI switch is on. Staff messages never
    // trigger it, and once the customer turns it off the thread is left to
    // real people.
    if ($conversation->is_shop_support) {
      if (
        $conversation->shop_ai_enabled
        && $message->user_id === $conversation->created_by
        && $message->type === 'text'
        && $content !== ''
      ) {
        \App\Jobs\GenerateAiChatReply::dispatch($conversation->id, $message->id, 'shop');
      }
      return;
    }

    // "/help" only counts as the help command completely on its own - any
    // trailing text ("/help ai" etc.) falls through to the normal /ai and
    // /summary checks below instead. Answered instantly from a pregenerated
    // string, so it never touches the AI job/Groq at all.
    if (strcasecmp($content, '/help') === 0) {
      $this->sendAiHelp($conversation, $message);
      return;
    }

    $mode = null;

    if (stripos($content, '/summary') === 0) {
      $mode = 'summary';
    } elseif (stripos($content, '/ai') === 0) {
      $mode = 'ai';
    } elseif ($this->isPrivateAiConversation($conversation)) {
      $mode = 'ai';
    } elseif ($message->reply_to_message_id) {
      $repliedTo = $message->replyTo ?? Message::find($message->reply_to_message_id);
      if ($repliedTo && $repliedTo->user_id && optional($repliedTo->user)->is_ai) {
        $mode = 'ai';
      }
    }

    if ($mode === null) {
      return;
    }

    \App\Jobs\GenerateAiChatReply::dispatch($conversation->id, $message->id, $mode);
  }

  /**
   * True when $conversation is a private 1-on-1 between a human and the AI
   * account - the one place a plain message (no /ai, no reply) still gets
   * an AI reply automatically.
   */
  private function isPrivateAiConversation(Conversation $conversation): bool
  {
    return $conversation->isPrivateAiConversation();
  }

  private const AI_HELP_TEXT = <<<TEXT
Xin chào, mình là Yoyo AI - trợ lý AI trong khung chat! Đây là những gì mình có thể giúp:

/ai - Hỏi mình bất cứ điều gì
- Gõ "/ai <câu hỏi>" để hỏi mình trực tiếp.
- Nếu bạn trả lời (reply) một tin nhắn rồi gõ "/ai <câu hỏi>", mình sẽ đọc cả tin nhắn đó (và toàn bộ chuỗi tin nhắn được trả lời lồng nhau phía trước) để hiểu ngữ cảnh trước khi trả lời.
- Sau khi mình trả lời, bạn có thể trả lời (reply) lại tin nhắn của mình như bình thường để tiếp tục cuộc trò chuyện, không cần gõ lại "/ai" mỗi lần.

/summary - Tóm tắt cuộc trò chuyện
- Gõ "/summary" để mình tóm tắt khoảng 10-50 tin nhắn gần nhất trong đoạn chat (tùy độ dài cuộc trò chuyện).
- Bạn có thể thêm yêu cầu cụ thể, ví dụ "/summary chỉ tóm tắt phần bàn về lịch thi" để mình tập trung đúng phần bạn cần thay vì tóm tắt chung chung.
- Trả lời (reply) một tin nhắn cũ rồi gõ "/summary" để mình tóm tắt từ thời điểm đó trở về trước, thay vì luôn lấy các tin nhắn mới nhất.

/help - Xem hướng dẫn này
- Gõ đúng "/help" (không kèm thêm nội dung nào khác) để xem lại hướng dẫn này bất cứ lúc nào.

Trò chuyện riêng với mình
- Vào mục nhắn tin, tạo cuộc trò chuyện mới và tìm chính xác username "yoyo.ai" để bắt đầu nhắn tin riêng với mình.
- Trong cuộc trò chuyện riêng đó, mình sẽ trả lời MỌI tin nhắn bạn gửi như một cuộc trò chuyện bình thường, không cần gõ "/ai" hay trả lời (reply) gì cả.

Một vài lưu ý:
- Ở các đoạn chat khác (nhóm, chat chung...), mình chỉ xuất hiện khi được gọi tới bằng /ai, /summary, hoặc khi bạn trả lời tin nhắn của mình - mình không tự động đọc hay trả lời các tin nhắn khác trong đó.
- Hiện tại mình chỉ đọc được tin nhắn văn bản, chưa thể xem hình ảnh, video hay tệp đính kèm.
- Gõ "/" để xem gợi ý các lệnh này ngay trong khung nhập tin nhắn.
TEXT;

  /**
   * Answer "/help" instantly with a pregenerated tutorial - no Groq call
   * needed, so this responds synchronously in the request instead of going
   * through the queued GenerateAiChatReply job.
   */
  private function sendAiHelp(Conversation $conversation, Message $triggerMessage): void
  {
    $aiAccount = AuthAccount::where('is_ai', true)->first();
    if (!$aiAccount) {
      return;
    }

    $helpMessage = Message::create([
      'conversation_id' => $conversation->id,
      'user_id' => $aiAccount->id,
      'content' => self::AI_HELP_TEXT,
      'type' => 'text',
      'reply_to_message_id' => $triggerMessage->id,
    ]);

    $this->broadcastAiMessage($conversation, $helpMessage, $aiAccount);
  }

  /**
   * Shared post-processing for a newly created message, regardless of how it was created
   * (typed by the user, or forwarded from another message): persists the conversation's
   * updated_at timestamp, builds the API/broadcast representation, pushes the real-time
   * event, sends push notifications, and resolves @mentions (including reply and @all
   * notifications). Used by both sendMessage() and forwardMessage().
   *
   * @param  \App\Models\Conversation  $conversation
   * @param  \App\Models\Message  $message
   * @param  \App\Models\AuthAccount  $user  The sender
   * @return array The API-shaped message data (includes 'mentions')
   */
  private function finalizeAndBroadcastMessage(Conversation $conversation, Message $message, AuthAccount $user): array
  {
    // Update conversation's updated_at timestamp
    $conversation->touch();

    // Load relationships for the response
    $message->load('user.profile', 'replyTo.user.profile');

    // Prepare message data for broadcasting
    $senderData = [
      'id' => null,
      'username' => 'Ẩn danh',
      'profile_name' => 'Ẩn danh',
      'avatar_url' => null,
      'is_ai' => false,
    ];

    if ($message->user) {
      try {
        $senderData['id'] = $message->user->id;
        $senderData['username'] = $message->user->username ?? 'Ẩn danh';
        $senderData['is_ai'] = (bool) $message->user->is_ai;

        // Safely access profile - use null coalescing to avoid errors
        $profile = $message->user->profile ?? null;
        $senderData['profile_name'] = ($profile && isset($profile->profile_name))
          ? $profile->profile_name
          : ($message->user->username ?? 'Ẩn danh');

        if ($message->user->username) {
          $senderData['avatar_url'] = $message->user->avatarUrl();
          $senderData['profile_theme'] = ProfileThemeService::forAuthor($message->user);
        }
      } catch (\Exception $e) {
        // Fallback if any error occurs accessing user properties
        $senderData['username'] = 'Ẩn danh';
        $senderData['profile_name'] = 'Ẩn danh';
      }
    }

    $messageData = [
      'id' => $message->id,
      'content' => $message->content,
      'type' => $message->type,
      'file_url' => $message->file_url ? $this->absoluteStorageUrl($message->file_url) : null,
      'file_urls' => $message->file_urls ? array_map(fn($p) => $this->absoluteStorageUrl($p), $message->file_urls) : null,
      'is_edited' => $message->is_edited,
      'is_forwarded' => (bool) $message->is_forwarded,
      'is_myself' => $message->user_id === $user->id,
      'sender' => $senderData,
      'created_at' => $message->created_at ? $message->created_at->toISOString() : null,
      'created_at_human' => $message->created_at ? $message->created_at->diffForHumans() : null,
      'read_at' => $message->read_at?->toISOString(),
      'metadata' => $message->metadata,
      'reply_to' => $this->formatReplyTo($message->replyTo),
      'reactions' => $this->formatReactions($message, $user->id),
    ];

    // Broadcast the message to other participants
    broadcast(new MessageSent($conversation->id, $messageData))->toOthers();

    // Send push notifications to other participants
    $this->sendChatPushNotifications($conversation, $messageData, $user->id);

    // Notify the author of the original message if this is a reply
    if ($message->reply_to_message_id && $message->replyTo) {
      NotificationService::createMessageReplyNotification($message->replyTo, $message, $user->id);
    }

    // Handle @mentions in message content
    $resolvedMentions = [];
    if ($message->content) {
      $convParticipantIds = $conversation->participants()->pluck('cyo_auth_accounts.id')->toArray();
      $resolvedMentions = NotificationService::resolveMentions($message->content, $convParticipantIds);
      $hasAllMention = false;
      foreach ($resolvedMentions as $m) {
        if ($m['user_id'] === null) {
          $hasAllMention = true;
          continue;
        }
        NotificationService::createMentionedInMessageNotification($m['user_id'], $message, $user->id);
      }
      // @all — notify every participant except the sender (group chats only)
      if ($hasAllMention && $conversation->type !== 'private') {
        foreach ($convParticipantIds as $pid) {
          if ($pid !== $user->id) {
            NotificationService::createMentionedInMessageNotification($pid, $message, $user->id);
          }
        }
      }
    }

    $messageData['mentions'] = $resolvedMentions;

    return $messageData;
  }

  /**
   * Broadcast a message authored out of band (i.e. not through the normal
   * sendMessage() HTTP request) the same way a human message is broadcast -
   * originally just Yoyo AI's replies (created by GenerateAiChatReply), now
   * also the admin welcome message (see sendWelcomeMessage()). Skips the
   * @-mention pipeline since neither of those senders ever mentions anyone.
   * Broadcasts to everyone rather than ->toOthers(), since there is no
   * client-side optimistic render for either.
   *
   * @param  \App\Models\Conversation  $conversation
   * @param  \App\Models\Message  $message
   * @param  \App\Models\AuthAccount  $sender  The AI account or an admin account.
   * @return array
   */
  public function broadcastAiMessage(Conversation $conversation, Message $message, AuthAccount $sender): array
  {
    $conversation->touch();

    $message->load('replyTo.user.profile');

    $messageData = [
      'id' => $message->id,
      'content' => $message->content,
      'type' => $message->type,
      'file_url' => null,
      'file_urls' => null,
      'is_edited' => false,
      'is_forwarded' => false,
      'is_myself' => false,
      'sender' => [
        'id' => $sender->id,
        'username' => $sender->username,
        'profile_name' => $sender->profile->profile_name ?? $sender->username,
        'avatar_url' => $sender->avatarUrl(),
        'profile_theme' => ProfileThemeService::forAuthor($sender),
        'is_ai' => (bool) $sender->is_ai,
      ],
      'created_at' => $message->created_at?->toISOString(),
      'created_at_human' => $message->created_at?->diffForHumans(),
      'read_at' => null,
      'metadata' => $message->metadata,
      'reply_to' => $this->formatReplyTo($message->replyTo),
      'reactions' => ['summary' => [], 'total' => 0, 'my_reactions' => []],
      'mentions' => [],
    ];

    broadcast(new MessageSent($conversation->id, $messageData));

    $this->sendChatPushNotifications($conversation, $messageData, $sender->id);

    if ($message->reply_to_message_id && $message->replyTo) {
      NotificationService::createMessageReplyNotification($message->replyTo, $message, $sender->id);
    }

    return $messageData;
  }

  /**
   * Sends a one-time welcome inbox message from the "Admin" account to a
   * brand new user, right after registration - AuthController::register()
   * (and the new-account branch of loginWithProvider()) calls this, so it
   * covers both the mobile app and the web frontend since both hit that
   * same shared register endpoint, plus OAuth signup. Always this one
   * specific account (not just any account with role=admin) - there's only
   * ever one sender for this message.
   */
  public function sendWelcomeMessage(AuthAccount $newUser): void
  {
    $admin = AuthAccount::where('username', 'Admin')->first();
    if (!$admin) {
      return;
    }

    $conversation = $this->findOrCreatePrivateConversation($admin->id, $newUser->id);

    $message = Message::create([
      'conversation_id' => $conversation->id,
      'user_id' => $admin->id,
      'content' => self::WELCOME_MESSAGE,
      'type' => 'text',
    ]);

    $this->broadcastAiMessage($conversation, $message, $admin);
  }

  private const WELCOME_MESSAGE = <<<TEXT
Chào mừng bạn đến với Chuyên Biên Hòa Youth Online (CYO)! 🎉

Đây là cộng đồng học sinh Chuyên Biên Hòa - nơi bạn có thể trò chuyện, tham gia diễn đàn, làm đố vui, và kết nối với các bạn học sinh khác. Nếu cần hỗ trợ hoặc có góp ý gì, cứ nhắn ngay tại đây nhé!

Chúc bạn có những trải nghiệm thật vui trên CYO!
TEXT;

  /**
   * Let Yoyo AI react to the message it was triggered on (its own optional
   * choice - see AiChatService's "[REACT:type]" marker). Same
   * creation/broadcast shape as reactToMessage(), minus the HTTP-request-only
   * concerns (auth, validation, block checks) since this is a system action.
   *
   * @param  \App\Models\Message  $message
   * @param  \App\Models\AuthAccount  $aiAccount
   * @param  string  $reactionType  One of like|love|haha|wow|sad|angry
   * @return void
   */
  public function reactAsAi(Message $message, AuthAccount $aiAccount, string $reactionType): void
  {
    MessageReaction::create([
      'message_id' => $message->id,
      'user_id' => $aiAccount->id,
      'reaction_type' => $reactionType,
    ]);

    $reactions = $this->formatReactions($message->fresh('reactions.user.profile'), $aiAccount->id);

    broadcast(new MessageReacted($message->conversation_id, $message->id, $reactions));
  }

  /**
   * Extract the first frame of an uploaded chat video as a static JPG thumbnail.
   *
   * @param  string  $videoPath
   * @return string|null
   */
  private function createVideoFirstFrame(string $videoPath): ?string
  {
    $disk = Storage::disk('public');
    $framePath = 'chat_files/video-frames/' . Str::uuid() . '.jpg';
    $inputPath = $disk->path($videoPath);
    $outputPath = $disk->path($framePath);

    $disk->makeDirectory('chat_files/video-frames');

    try {
      $process = new Process([
        env('FFMPEG_BINARY', 'ffmpeg'),
        '-y',
        '-i',
        $inputPath,
        '-vframes',
        '1',
        '-vf',
        'scale=480:-1:flags=lanczos',
        $outputPath,
      ]);
      $process->setTimeout(60);
      $process->run();

      if (!$process->isSuccessful() || !$disk->exists($framePath)) {
        Log::warning('Unable to create first-frame thumbnail for chat video', [
          'video_path' => $videoPath,
          'error' => trim($process->getErrorOutput()),
        ]);

        return null;
      }

      return $this->absoluteStorageUrl($framePath);
    } catch (\Throwable $exception) {
      Log::warning('Error creating first-frame thumbnail for chat video', [
        'video_path' => $videoPath,
        'error' => $exception->getMessage(),
      ]);

      return null;
    }
  }

  /**
   * Send push notifications for chat messages to participants.
   *
   * @param \App\Models\Conversation $conversation
   * @param array $messageData
   * @param int $senderId
   * @return void
   */
  private function sendChatPushNotifications(Conversation $conversation, array $messageData, int $senderId): void
  {
    PushNotificationService::sendChatPushNotifications($conversation, $messageData, $senderId);
  }

  /**
   * Mark messages in a conversation as read.
   *
   * @param  \Illuminate\Http\Request  $request
   * @param  int  $conversationId
   * @return \Illuminate\Http\JsonResponse
   */
  public function markAsRead(Request $request, $conversationId)
  {
    $user = Auth::user();
    $conversation = Conversation::findOrFail($conversationId);

    if (!$conversation->hasParticipant($user->id)) {
      return response()->json(['message' => 'Unauthorized'], 403);
    }

    $settings = NotificationSettings::where('user_id', $user->id)->first();
    $readReceiptsEnabled = $settings ? ($settings->chat_read_receipts ?? true) : true;

    // The reader's own bookmark is always moved (it is what the unread count
    // is counted from); only what OTHERS can see - the messages' read_at and
    // the "read" event - depends on the read receipts setting.
    $conversation
      ->participants()
      ->where('user_id', $user->id)
      ->update(['last_read_at' => now()]);
    $this->clearMarkedUnread((int) $conversation->id, (int) $user->id);

    if ($readReceiptsEnabled) {
      // Mark messages as read
      $conversation
        ->messages()
        ->where('user_id', '!=', $user->id)
        ->whereNull('read_at')
        ->update(['read_at' => now()]);

      // Broadcast message read event
      broadcast(new MessageRead($conversation->id, $user->id))->toOthers();
    }

    return response()->json(['message' => 'Messages marked as read']);
  }

  /**
   * Delete a message.
   *
   * @param  int  $messageId
   * @return \Illuminate\Http\JsonResponse
   */
  public function deleteMessage($messageId)
  {
    $user = Auth::user();
    $message = Message::findOrFail($messageId);

    if ($message->user_id !== $user->id) {
      return response()->json(['message' => 'Unauthorized'], 403);
    }

    $message->delete();

    // Broadcast message deleted event
    broadcast(new MessageDeleted($message->conversation_id, $messageId))->toOthers();

    return response()->json(['message' => 'Message deleted']);
  }

  /**
   * Add or update the authenticated user's reaction to a message.
   *
   * @param  \Illuminate\Http\Request  $request
   * @param  int  $messageId
   * @return \Illuminate\Http\JsonResponse
   */
  public function reactToMessage(Request $request, $messageId)
  {
    $request->validate([
      'reaction_type' => 'required|in:like,love,haha,wow,sad,angry',
    ]);

    $user = Auth::user();
    $message = Message::findOrFail($messageId);
    $conversation = $message->conversation;

    if (!$conversation || !$conversation->hasParticipant($user->id)) {
      $isPublicChat = $conversation && $conversation->is_public;
      if (!$isPublicChat) {
        return response()->json(['message' => 'Unauthorized'], 403);
      }
    }

    if ($message->user_id && $message->user_id !== $user->id && $this->isBlockedEitherWay($user->id, $message->user_id)) {
      return response()->json(['message' => 'Không thể thực hiện hành động này.'], 403);
    }

    MessageReaction::create([
      'message_id' => $message->id,
      'user_id' => $user->id,
      'reaction_type' => $request->reaction_type,
    ]);

    NotificationService::createMessageReactionNotification($message, $user->id, $request->reaction_type);

    $reactions = $this->formatReactions($message->fresh('reactions.user.profile'), $user->id);

    // Broadcast the updated reactions to other participants
    broadcast(new MessageReacted($message->conversation_id, $message->id, $reactions))->toOthers();

    return response()->json([
      'message_id' => $message->id,
      'reactions' => $reactions,
    ]);
  }

  /**
   * Remove the authenticated user's reaction from a message.
   *
   * @param  int  $messageId
   * @return \Illuminate\Http\JsonResponse
   */
  public function removeMessageReaction($messageId)
  {
    $user = Auth::user();
    $message = Message::findOrFail($messageId);
    $conversation = $message->conversation;

    if (!$conversation || !$conversation->hasParticipant($user->id)) {
      $isPublicChat = $conversation && $conversation->is_public;
      if (!$isPublicChat) {
        return response()->json(['message' => 'Unauthorized'], 403);
      }
    }

    MessageReaction::where('message_id', $message->id)
      ->where('user_id', $user->id)
      ->delete();

    $reactions = $this->formatReactions($message->fresh('reactions.user.profile'), $user->id);

    // Broadcast the updated reactions to other participants
    broadcast(new MessageReacted($message->conversation_id, $message->id, $reactions))->toOthers();

    return response()->json([
      'message_id' => $message->id,
      'reactions' => $reactions,
    ]);
  }

  /**
   * Format the replied-to message for inclusion in a response.
   *
   * @param  \App\Models\Message|null  $message
   * @return array|null
   */
  private function formatReplyTo(?Message $message): ?array
  {
    if (!$message) {
      return null;
    }

    // Quoting a blocked user's message would leak its text into a thread
    // the viewer can otherwise see (group/public chat) - treat it as gone.
    if ($message->user_id !== null && UserBlocks::viewerIsBlockedWith((int) $message->user_id)) {
      return null;
    }

    $isGuest = $message->user_id === null;

    if ($isGuest) {
      $sender = [
        'id' => null,
        'username' => $message->guest_name ?? 'Ẩn danh',
        'profile_name' => $message->guest_name ?? 'Ẩn danh',
        'avatar_url' => null,
        'is_ai' => false,
      ];
    } elseif ($message->user) {
      $profile = $message->user->profile ?? null;
      $sender = [
        'id' => $message->user->id,
        'username' => $message->user->username ?? 'Ẩn danh',
        'profile_name' => ($profile->profile_name ?? null) ?? $message->user->username ?? 'Ẩn danh',
        'avatar_url' => $message->user->username
          ? $message->user->avatarUrl()
          : null,
        'profile_theme' => ProfileThemeService::forAuthor($message->user),
        'is_ai' => (bool) $message->user->is_ai,
      ];
    } else {
      $sender = [
        'id' => null,
        'username' => 'Ẩn danh',
        'profile_name' => 'Ẩn danh',
        'avatar_url' => null,
        'is_ai' => false,
      ];
    }

    return [
      'id' => $message->id,
      'content' => $message->is_recalled ? null : $message->content,
      'type' => $message->type,
      'file_url' => ($message->is_recalled || !$message->file_url) ? null : $this->absoluteStorageUrl($message->file_url),
      'is_recalled' => (bool) $message->is_recalled,
      'sender' => $sender,
    ];
  }

  /**
   * Build a reaction summary for a message: counts per type, total, the
   * current user's reaction (if any), and the list of reactors.
   *
   * @param  \App\Models\Message  $message
   * @param  int  $currentUserId
   * @return array
   */
  private function formatReactions(Message $message, int $currentUserId): array
  {
    $reactions = $message->relationLoaded('reactions') ? $message->reactions : $message->reactions()->with('user.profile')->get();

    $summary = [];
    $myReactions = [];
    $hiddenReactorIds = UserBlocks::eitherWayIds($currentUserId);

    foreach ($reactions as $reaction) {
      if ($reaction->user_id !== null && in_array((int) $reaction->user_id, $hiddenReactorIds, true)) {
        continue;
      }
      $type = $reaction->reaction_type;

      if (!isset($summary[$type])) {
        $summary[$type] = [
          'type' => $type,
          'count' => 0,
          'users' => [],
        ];
      }

      $summary[$type]['count']++;
      $uid = $reaction->user_id;
      if (!isset($summary[$type]['users'][$uid])) {
        $summary[$type]['users'][$uid] = [
          'id' => $uid,
          'username' => $reaction->user->username ?? 'Ẩn danh',
          'profile_name' => $reaction->user->profile->profile_name ?? ($reaction->user->username ?? 'Ẩn danh'),
          'count' => 0,
        ];
      }
      $summary[$type]['users'][$uid]['count']++;

      if ($reaction->user_id === $currentUserId) {
        $myReactions[] = $type;
      }
    }

    foreach ($summary as &$entry) {
      $entry['users'] = array_values($entry['users']);
    }

    return [
      'summary' => array_values($summary),
      'total' => $reactions->count(),
      'my_reactions' => $myReactions,
    ];
  }

  /**
   * Edit a message.
   *
   * @param  \Illuminate\Http\Request  $request
   * @param  int  $messageId
   * @return \Illuminate\Http\JsonResponse
   */
  public function editMessage(Request $request, $messageId)
  {
    $request->validate([
      'content' => 'required|string'
    ]);

    $user = Auth::user();
    $message = Message::findOrFail($messageId);

    if ($message->user_id !== $user->id) {
      return response()->json(['message' => 'Unauthorized'], 403);
    }

    if ($message->is_recalled) {
      return response()->json(['message' => 'Không thể sửa tin nhắn đã bị thu hồi.'], 422);
    }

    $message->edit($request->content);

    // Notifications about this message (mentions, reactions, replies) embed
    // a content snapshot taken at send time - without this, the bell list
    // (and anything a client cached from it) keeps showing the pre-edit
    // text forever.
    $this->refreshMessageNotificationSnapshots($message);

    $responseData = [
      'id' => $message->id,
      'content' => $message->content,
      'is_edited' => true,
      'updated_at' => $message->updated_at ? $message->updated_at->toISOString() : null,
      'updated_at_human' => $message->updated_at->diffForHumans(),
    ];

    broadcast(new MessageEdited(
      $message->conversation_id,
      $message->id,
      $message->content,
      $message->updated_at->toISOString()
    ))->toOthers();

    return response()->json($responseData);
  }

  /**
   * Recall (unsend) a message — replaces content with a recall notice visible to all participants.
   *
   * @param  int  $messageId
   * @return \Illuminate\Http\JsonResponse
   */
  public function recallMessage($messageId)
  {
    $user = Auth::user();
    $message = Message::findOrFail($messageId);

    if ($message->user_id !== $user->id) {
      return response()->json(['message' => 'Unauthorized'], 403);
    }

    if ($message->is_recalled) {
      return response()->json(['message' => 'Tin nhắn đã được thu hồi trước đó.'], 422);
    }

    $message->update([
      'is_recalled' => true,
    ]);

    // Notifications about this message (mentions, reactions, replies) embed
    // a content snapshot taken at send time - without this the bell list
    // keeps showing the recalled message's original text forever.
    $this->refreshMessageNotificationSnapshots($message);

    broadcast(new MessageRecalled($message->conversation_id, $message->id))->toOthers();

    return response()->json([
      'id' => $message->id,
      'is_recalled' => true,
    ]);
  }

  /**
   * Refreshes the text snapshot embedded in every Notification row that
   * references this message, after its content changed (edited) or it was
   * recalled - covers "mentioned" (content_excerpt), "message_reacted"
   * (message_content), and "message_replied" (either side: reply_content
   * when this message IS the reply, original_content when it's the message
   * that was replied to).
   */
  private function refreshMessageNotificationSnapshots(Message $message): void
  {
    $excerpt = $message->is_recalled
      ? 'Tin nhắn đã bị thu hồi'
      : ($message->content ? \Illuminate\Support\Str::limit($message->content, 100) : null);

    \App\Models\Notification::where('notifiable_type', Message::class)
      ->where('notifiable_id', $message->id)
      ->get()
      ->each(function ($notification) use ($excerpt) {
        $data = $notification->data ?? [];
        if (array_key_exists('content_excerpt', $data)) {
          $data['content_excerpt'] = $excerpt;
        }
        if (array_key_exists('message_content', $data)) {
          $data['message_content'] = $excerpt;
        }
        if ($notification->type === 'message_replied' && array_key_exists('reply_content', $data)) {
          $data['reply_content'] = $excerpt;
        }
        $notification->update(['data' => $data]);
      });

    \App\Models\Notification::where('type', 'message_replied')
      ->where('data->original_message_id', $message->id)
      ->get()
      ->each(function ($notification) use ($excerpt) {
        $data = $notification->data ?? [];
        $data['original_content'] = $excerpt;
        $notification->update(['data' => $data]);
      });
  }

  /**
   * Forward a message to one or more conversations and/or users. Forwarding to a
   * user_id finds (or creates) the 1-on-1 private conversation with that user.
   * Each target is processed independently — one failing target (e.g. blocked user,
   * no longer a participant) doesn't stop the others from succeeding.
   *
   * @param  \Illuminate\Http\Request  $request
   * @param  int  $messageId
   * @return \Illuminate\Http\JsonResponse
   */
  public function forwardMessage(Request $request, $messageId)
  {
    $request->validate([
      'conversation_ids' => 'required_without:user_ids|array',
      'conversation_ids.*' => 'integer|exists:cyo_conversations,id',
      'user_ids' => 'required_without:conversation_ids|array',
      'user_ids.*' => 'integer|exists:cyo_auth_accounts,id',
    ]);

    $user = Auth::user();
    $message = Message::findOrFail($messageId);
    $sourceConversation = $message->conversation;

    if (!$sourceConversation || !$sourceConversation->isAccessibleBy($user->id)) {
      return response()->json(['message' => 'Unauthorized'], 403);
    }

    if ($message->is_recalled) {
      return response()->json(['message' => 'Không thể chuyển tiếp tin nhắn đã bị thu hồi.'], 422);
    }

    if (!$message->content && !$message->file_url) {
      return response()->json(['message' => 'Tin nhắn không có nội dung để chuyển tiếp.'], 422);
    }

    $conversationIds = array_map('intval', $request->input('conversation_ids', []));
    $userIds = array_unique(array_map('intval', $request->input('user_ids', [])));

    // Resolve target user_ids into (find-or-create) 1-on-1 private conversations
    foreach ($userIds as $targetUserId) {
      if ($targetUserId === $user->id) {
        continue;
      }
      $conversationIds[] = $this->findOrCreatePrivateConversation($user->id, $targetUserId)->id;
    }

    $conversationIds = array_values(array_unique($conversationIds));

    if (empty($conversationIds)) {
      return response()->json(['message' => 'Vui lòng chọn ít nhất một cuộc trò chuyện hoặc người dùng để chuyển tiếp.'], 422);
    }

    if (count($conversationIds) > 20) {
      return response()->json(['message' => 'Chỉ có thể chuyển tiếp đến tối đa 20 cuộc trò chuyện cùng lúc.'], 422);
    }

    // Snapshot the original sender's identity now, so the attribution shown on the
    // forwarded copy survives even if the source message/conversation is later
    // recalled, edited, or deleted.
    $originalSenderName = $message->guest_name;
    if ($message->user_id) {
      $originalSender = $message->user ?: AuthAccount::with('profile')->find($message->user_id);
      $originalSenderName = $originalSender ? $this->displayName($originalSender) : $originalSenderName;
    }
    $forwardedFrom = [
      'message_id' => $message->id,
      'conversation_id' => $message->conversation_id,
      'sender_user_id' => $message->user_id,
      'sender_name' => $originalSenderName,
    ];

    $results = [];

    foreach ($conversationIds as $targetConversationId) {
      $targetConversation = Conversation::find($targetConversationId);

      if (!$targetConversation) {
        $results[] = ['conversation_id' => $targetConversationId, 'status' => 'error', 'error' => 'Cuộc trò chuyện không tồn tại.'];
        continue;
      }

      if (!$targetConversation->isAccessibleBy($user->id)) {
        $results[] = ['conversation_id' => $targetConversationId, 'status' => 'error', 'error' => 'Bạn không phải thành viên của cuộc trò chuyện này.'];
        continue;
      }

      if ($targetConversation->type === 'private') {
        $otherParticipant = $targetConversation->participants()->where('cyo_auth_accounts.id', '!=', $user->id)->first();
        if ($otherParticipant) {
          $isBlocked = UserBlock::where('user_id', $user->id)->where('blocked_user_id', $otherParticipant->id)->exists()
            || UserBlock::where('user_id', $otherParticipant->id)->where('blocked_user_id', $user->id)->exists();
          if ($isBlocked) {
            $results[] = ['conversation_id' => $targetConversationId, 'status' => 'error', 'error' => 'Không thể gửi tin nhắn cho người dùng này.'];
            continue;
          }
        }
      }

      // Auto-join the public chat, mirroring sendMessage()'s behavior.
      if ($targetConversation->is_public && !$targetConversation->hasParticipant($user->id)) {
        $targetConversation->participants()->attach($user->id, ['last_read_at' => now()]);
      }

      $forwardedMessage = Message::create([
        'conversation_id' => $targetConversation->id,
        'user_id' => $user->id,
        'content' => $message->content,
        'type' => $message->type,
        'file_url' => $message->file_url,
        'metadata' => array_merge($message->metadata ?? [], ['forwarded_from' => $forwardedFrom]),
        'is_forwarded' => true,
      ]);

      $forwardedMessageData = $this->finalizeAndBroadcastMessage($targetConversation, $forwardedMessage, $user);

      $results[] = [
        'conversation_id' => $targetConversation->id,
        'status' => 'sent',
        'message' => $forwardedMessageData,
      ];
    }

    return response()->json(['results' => $results]);
  }

  /**
   * Share a forum post into one or more conversations as a quick message.
   *
   * Mirrors forwardMessage()'s target resolution (existing conversations plus
   * find-or-create 1-on-1 threads for raw user ids) but builds the message body
   * server-side from the topic, so the client can't spoof what gets sent.
   *
   * @param  \Illuminate\Http\Request  $request
   * @return \Illuminate\Http\JsonResponse
   */
  public function sharePost(Request $request)
  {
    $request->validate([
      'topic_id' => 'required|integer|exists:cyo_topics,id',
      'conversation_ids' => 'required_without:user_ids|array',
      'conversation_ids.*' => 'integer|exists:cyo_conversations,id',
      'user_ids' => 'required_without:conversation_ids|array',
      'user_ids.*' => 'integer|exists:cyo_auth_accounts,id',
      'note' => 'nullable|string|max:1000',
    ]);

    $user = Auth::user();

    // Only share what the sharer is actually allowed to see (privacy + hidden).
    $topic = Topic::visibleToCurrentUser()
      ->where('hidden', false)
      ->with('user.profile')
      ->find($request->input('topic_id'));

    if (!$topic) {
      return response()->json(['message' => 'Không tìm thấy bài viết hoặc bạn không có quyền chia sẻ bài viết này.'], 404);
    }

    $conversationIds = array_map('intval', $request->input('conversation_ids', []));
    $userIds = array_unique(array_map('intval', $request->input('user_ids', [])));

    foreach ($userIds as $targetUserId) {
      if ($targetUserId === $user->id) {
        continue;
      }
      $conversationIds[] = $this->findOrCreatePrivateConversation($user->id, $targetUserId)->id;
    }

    $conversationIds = array_values(array_unique($conversationIds));

    if (empty($conversationIds)) {
      return response()->json(['message' => 'Vui lòng chọn ít nhất một cuộc trò chuyện hoặc người dùng để chia sẻ.'], 422);
    }

    if (count($conversationIds) > 20) {
      return response()->json(['message' => 'Chỉ có thể chia sẻ đến tối đa 20 cuộc trò chuyện cùng lúc.'], 422);
    }

    // Anonymous posts are addressed under /anonymous/, same as the web + app routers do.
    $authorSegment = $topic->anonymous ? 'anonymous' : ($topic->user?->username ?? 'unknown');
    $baseUrl = rtrim(env('APP_UI_URL', 'https://chuyenbienhoa.com'), '/');
    $url = $baseUrl . "/{$authorSegment}/posts/{$topic->id}-" . $topic->getSlug() . '?source=share';

    $title = trim((string) $topic->title);
    $note = trim((string) $request->input('note', ''));

    // The note (if any) plus the bare link. Clients that know about
    // metadata.shared_topic render the preview card and strip this trailing
    // url from the bubble; older ones still get a working link.
    $content = ($note !== '' ? $note . "\n" : '') . $url;

    $excerpt = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags((string) $topic->content_html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    if (mb_strlen($excerpt) > 200) {
      $excerpt = mb_substr($excerpt, 0, 200) . '...';
    }

    $thumbnail = $topic->getImageUrls()
      ->map(fn($content) => \App\Services\ImageVariantService::urlForPath($content->file_path))
      ->first();

    $metadata = [
      'shared_topic' => [
        'id' => $topic->id,
        'title' => $title,
        'url' => $url,
        'excerpt' => $excerpt,
        'thumbnail' => $thumbnail,
        'author_name' => $topic->anonymous
          ? 'Người dùng ẩn danh'
          : ($topic->user?->profile?->profile_name ?: ($topic->user?->username ?? '')),
        'author_avatar' => $topic->anonymous ? null : $topic->user?->avatarUrl(),
      ],
    ];

    $results = [];

    foreach ($conversationIds as $targetConversationId) {
      $targetConversation = Conversation::find($targetConversationId);

      if (!$targetConversation) {
        $results[] = ['conversation_id' => $targetConversationId, 'status' => 'error', 'error' => 'Cuộc trò chuyện không tồn tại.'];
        continue;
      }

      if (!$targetConversation->isAccessibleBy($user->id)) {
        $results[] = ['conversation_id' => $targetConversationId, 'status' => 'error', 'error' => 'Bạn không phải thành viên của cuộc trò chuyện này.'];
        continue;
      }

      if ($targetConversation->type === 'private') {
        $otherParticipant = $targetConversation->participants()->where('cyo_auth_accounts.id', '!=', $user->id)->first();
        if ($otherParticipant) {
          $isBlocked = UserBlock::where('user_id', $user->id)->where('blocked_user_id', $otherParticipant->id)->exists()
            || UserBlock::where('user_id', $otherParticipant->id)->where('blocked_user_id', $user->id)->exists();
          if ($isBlocked) {
            $results[] = ['conversation_id' => $targetConversationId, 'status' => 'error', 'error' => 'Không thể gửi tin nhắn cho người dùng này.'];
            continue;
          }
        }
      }

      // Auto-join the public chat, mirroring sendMessage()'s behavior.
      if ($targetConversation->is_public && !$targetConversation->hasParticipant($user->id)) {
        $targetConversation->participants()->attach($user->id, ['last_read_at' => now()]);
      }

      $sharedMessage = Message::create([
        'conversation_id' => $targetConversation->id,
        'user_id' => $user->id,
        'content' => $content,
        'type' => 'text',
        'metadata' => $metadata,
      ]);

      $sharedMessageData = $this->finalizeAndBroadcastMessage($targetConversation, $sharedMessage, $user);

      $results[] = [
        'conversation_id' => $targetConversation->id,
        'status' => 'sent',
        'message' => $sharedMessageData,
      ];
    }

    return response()->json(['results' => $results]);
  }


  /**
   * Create a new group conversation.
   *
   * @param  \Illuminate\Http\Request  $request
   * @return \Illuminate\Http\JsonResponse
   */
  public function createGroupConversation(Request $request)
  {
    $request->validate([
      'name' => 'required|string|max:255',
      'participants' => 'required|array|min:1',
      'participants.*' => 'exists:cyo_auth_accounts,id'
    ]);

    $user = Auth::user();

    $otherParticipantIds = array_values(array_diff(array_unique($request->participants), [$user->id]));

    if (empty($otherParticipantIds)) {
      return response()->json(['message' => 'Nhóm cần có ít nhất một thành viên khác ngoài bạn.'], 422);
    }

    if ($this->containsBlockedUser((int) $user->id, $otherParticipantIds)) {
      return response()->json(['message' => 'Không tìm thấy người dùng.'], 404);
    }

    // Create new group conversation
    $conversation = Conversation::create([
      'type' => 'group',
      'name' => $request->name,
      'created_by' => $user->id,
    ]);

    // The creator is the owner; everyone else joins as a regular member
    $conversation->participants()->attach($user->id, ['role' => 'owner']);
    foreach ($otherParticipantIds as $participantId) {
      $conversation->participants()->attach($participantId, ['role' => 'member']);
    }

    $conversation->load('participants.profile');

    $this->createSystemMessage(
      $conversation,
      sprintf('%s đã tạo nhóm "%s"', $this->displayName($user), $conversation->name),
      ['event' => 'group_created', 'actor_name' => $this->displayName($user), 'group_name' => $conversation->name]
    );

    foreach ($otherParticipantIds as $participantId) {
      NotificationService::createAddedToGroupNotification($participantId, $conversation, $user->id);
    }

    return response()->json([
      'id' => $conversation->id,
      'name' => $conversation->name,
      'type' => 'group',
      'avatar_url' => null,
      'created_by' => $conversation->created_by,
      'participants' => $conversation->participants->map(fn($p) => $this->formatParticipant($p, true)),
    ], 201);
  }

  /**
   * Update group conversation details. Any participant may rename the group — renaming
   * and changing the avatar are open to everyone; only kicking members, assigning
   * deputies, and deleting the group are restricted to owner/deputy.
   *
   * @param  \Illuminate\Http\Request  $request
   * @param  int  $conversationId
   * @return \Illuminate\Http\JsonResponse
   */
  public function updateGroupConversation(Request $request, $conversationId)
  {
    $request->validate([
      'name' => 'required|string|max:255'
    ]);

    $user = Auth::user();
    $conversation = Conversation::findOrFail($conversationId);

    if ($conversation->type !== 'group' || $conversation->is_public) {
      return response()->json(['message' => 'This is not a group conversation'], 400);
    }

    if (!$conversation->hasParticipant($user->id)) {
      return response()->json(['message' => 'Unauthorized'], 403);
    }

    if (!$conversation->canPerform($user->id, 'perm_change_name')) {
      return response()->json(['message' => 'Bạn không có quyền đổi tên nhóm.'], 403);
    }

    $oldName = $conversation->name;
    $conversation->update([
      'name' => $request->name
    ]);

    if ($oldName !== $conversation->name) {
      $this->createSystemMessage(
        $conversation,
        sprintf('%s đã đổi tên nhóm thành "%s"', $this->displayName($user), $conversation->name),
        ['event' => 'group_renamed', 'actor_name' => $this->displayName($user), 'group_name' => $conversation->name]
      );
    }

    return response()->json([
      'id' => $conversation->id,
      'name' => $conversation->name
    ]);
  }

  /**
   * Update a group conversation's avatar. Open to any participant, same as renaming.
   *
   * @param  \Illuminate\Http\Request  $request
   * @param  int  $conversationId
   * @return \Illuminate\Http\JsonResponse
   */
  public function updateGroupAvatar(Request $request, $conversationId)
  {
    $request->validate([
      'avatar' => 'required|mimes:jpg,jpeg,png,bmp,gif,svg,webp,heic,heif|max:5120',
    ]);

    $user = Auth::user();
    $conversation = Conversation::findOrFail($conversationId);

    if ($conversation->type !== 'group' || $conversation->is_public) {
      return response()->json(['message' => 'This is not a group conversation'], 400);
    }

    if (!$conversation->hasParticipant($user->id)) {
      return response()->json(['message' => 'Unauthorized'], 403);
    }

    if (!$conversation->canPerform($user->id, 'perm_change_avatar')) {
      return response()->json(['message' => 'Bạn không có quyền đổi ảnh đại diện nhóm.'], 403);
    }

    $oldAvatarPath = $conversation->avatar_url;
    $avatarFile = $request->file('avatar');
    if (\App\Services\HeicImageConverter::isHeic($avatarFile)) {
      $converted = \App\Services\HeicImageConverter::convertAndStore($avatarFile, 'group_avatars');
      if ($converted === null) {
        return response()->json(['message' => 'Không thể xử lý ảnh HEIC này, vui lòng thử ảnh khác.'], 422);
      }
      $path = $converted['path'];
    } else {
      $path = $avatarFile->store('group_avatars', 'public');
    }
    $conversation->update(['avatar_url' => $path]);

    if ($oldAvatarPath) {
      Storage::disk('public')->delete($oldAvatarPath);
    }

    $this->createSystemMessage(
      $conversation,
      sprintf('%s đã đổi ảnh đại diện nhóm', $this->displayName($user)),
      ['event' => 'group_avatar_changed', 'actor_name' => $this->displayName($user)]
    );

    return response()->json(['avatar_url' => $this->absoluteStorageUrl($path)]);
  }

  /**
   * Narrow a message query to senders the viewer is allowed to see. System
   * and guest messages (NULL user_id) are always kept - a plain
   * whereNotIn() would silently drop them because NULL NOT IN (...) is
   * never true in SQL.
   *
   * @param  \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Eloquent\Relations\Relation  $query
   * @param  int  $viewerId
   * @return \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Eloquent\Relations\Relation
   */
  private function messagesWithoutBlockedSenders($query, int $viewerId)
  {
    $hidden = UserBlocks::eitherWayIds($viewerId);
    if (empty($hidden)) {
      return $query;
    }

    return $query->where(function ($q) use ($hidden) {
      $q->whereNull('user_id')->orWhereNotIn('user_id', $hidden);
    });
  }

  /**
   * Whether this is a 1-on-1 thread whose other participant is blocked
   * either way relative to $viewerId.
   */
  private function isPrivateConversationBlocked(Conversation $conversation, int $viewerId): bool
  {
    if ($conversation->type !== 'private' || $conversation->is_public) {
      return false;
    }

    $other = $conversation->participants()->where('cyo_auth_accounts.id', '!=', $viewerId)->first();

    return $other ? $this->isBlockedEitherWay($viewerId, (int) $other->id) : false;
  }

  private function isBlockedEitherWay(int $userIdA, int $userIdB): bool
  {
    return UserBlocks::isBlockedEitherWay($userIdA, $userIdB);
  }

  /**
   * Whether any of $userIds is blocked either way relative to $viewerId.
   *
   * @param  int  $viewerId
   * @param  int[]  $userIds
   */
  private function containsBlockedUser(int $viewerId, array $userIds): bool
  {
    $hidden = UserBlocks::eitherWayIds($viewerId);

    return !empty(array_intersect(array_map('intval', $userIds), $hidden));
  }

  /**
   * Verify the conversation supports a chat background (any private or group
   * conversation the user participates in — never the single app-wide public
   * chat, which has no per-conversation settings at all) and the user may see it.
   *
   * @return \App\Models\Conversation|\Illuminate\Http\JsonResponse
   */
  private function conversationForBackground($conversationId, $userId, bool $requireChangePermission = false)
  {
    $conversation = Conversation::findOrFail($conversationId);

    if ($conversation->is_public) {
      return response()->json(['message' => 'The public chat has no custom background'], 400);
    }

    if (!$conversation->hasParticipant($userId)) {
      return response()->json(['message' => 'Unauthorized'], 403);
    }

    if ($requireChangePermission && $conversation->type === 'group' && !$conversation->canPerform($userId, 'perm_change_background')) {
      return response()->json(['message' => 'Bạn không có quyền đổi ảnh nền cuộc trò chuyện.'], 403);
    }

    return $conversation;
  }

  private function formatBackgroundHistoryEntry(ConversationBackgroundHistory $entry): array
  {
    return [
      'id' => $entry->user_content_id,
      'url' => $this->absoluteStorageUrl($entry->content->file_path ?? null),
      'used_at' => $entry->used_at?->toISOString(),
    ];
  }

  /**
   * Notify every other participant that the chat background changed.
   */
  private function notifyBackgroundChanged(Conversation $conversation, int $actorId): void
  {
    foreach ($conversation->participants as $participant) {
      if ($participant->id === $actorId) {
        continue;
      }
      NotificationService::createConversationBackgroundChangedNotification($participant->id, $conversation, $actorId);
    }
  }

  /**
   * Get the current chat background and this conversation's background history
   * (every image previously used, most recently used first, so participants can
   * pick an old one again without re-uploading).
   *
   * @param  int  $conversationId
   * @return \Illuminate\Http\JsonResponse
   */
  public function getConversationBackground($conversationId)
  {
    $user = Auth::user();
    $conversation = $this->conversationForBackground($conversationId, $user->id);
    if (!$conversation instanceof Conversation) {
      return $conversation;
    }

    $conversation->load('backgroundContent', 'backgroundHistory.content');

    return response()->json([
      'background_url' => $this->absoluteStorageUrl($conversation->backgroundContent->file_path ?? null),
      'history' => $conversation->backgroundHistory->map(fn($entry) => $this->formatBackgroundHistoryEntry($entry))->values(),
    ]);
  }

  /**
   * Upload a new image and set it as this conversation's chat background.
   * Any participant of a private or group conversation may do this. Goes
   * through the same async compression pipeline as every other image upload.
   *
   * @param  \Illuminate\Http\Request  $request
   * @param  int  $conversationId
   * @return \Illuminate\Http\JsonResponse
   */
  public function uploadConversationBackground(Request $request, $conversationId)
  {
    // Plain 'image' rejects HEIC/HEIF outright, which is what Android hands
    // over for "Live Photos" synced from iCloud/Google Photos (they're
    // stored as HEIC stills, not a video) - that's the 422 users were
    // hitting even though it looked like a normal photo pick to them.
    $request->validate([
      'image' => 'required|mimes:jpg,jpeg,png,bmp,gif,svg,webp,heic,heif|max:10240',
    ]);

    $user = Auth::user();
    $conversation = $this->conversationForBackground($conversationId, $user->id, true);
    if (!$conversation instanceof Conversation) {
      return $conversation;
    }

    $file = $request->file('image');
    $originalExt = strtolower($file->getClientOriginalExtension());
    $isHeic = \App\Services\HeicImageConverter::isHeic($file);

    if ($isHeic) {
      // Most browsers (and Android's own WebView) can't render HEIC in an
      // <img> tag, so convert it to a JPEG the rest of the app can already
      // display everywhere, instead of just accepting-and-breaking it.
      $converted = \App\Services\HeicImageConverter::convertAndStore($file, 'chat_backgrounds');

      if ($converted === null) {
        return response()->json(['message' => 'Không thể xử lý ảnh HEIC này, vui lòng thử ảnh khác.'], 422);
      }

      $fileName = $converted['file_name'];
      $path = $converted['path'];
      $mimeType = $converted['mime'];
      $fileSize = $converted['size'];
    } else {
      $fileName = time() . '_' . uniqid() . '.' . $originalExt;
      $path = $file->storeAs('chat_backgrounds', $fileName, 'public');
      $mimeType = $file->getMimeType();
      $fileSize = $file->getSize();
    }

    $userContent = UserContent::create([
      'user_id' => $user->id,
      'file_name' => $fileName,
      'file_path' => $path,
      'file_type' => $mimeType,
      'file_size' => $fileSize,
    ]);

    // Chat backgrounds are stored uncompressed — unlike regular post/message
    // images, they're viewed full-bleed behind text so compression artifacts
    // are much more visible.
    ConversationBackgroundHistory::updateOrCreate(
      ['conversation_id' => $conversation->id, 'user_content_id' => $userContent->id],
      ['set_by' => $user->id, 'used_at' => now()]
    );

    $conversation->update(['background_content_id' => $userContent->id]);

    $backgroundUrl = $this->absoluteStorageUrl($userContent->file_path);

    $this->createSystemMessage(
      $conversation,
      sprintf('%s đã đổi ảnh nền cuộc trò chuyện', $this->displayName($user)),
      ['event' => 'background_changed', 'actor_name' => $this->displayName($user), 'background_url' => $backgroundUrl]
    );

    $this->notifyBackgroundChanged($conversation, $user->id);

    return response()->json(['background_url' => $backgroundUrl]);
  }

  /**
   * Re-select a previously used background image from this conversation's
   * history, without re-uploading it.
   *
   * @param  \Illuminate\Http\Request  $request
   * @param  int  $conversationId
   * @return \Illuminate\Http\JsonResponse
   */
  public function selectConversationBackground(Request $request, $conversationId)
  {
    $request->validate([
      'user_content_id' => 'required|integer',
    ]);

    $user = Auth::user();
    $conversation = $this->conversationForBackground($conversationId, $user->id, true);
    if (!$conversation instanceof Conversation) {
      return $conversation;
    }

    $historyEntry = ConversationBackgroundHistory::where('conversation_id', $conversation->id)
      ->where('user_content_id', $request->user_content_id)
      ->with('content')
      ->first();

    if (!$historyEntry) {
      return response()->json(['message' => 'This image is not in this conversation\'s background history'], 404);
    }

    $historyEntry->update(['used_at' => now()]);
    $conversation->update(['background_content_id' => $historyEntry->user_content_id]);

    $backgroundUrl = $this->absoluteStorageUrl($historyEntry->content->file_path ?? null);

    $this->createSystemMessage(
      $conversation,
      sprintf('%s đã đổi ảnh nền cuộc trò chuyện', $this->displayName($user)),
      ['event' => 'background_changed', 'actor_name' => $this->displayName($user), 'background_url' => $backgroundUrl]
    );

    $this->notifyBackgroundChanged($conversation, $user->id);

    return response()->json(['background_url' => $backgroundUrl]);
  }

  /**
   * Clear the chat background back to the default appearance. The image stays
   * in the conversation's background history so it can still be picked again.
   *
   * @param  int  $conversationId
   * @return \Illuminate\Http\JsonResponse
   */
  public function resetConversationBackground($conversationId)
  {
    $user = Auth::user();
    $conversation = $this->conversationForBackground($conversationId, $user->id, true);
    if (!$conversation instanceof Conversation) {
      return $conversation;
    }

    $conversation->update(['background_content_id' => null]);

    $this->createSystemMessage(
      $conversation,
      sprintf('%s đã đặt lại ảnh nền mặc định', $this->displayName($user)),
      ['event' => 'background_reset', 'actor_name' => $this->displayName($user), 'background_url' => null]
    );

    $this->notifyBackgroundChanged($conversation, $user->id);

    return response()->json(['background_url' => null]);
  }

  /**
   * Get details of a group conversation, including participants and their roles.
   *
   * @param  int  $conversationId
   * @return \Illuminate\Http\JsonResponse
   */
  public function getGroupDetails($conversationId)
  {
    $user = Auth::user();
    $conversation = Conversation::findOrFail($conversationId);

    if ($conversation->type !== 'group' || $conversation->is_public) {
      return response()->json(['message' => 'This is not a group conversation'], 400);
    }

    if (!$conversation->hasParticipant($user->id)) {
      return response()->json(['message' => 'Unauthorized'], 403);
    }

    $conversation->load('participants.profile');

    return response()->json([
      'id' => $conversation->id,
      'name' => $conversation->name,
      'type' => $conversation->type,
      'avatar_url' => $conversation->avatar_url ? $this->absoluteStorageUrl($conversation->avatar_url) : null,
      'created_by' => $conversation->created_by,
      'created_at' => $conversation->created_at?->toISOString(),
      'is_owner' => $conversation->isOwner($user->id),
      'is_deputy' => $conversation->isDeputy($user->id),
      'can_manage' => $conversation->isManager($user->id),
      'permissions' => $this->formatGroupPermissions($conversation, $user->id),
      'participants' => $conversation->participants
        ->reject(fn($p) => $this->isBlockedEitherWay((int) $user->id, (int) $p->id))
        ->values()
        ->map(fn($p) => $this->formatParticipant($p, true)),
    ]);
  }

  /**
   * Build the permissions payload for a group: the raw setting per action plus
   * whether the current user is allowed to perform each one right now.
   *
   * @param  \App\Models\Conversation  $conversation
   * @param  int  $userId
   * @return array
   */
  private function formatGroupPermissions(Conversation $conversation, $userId): array
  {
    $settings = [];
    $canDo = [];

    foreach (array_keys(Conversation::PERMISSION_KEYS) as $key) {
      $settings[$key] = $conversation->{$key};
      $canDo[$key] = $key === 'perm_share_invite_link' && $conversation->{$key} === 'none'
        ? false
        : $conversation->canPerform($userId, $key);
    }

    return [
      'settings' => $settings,
      'can' => $canDo,
    ];
  }

  /**
   * Update a group's permission settings (who may rename, change avatar/background,
   * remove members, share the invite link, invite members). Owner only.
   *
   * @param  \Illuminate\Http\Request  $request
   * @param  int  $conversationId
   * @return \Illuminate\Http\JsonResponse
   */
  public function updateGroupPermissions(Request $request, $conversationId)
  {
    $user = Auth::user();
    $conversation = Conversation::findOrFail($conversationId);

    if ($conversation->type !== 'group' || $conversation->is_public) {
      return response()->json(['message' => 'This is not a group conversation'], 400);
    }

    if (!$conversation->isOwner($user->id)) {
      return response()->json(['message' => 'Chỉ trưởng nhóm mới có thể thay đổi cài đặt quản lý nhóm.'], 403);
    }

    $rules = [];
    foreach (Conversation::PERMISSION_KEYS as $key => $allowedValues) {
      $rules[$key] = ['sometimes', 'string', 'in:' . implode(',', $allowedValues)];
    }
    $request->validate($rules);

    $updates = array_intersect_key($request->all(), Conversation::PERMISSION_KEYS);

    if (empty($updates)) {
      return response()->json(['message' => 'Không có thay đổi nào được gửi lên.'], 422);
    }

    // Only mention keys whose value actually changed, so re-saving the same
    // setting doesn't spam the conversation with a no-op system message.
    $changedUpdates = array_filter(
      $updates,
      fn($value, $key) => $conversation->{$key} !== $value,
      ARRAY_FILTER_USE_BOTH
    );

    $conversation->update($updates);

    // Sharing disabled entirely — kill the active link so it can't keep circulating.
    if (($updates['perm_share_invite_link'] ?? null) === 'none' && $conversation->invite_token) {
      $conversation->update(['invite_token' => null]);
    }

    if (!empty($changedUpdates)) {
      $actorName = $this->displayName($user);
      foreach ($changedUpdates as $key => $value) {
        $this->createSystemMessage(
          $conversation,
          $this->formatPermissionChangeMessage($actorName, $key, $value),
          [
            'event' => 'permission_changed',
            'actor_id' => $user->id,
            'actor_name' => $actorName,
            'permission_key' => $key,
            'permission_value' => $value,
          ]
        );
      }
    }

    return response()->json([
      'message' => 'Đã cập nhật cài đặt quản lý nhóm thành công.',
      'permissions' => $this->formatGroupPermissions($conversation, $user->id),
    ]);
  }

  /**
   * Build a human-readable system message describing a single permission change,
   * e.g. "Đào Phúc đã giới hạn chia sẻ liên kết mời cho chỉ trưởng nhóm".
   *
   * @param  string  $actorName
   * @param  string  $key  One of Conversation::PERMISSION_KEYS
   * @param  string  $value
   * @return string
   */
  private function formatPermissionChangeMessage(string $actorName, string $key, string $value): string
  {
    $actionLabels = [
      'perm_change_name' => 'đổi tên nhóm',
      'perm_change_avatar' => 'đổi ảnh đại diện nhóm',
      'perm_change_background' => 'đổi ảnh nền cuộc trò chuyện',
      'perm_remove_members' => 'xóa thành viên',
      'perm_share_invite_link' => 'chia sẻ liên kết mời',
      'perm_invite_members' => 'mời thành viên',
    ];

    $valueLabels = [
      'owner' => 'chỉ trưởng nhóm',
      'deputy' => 'trưởng nhóm và phó nhóm',
      'member' => 'tất cả thành viên',
    ];

    $action = $actionLabels[$key] ?? $key;

    if ($value === 'none') {
      // Only perm_share_invite_link supports 'none' — disabling it entirely
      // reads more naturally than "cho phép ... không có ai".
      return sprintf('%s đã tắt tính năng %s', $actorName, $action);
    }

    return sprintf('%s đã giới hạn quyền %s cho %s', $actorName, $action, $valueLabels[$value] ?? $value);
  }

  /**
   * Get read-receipt data for a group conversation: every other participant's
   * last_read_at timestamp. The frontend derives "seen by" avatars from this by
   * finding, per participant, the newest message whose created_at they've read
   * past — there's no per-message read table, just like Messenger doesn't need
   * one either (a single "read up to this point in time" timestamp is enough).
   *
   * @param  int  $conversationId
   * @return \Illuminate\Http\JsonResponse
   */
  public function getGroupSeenReceipts($conversationId)
  {
    $user = Auth::user();
    $conversation = Conversation::findOrFail($conversationId);

    if ($conversation->type !== 'group') {
      return response()->json(['message' => 'This is not a group conversation'], 400);
    }

    if (!$conversation->hasParticipant($user->id)) {
      return response()->json(['message' => 'Unauthorized'], 403);
    }

    $settings = NotificationSettings::where('user_id', $user->id)->first();
    $readReceiptsEnabled = $settings ? ($settings->chat_read_receipts ?? true) : true;

    if (!$readReceiptsEnabled) {
      return response()->json(['participants' => []]);
    }

    $participants = $conversation->participants()
      ->where('cyo_auth_accounts.id', '!=', $user->id)
      ->with('profile')
      ->get();

    // Filter out participants who have disabled read receipts (they appear unread to others)
    $participantSettings = NotificationSettings::whereIn('user_id', $participants->pluck('id'))
      ->pluck('chat_read_receipts', 'user_id');

    return response()->json([
      'participants' => $participants
        ->filter(function ($p) use ($participantSettings) {
          return $participantSettings->get($p->id, true) !== false;
        })
        ->map(function ($p) {
          $data = $this->formatParticipant($p);
          $data['last_read_at'] = $p->pivot->last_read_at
            ? Carbon::parse($p->pivot->last_read_at)->toISOString()
            : null;

          return $data;
        })->values(),
    ]);
  }

  /**
   * Add participants to a group conversation. Any current member may add new participants.
   *
   * @param  \Illuminate\Http\Request  $request
   * @param  int  $conversationId
   * @return \Illuminate\Http\JsonResponse
   */
  public function addGroupParticipants(Request $request, $conversationId)
  {
    $request->validate([
      'participants' => 'required|array|min:1',
      'participants.*' => 'exists:cyo_auth_accounts,id'
    ]);

    $user = Auth::user();
    $conversation = Conversation::findOrFail($conversationId);

    if ($conversation->type !== 'group' || $conversation->is_public) {
      return response()->json(['message' => 'This is not a group conversation'], 400);
    }

    if (!$conversation->hasParticipant($user->id)) {
      return response()->json(['message' => 'Unauthorized'], 403);
    }

    if (!$conversation->canPerform($user->id, 'perm_invite_members')) {
      return response()->json(['message' => 'Bạn không có quyền mời thành viên vào nhóm.'], 403);
    }

    $existingIds = $conversation->participants()->pluck('cyo_auth_accounts.id')->toArray();
    $newParticipantIds = array_values(array_diff(array_unique($request->participants), $existingIds));

    if (empty($newParticipantIds)) {
      return response()->json(['message' => 'Tất cả người dùng đã ở trong nhóm.'], 422);
    }

    if ($this->containsBlockedUser((int) $user->id, $newParticipantIds)) {
      return response()->json(['message' => 'Không tìm thấy người dùng.'], 404);
    }

    foreach ($newParticipantIds as $participantId) {
      $conversation->participants()->attach($participantId, ['role' => 'member']);
    }

    $conversation->load('participants.profile');

    $addedNames = $conversation->participants
      ->whereIn('id', $newParticipantIds)
      ->map(fn($p) => $this->displayName($p))
      ->implode(', ');
    $this->createSystemMessage(
      $conversation,
      sprintf('%s đã thêm %s vào nhóm', $this->displayName($user), $addedNames),
      ['event' => 'members_added', 'actor_name' => $this->displayName($user), 'member_names' => $addedNames]
    );

    foreach ($newParticipantIds as $participantId) {
      NotificationService::createAddedToGroupNotification($participantId, $conversation, $user->id);
    }

    return response()->json([
      'participants' => $conversation->participants->map(fn($p) => $this->formatParticipant($p, true)),
    ]);
  }

  /**
   * Remove a participant from a group conversation. The owner or a deputy may remove
   * a regular member; only the owner may remove a deputy; the owner can never be
   * removed this way (they must leave, transfer ownership, or delete the group).
   * Any participant may always remove themselves (i.e. leave the group).
   *
   * @param  int  $conversationId
   * @param  int  $userId
   * @return \Illuminate\Http\JsonResponse
   */
  public function removeGroupParticipant($conversationId, $userId)
  {
    $user = Auth::user();
    $conversation = Conversation::findOrFail($conversationId);

    if ($conversation->type !== 'group' || $conversation->is_public) {
      return response()->json(['message' => 'This is not a group conversation'], 400);
    }

    if (!$conversation->hasParticipant($user->id)) {
      return response()->json(['message' => 'Unauthorized'], 403);
    }

    $isSelfLeave = (int) $userId === (int) $user->id;

    if (!$isSelfLeave) {
      if (!$conversation->canPerform($user->id, 'perm_remove_members')) {
        return response()->json(['message' => 'Bạn không có quyền xóa thành viên khỏi nhóm.'], 403);
      }
      if ($conversation->isOwner($userId)) {
        return response()->json(['message' => 'Không thể xóa trưởng nhóm khỏi nhóm.'], 403);
      }
      if (!$conversation->isOwner($user->id) && $conversation->isDeputy($userId)) {
        return response()->json(['message' => 'Chỉ trưởng nhóm mới có thể xóa phó nhóm khỏi nhóm.'], 403);
      }
    }

    if (!$conversation->hasParticipant($userId)) {
      return response()->json(['message' => 'Người dùng không ở trong nhóm.'], 404);
    }

    $removedUser = AuthAccount::with('profile')->find($userId);
    $wasOwner = $conversation->isOwner($userId);

    $conversation->participants()->detach($userId);

    $this->handlePostParticipantRemoval($conversation, $removedUser, $wasOwner, $isSelfLeave, $user);

    return response()->json(['message' => 'Participant removed successfully']);
  }

  /**
   * Leave a group conversation. Thin convenience wrapper around removeGroupParticipant()
   * that always targets the authenticated user.
   *
   * @param  int  $conversationId
   * @return \Illuminate\Http\JsonResponse
   */
  public function leaveGroupConversation($conversationId)
  {
    return $this->removeGroupParticipant($conversationId, Auth::id());
  }

  /**
   * Delete a group conversation entirely (as opposed to just leaving it). Only the
   * owner may do this — deputies can manage members but can't dissolve the group.
   *
   * @param  int  $conversationId
   * @return \Illuminate\Http\JsonResponse
   */
  public function deleteGroupConversation($conversationId)
  {
    $user = Auth::user();
    $conversation = Conversation::findOrFail($conversationId);

    if ($conversation->type !== 'group' || $conversation->is_public) {
      return response()->json(['message' => 'This is not a group conversation'], 400);
    }

    if (!$conversation->isOwner($user->id)) {
      return response()->json(['message' => 'Chỉ trưởng nhóm mới có thể xóa nhóm.'], 403);
    }

    // Messages/participants cascade at the DB level.
    $conversation->delete();

    return response()->json(['message' => 'Đã xóa nhóm thành công.']);
  }

  /**
   * Promote a participant to deputy (phó nhóm). Owner only. A group can have multiple
   * deputies; deputies get the same management powers as the owner except deleting
   * the group or assigning/removing other deputies.
   *
   * @param  \Illuminate\Http\Request  $request
   * @param  int  $conversationId
   * @return \Illuminate\Http\JsonResponse
   */
  public function addGroupDeputy(Request $request, $conversationId)
  {
    $request->validate(['user_id' => 'required|integer|exists:cyo_auth_accounts,id']);

    $user = Auth::user();
    $conversation = Conversation::findOrFail($conversationId);

    if ($conversation->type !== 'group' || $conversation->is_public) {
      return response()->json(['message' => 'This is not a group conversation'], 400);
    }

    if (!$conversation->isOwner($user->id)) {
      return response()->json(['message' => 'Chỉ trưởng nhóm mới có thể chỉ định phó nhóm.'], 403);
    }

    $targetId = (int) $request->user_id;

    if (!$conversation->hasParticipant($targetId)) {
      return response()->json(['message' => 'Người dùng không ở trong nhóm.'], 404);
    }

    if ($conversation->isOwner($targetId)) {
      return response()->json(['message' => 'Trưởng nhóm đã có toàn quyền quản lý.'], 422);
    }

    if ($conversation->isDeputy($targetId)) {
      return response()->json(['message' => 'Người dùng đã là phó nhóm.'], 422);
    }

    $conversation->participants()->updateExistingPivot($targetId, ['role' => 'deputy']);

    $target = AuthAccount::with('profile')->find($targetId);
    $this->createSystemMessage(
      $conversation,
      sprintf('%s đã chỉ định %s làm phó nhóm', $this->displayName($user), $this->displayName($target)),
      ['event' => 'deputy_assigned', 'actor_name' => $this->displayName($user), 'target_name' => $this->displayName($target)]
    );
    NotificationService::createGroupRoleChangedNotification($targetId, $conversation, $user->id, 'deputy');

    return response()->json(['message' => 'Đã chỉ định phó nhóm thành công.']);
  }

  /**
   * Demote a deputy back to a regular member. Owner only.
   *
   * @param  int  $conversationId
   * @param  int  $userId
   * @return \Illuminate\Http\JsonResponse
   */
  public function removeGroupDeputy($conversationId, $userId)
  {
    $user = Auth::user();
    $conversation = Conversation::findOrFail($conversationId);

    if ($conversation->type !== 'group' || $conversation->is_public) {
      return response()->json(['message' => 'This is not a group conversation'], 400);
    }

    if (!$conversation->isOwner($user->id)) {
      return response()->json(['message' => 'Chỉ trưởng nhóm mới có thể gỡ phó nhóm.'], 403);
    }

    if (!$conversation->isDeputy($userId)) {
      return response()->json(['message' => 'Người dùng không phải là phó nhóm.'], 422);
    }

    $conversation->participants()->updateExistingPivot($userId, ['role' => 'member']);

    $target = AuthAccount::with('profile')->find($userId);
    $this->createSystemMessage(
      $conversation,
      sprintf('%s đã gỡ %s khỏi vai trò phó nhóm', $this->displayName($user), $this->displayName($target)),
      ['event' => 'deputy_removed', 'actor_name' => $this->displayName($user), 'target_name' => $this->displayName($target)]
    );
    NotificationService::createGroupRoleChangedNotification($userId, $conversation, $user->id, 'member');

    return response()->json(['message' => 'Đã gỡ phó nhóm thành công.']);
  }

  /**
   * Transfer group ownership to another participant. Owner only, and voluntary
   * (as opposed to the random succession that kicks in when an owner leaves/is
   * removed without nominating a successor). The previous owner becomes a regular
   * member — they can be re-promoted to deputy afterwards if desired.
   *
   * @param  \Illuminate\Http\Request  $request
   * @param  int  $conversationId
   * @return \Illuminate\Http\JsonResponse
   */
  public function transferGroupOwnership(Request $request, $conversationId)
  {
    $request->validate(['user_id' => 'required|integer|exists:cyo_auth_accounts,id']);

    $user = Auth::user();
    $conversation = Conversation::findOrFail($conversationId);

    if ($conversation->type !== 'group' || $conversation->is_public) {
      return response()->json(['message' => 'This is not a group conversation'], 400);
    }

    if (!$conversation->isOwner($user->id)) {
      return response()->json(['message' => 'Chỉ trưởng nhóm mới có thể chuyển quyền trưởng nhóm.'], 403);
    }

    $newOwnerId = (int) $request->user_id;

    if ($newOwnerId === $user->id) {
      return response()->json(['message' => 'Bạn đã là trưởng nhóm.'], 422);
    }

    if (!$conversation->hasParticipant($newOwnerId)) {
      return response()->json(['message' => 'Người dùng không ở trong nhóm.'], 404);
    }

    $newOwner = AuthAccount::with('profile')->find($newOwnerId);

    $conversation->participants()->updateExistingPivot($user->id, ['role' => 'member']);
    $conversation->participants()->updateExistingPivot($newOwnerId, ['role' => 'owner']);

    $this->createSystemMessage(
      $conversation,
      sprintf('%s đã chuyển quyền trưởng nhóm cho %s', $this->displayName($user), $this->displayName($newOwner)),
      ['event' => 'ownership_transferred', 'actor_name' => $this->displayName($user), 'new_owner_name' => $this->displayName($newOwner)]
    );
    NotificationService::createGroupRoleChangedNotification($newOwnerId, $conversation, $user->id, 'owner');

    return response()->json(['message' => 'Đã chuyển quyền trưởng nhóm thành công.']);
  }

  /**
   * Get (or lazily create) this group's invite link. Open to any participant.
   *
   * @param  int  $conversationId
   * @return \Illuminate\Http\JsonResponse
   */
  public function getGroupInviteLink($conversationId)
  {
    $user = Auth::user();
    $conversation = Conversation::findOrFail($conversationId);

    if ($conversation->type !== 'group' || $conversation->is_public) {
      return response()->json(['message' => 'This is not a group conversation'], 400);
    }

    if (!$conversation->hasParticipant($user->id)) {
      return response()->json(['message' => 'Unauthorized'], 403);
    }

    if ($conversation->perm_share_invite_link === 'none') {
      if ($conversation->invite_token) {
        $conversation->update(['invite_token' => null]);
      }
      return response()->json(['message' => 'Liên kết mời nhóm đã bị vô hiệu hóa.'], 403);
    }

    if (!$conversation->canPerform($user->id, 'perm_share_invite_link')) {
      return response()->json(['message' => 'Bạn không có quyền chia sẻ liên kết mời nhóm.'], 403);
    }

    if (!$conversation->invite_token) {
      $conversation->update(['invite_token' => Str::random(32)]);
    }

    return response()->json($this->formatInviteLink($conversation));
  }

  /**
   * Regenerate this group's invite link, invalidating the previous one.
   *
   * @param  int  $conversationId
   * @return \Illuminate\Http\JsonResponse
   */
  public function regenerateGroupInviteLink($conversationId)
  {
    $user = Auth::user();
    $conversation = Conversation::findOrFail($conversationId);

    if ($conversation->type !== 'group' || $conversation->is_public) {
      return response()->json(['message' => 'This is not a group conversation'], 400);
    }

    if (!$conversation->hasParticipant($user->id)) {
      return response()->json(['message' => 'Unauthorized'], 403);
    }

    if ($conversation->perm_share_invite_link === 'none' || !$conversation->canPerform($user->id, 'perm_share_invite_link')) {
      return response()->json(['message' => 'Bạn không có quyền chia sẻ liên kết mời nhóm.'], 403);
    }

    $conversation->update(['invite_token' => Str::random(32)]);

    return response()->json($this->formatInviteLink($conversation));
  }

  /**
   * Build the shareable invite-link payload for a group.
   *
   * @param  \App\Models\Conversation  $conversation
   * @return array
   */
  private function formatInviteLink(Conversation $conversation): array
  {
    $baseUrl = rtrim(env('APP_UI_URL', 'https://chuyenbienhoa.com'), '/');

    return [
      'invite_token' => $conversation->invite_token,
      'invite_url' => "{$baseUrl}/invite/{$conversation->invite_token}",
    ];
  }

  /**
   * Public preview of a group invite link (no auth required) — the web landing page
   * needs enough info to render "You've been invited to join <name>" before the
   * visitor necessarily logs in.
   *
   * @param  string  $token
   * @return \Illuminate\Http\JsonResponse
   */
  public function getGroupInvitePreview($token)
  {
    $conversation = Conversation::where('invite_token', $token)->first();

    if (!$conversation) {
      return response()->json(['message' => 'Liên kết mời không hợp lệ hoặc đã hết hạn.'], 404);
    }

    $user = Auth::guard('sanctum')->user() ?? Auth::user();

    return response()->json([
      'conversation_id' => $conversation->id,
      'name' => $conversation->name,
      'avatar_url' => $conversation->avatar_url ? $this->absoluteStorageUrl($conversation->avatar_url) : null,
      'member_count' => $conversation->participants()->count(),
      'already_member' => $user ? $conversation->hasParticipant($user->id) : false,
    ]);
  }

  /**
   * Join a group via its invite link. Requires auth. Idempotent — joining a group
   * you're already a member of just reports success without duplicating anything.
   *
   * @param  string  $token
   * @return \Illuminate\Http\JsonResponse
   */
  public function joinGroupViaInvite($token)
  {
    $user = Auth::user();
    $conversation = Conversation::where('invite_token', $token)->first();

    if (!$conversation) {
      return response()->json(['message' => 'Liên kết mời không hợp lệ hoặc đã hết hạn.'], 404);
    }

    if ($conversation->hasParticipant($user->id)) {
      return response()->json(['conversation_id' => $conversation->id, 'already_member' => true]);
    }

    $conversation->participants()->attach($user->id, ['role' => 'member']);

    $this->createSystemMessage(
      $conversation,
      sprintf('%s đã tham gia nhóm qua lời mời', $this->displayName($user)),
      ['event' => 'joined_via_invite', 'actor_name' => $this->displayName($user)]
    );

    return response()->json(['conversation_id' => $conversation->id, 'already_member' => false], 201);
  }

  /**
   * After a participant is detached from a group: delete the group if it's now empty,
   * otherwise post a system message, notify the removed user (if kicked), and promote
   * a random remaining participant to owner if the one who left/was removed was the owner.
   *
   * @param  \App\Models\Conversation  $conversation
   * @param  \App\Models\AuthAccount|null  $removedUser
   * @param  bool  $wasOwner
   * @param  bool  $isSelfLeave
   * @param  \App\Models\AuthAccount  $actor
   * @return void
   */
  private function handlePostParticipantRemoval(Conversation $conversation, ?AuthAccount $removedUser, bool $wasOwner, bool $isSelfLeave, AuthAccount $actor): void
  {
    $remaining = $conversation->participants()->with('profile')->get();

    if ($remaining->isEmpty()) {
      // No one left in the group — delete it (messages/participants cascade at the DB level).
      $conversation->delete();
      return;
    }

    if ($removedUser) {
      $actorName = $this->displayName($actor);
      $removedName = $this->displayName($removedUser);
      $this->createSystemMessage(
        $conversation,
        $isSelfLeave ? "{$removedName} đã rời khỏi nhóm" : "{$actorName} đã xóa {$removedName} khỏi nhóm",
        $isSelfLeave
          ? ['event' => 'member_left', 'member_name' => $removedName]
          : ['event' => 'member_removed', 'actor_name' => $actorName, 'member_name' => $removedName]
      );

      if (!$isSelfLeave) {
        NotificationService::createRemovedFromGroupNotification($removedUser->id, $conversation, $actor->id);
      }
    }

    if ($wasOwner) {
      // The group must always have an owner — randomly draw one from whoever's left
      // (deputies included; being a deputy doesn't give priority here).
      $newOwner = $remaining->random();
      $conversation->participants()->updateExistingPivot($newOwner->id, ['role' => 'owner']);
      $this->createSystemMessage(
        $conversation,
        sprintf('%s đã trở thành trưởng nhóm mới', $this->displayName($newOwner)),
        ['event' => 'owner_randomly_assigned', 'new_owner_name' => $this->displayName($newOwner)]
      );
    }
  }

  /**
   * Format a participant (AuthAccount with loaded profile) for API responses.
   *
   * @param  \App\Models\AuthAccount  $participant
   * @param  bool  $includeRole  Include the participant's group role (owner/member) from the pivot
   * @return array
   */
  private function formatParticipant($participant, bool $includeRole = false): array
  {
    $data = [
      'id' => $participant->id,
      'username' => $participant->username,
      'profile_name' => $participant->profile->profile_name ?? $participant->username,
      'avatar_url' => $participant->avatarUrl(),
      'profile_theme' => ProfileThemeService::forAuthor($participant),
    ];

    if ($includeRole && isset($participant->pivot)) {
      $data['role'] = $participant->pivot->role;
    }

    return $data;
  }

  /**
   * Get the display name (profile name, falling back to username) for a user.
   *
   * @param  \App\Models\AuthAccount  $user
   * @return string
   */
  private function displayName(AuthAccount $user): string
  {
    return $user->profile->profile_name ?? $user->username;
  }

  /**
   * Build an absolute URL for a file on the 'public' storage disk.
   *
   * Storage::url() only returns an absolute URL when the 'public' disk's own
   * 'url' config (filesystems.php, derived from env('APP_URL')) is set — if
   * APP_URL isn't picked up there, it silently falls back to a host-relative
   * path like "/storage/...". Served from an API response, a relative path
   * gets resolved by the browser against whatever page it's rendered on
   * (e.g. the web frontend's own origin), not this API's — so always prefix
   * config('app.url') explicitly here, the same way avatar URLs already do
   * elsewhere in this controller, instead of trusting Storage::url() alone.
   *
   * @param  string|null  $path
   * @return string|null
   */
  private function absoluteStorageUrl(?string $path): ?string
  {
    if (!$path) {
      return null;
    }

    $url = Storage::url($path);

    // Already absolute (e.g. a cloud disk, or a server where APP_URL is
    // correctly picked up by the filesystem config) — don't double-prefix.
    if (Str::startsWith($url, ['http://', 'https://'])) {
      return $url;
    }

    return rtrim(config('app.url'), '/') . $url;
  }

  /**
   * Post a system-authored message into a conversation (e.g. "X added Y to the group")
   * and broadcast it like a regular message so all connected clients see it live.
   *
   * @param  \App\Models\Conversation  $conversation
   * @param  string  $content
   * @param  array|null  $metadata  Extra structured data clients can key off of
   *                                (e.g. a background-changed event carrying the
   *                                new background_url) without a second request.
   * @return \App\Models\Message
   */
  public function createSystemMessage(Conversation $conversation, string $content, ?array $metadata = null): Message
  {
    $message = Message::create([
      'conversation_id' => $conversation->id,
      'user_id' => null,
      'content' => $content,
      'type' => 'system',
      'metadata' => $metadata,
    ]);

    $conversation->touch();

    $messageData = [
      'id' => $message->id,
      'content' => $message->content,
      'type' => 'system',
      'file_url' => null,
      'is_edited' => false,
      'is_forwarded' => false,
      'is_myself' => false,
      'sender' => [
        'id' => null,
        'username' => 'system',
        'profile_name' => 'Hệ thống',
        'avatar_url' => null,
        'is_ai' => false,
      ],
      'created_at' => $message->created_at?->toISOString(),
      'created_at_human' => $message->created_at?->diffForHumans(),
      'read_at' => null,
      'metadata' => $metadata,
      'reply_to' => null,
      'reactions' => ['summary' => [], 'total' => 0, 'my_reactions' => []],
    ];

    // Broadcast to everyone (including the acting user's own other sessions) — there is
    // no optimistic client-side render for system messages, unlike user-sent messages.
    broadcast(new MessageSent($conversation->id, $messageData));

    return $message;
  }

  /**
   * Suggest users to mention (@) in a conversation.
   * For group/public conversations: search among participants.
   * For private conversations: return the other participant if query matches.
   *
   * @param  \Illuminate\Http\Request  $request
   * @param  int  $conversationId
   * @return \Illuminate\Http\JsonResponse
   */
  public function mentionSuggestions(Request $request, $conversationId)
  {
    $request->validate(['q' => 'required|string|min:1|max:50']);

    $user = Auth::user();
    $conversation = Conversation::findOrFail($conversationId);

    $isPublicChat = $conversation->is_public;

    if (!$isPublicChat && !$conversation->hasParticipant($user->id)) {
      return response()->json(['message' => 'Unauthorized'], 403);
    }

    $query = $request->input('q');

    $users = $conversation->participants()
      ->where('cyo_auth_accounts.id', '!=', $user->id)
      ->where('cyo_auth_accounts.is_ai', false)
      ->notBlockedWithViewer()
      ->where(function ($q) use ($query) {
        $q->whereRaw('LOWER(username) LIKE ?', ['%' . strtolower($query) . '%'])
          ->orWhereHas('profile', function ($q2) use ($query) {
            $q2->whereRaw('LOWER(profile_name) LIKE ?', ['%' . strtolower($query) . '%']);
          });
      })
      ->with('profile')
      ->limit(10)
      ->get()
      ->map(fn($u) => [
        'id' => $u->id,
        'username' => $u->username,
        'profile_name' => $u->profile->profile_name ?? $u->username,
        'avatar_url' => $u->avatarUrl(),
      ])->values()->all();

    // Prepend @all only in group/public chats, not in 1-on-1 private conversations
    if ($conversation->type !== 'private' && str_contains('all', strtolower($query))) {
      array_unshift($users, [
        'id' => null,
        'username' => 'all',
        'profile_name' => 'Mention everyone',
        'avatar_url' => config('app.url') . '/images/megaphone.avif',
      ]);
    }

    return response()->json(['suggestions' => $users]);
  }

  /**
   * Search for a user by username to start a new conversation.
   *
   * @param  \Illuminate\Http\Request  $request
   * @return \Illuminate\Http\JsonResponse
   */
  public function searchUserForChat(Request $request)
  {
    $request->validate([
      'username' => 'required|string|min:1'
    ]);

    $user = Auth::user();
    $searchTerm = $request->username;

    // Find user with exact username match (case-insensitive). Deliberately
    // does NOT exclude is_ai here (unlike every other search/mention/
    // suggestion endpoint) - this is the one sanctioned way to discover an
    // AI persona and start a private 1-on-1 with it; it's still invisible to
    // group-member pickers, forum/chat mentions, and general search.
    $foundUser = AuthAccount::where('id', '!=', $user->id)
      ->whereRaw('LOWER(username) = ?', [strtolower($searchTerm)])
      ->with('profile')
      ->first();

    if (!$foundUser || $this->isBlockedEitherWay((int) $user->id, (int) $foundUser->id)) {
      return response()->json(['message' => 'Không tìm thấy người dùng.'], 404);
    }

    // Check if there's already a conversation between these users
    $existingConversation = Conversation::whereHas('participants', function ($query) use ($user) {
      $query->where('user_id', $user->id);
    })->whereHas('participants', function ($query) use ($foundUser) {
      $query->where('user_id', $foundUser->id);
    })->where('type', 'private')->first();

    return response()->json([
      'user' => [
        'id' => $foundUser->id,
        'username' => $foundUser->username,
        'profile_name' => $foundUser->profile->profile_name ?? $foundUser->username,
        'avatar_url' => $foundUser->avatarUrl(),
        'is_ai' => (bool) $foundUser->is_ai,
      ],
      'existing_conversation_id' => $existingConversation?->id
    ]);
  }

  /**
   * Suggest users by partial username or display name match — used for pickers like
   * "create group" / "add participants", as opposed to mentionSuggestions() which only
   * searches within an existing conversation's participants.
   *
   * @param  \Illuminate\Http\Request  $request
   * @return \Illuminate\Http\JsonResponse
   */
  public function searchUserSuggestions(Request $request)
  {
    $request->validate([
      'q' => 'required|string|min:1|max:50',
      'exclude_conversation_id' => 'nullable|integer|exists:cyo_conversations,id',
    ]);

    $user = Auth::user();
    $query = $request->input('q');

    // Never suggest yourself, anyone already in the target conversation (if given),
    // or anyone with a mutual block against the current user.
    $excludeIds = array_merge([$user->id], UserBlocks::eitherWayIds((int) $user->id));

    if ($request->exclude_conversation_id) {
      $conversation = Conversation::find($request->exclude_conversation_id);
      if ($conversation) {
        $excludeIds = array_merge($excludeIds, $conversation->participants()->pluck('cyo_auth_accounts.id')->toArray());
      }
    }

    $users = AuthAccount::whereNotIn('id', array_unique($excludeIds))
      ->where('is_ai', false)
      ->where(function ($q) use ($query) {
        $q->whereRaw('LOWER(username) LIKE ?', ['%' . strtolower($query) . '%'])
          ->orWhereHas('profile', function ($q2) use ($query) {
            $q2->whereRaw('LOWER(profile_name) LIKE ?', ['%' . strtolower($query) . '%']);
          });
      })
      ->with('profile')
      ->limit(10)
      ->get()
      ->map(fn($u) => $this->formatParticipant($u))
      ->values();

    return response()->json(['suggestions' => $users]);
  }

  /**
   * Get messages from the public chat room.
   *
   * @param  \Illuminate\Http\Request  $request
   * @return \Illuminate\Http\JsonResponse
   */
  public function getPublicChatMessages(Request $request)
  {
    // Try to get authenticated user (optional) so we can flag their own reaction
    $currentUser = Auth::guard('sanctum')->user() ?? Auth::user();

    // Find the single app-wide public chat
    $conversation = Conversation::where('is_public', true)
      ->first();

    if (!$conversation) {
      return response()->json(['message' => 'Public chat not found'], 404);
    }

    $perPage = 50;
    $publicMessagesQuery = fn() => $currentUser
      ? $this->messagesWithoutBlockedSenders($conversation->messages(), (int) $currentUser->id)
      : $conversation->messages();
    $totalMessages = $publicMessagesQuery()
      ->where('conversation_id', $conversation->id)
      ->whereNull('deleted_at')
      ->count();
    $lastPage = max(1, ceil($totalMessages / $perPage));
    $page = (int) $request->get('page', 1);
    $page = max(1, min($page, $lastPage));  // Ensure page is within valid range

    // Standard pagination: page 1 = newest messages
    // Order by created_at DESC to get newest first
    $offset = ($page - 1) * $perPage;

    $rawPublicMessages = $publicMessagesQuery()
      ->where('conversation_id', $conversation->id)
      ->whereNull('deleted_at')
      ->with(['user.profile', 'reactions.user.profile', 'replyTo.user.profile'])
      ->orderBy('created_at', 'desc')  // Newest first
      ->skip($offset)
      ->take($perPage)
      ->get()
      ->reverse();  // Reverse to show oldest to newest within the page

    // Batch-resolve @mentions for all public messages in one query (no participant filter)
    $publicMentionUsernames = [];
    foreach ($rawPublicMessages as $msg) {
      if ($msg->content) {
        foreach (NotificationService::parseMentions($msg->content) as $un) {
          $publicMentionUsernames[] = $un;
        }
      }
    }
    $publicMentionUsernames = array_unique($publicMentionUsernames);
    $resolvedPublicUsers = [];
    if (in_array('all', $publicMentionUsernames)) {
      $resolvedPublicUsers['all'] = ['username' => 'all', 'user_id' => null];
    }
    $regularPublicMentions = array_filter($publicMentionUsernames, fn($u) => $u !== 'all');
    if (!empty($regularPublicMentions)) {
      foreach (AuthAccount::whereIn('username', $regularPublicMentions)->where('is_ai', false)->select('id', 'username')->get() as $u) {
        $resolvedPublicUsers[strtolower($u->username)] = ['username' => $u->username, 'user_id' => $u->id];
      }
    }

    $messages = $rawPublicMessages->map(function ($message) use ($currentUser, $resolvedPublicUsers) {
        $isGuest = $message->user_id === null;

        $msgMentions = [];
        if ($message->content) {
          foreach (NotificationService::parseMentions($message->content) as $un) {
            $key = strtolower($un);
            if (isset($resolvedPublicUsers[$key])) {
              $msgMentions[] = $resolvedPublicUsers[$key];
            }
          }
        }

        return [
          'id' => $message->id,
          'content' => $message->is_recalled ? null : $message->content,
          'type' => $message->type,
          'file_url' => ($message->is_recalled || !$message->file_url) ? null : $this->absoluteStorageUrl($message->file_url),
          'file_urls' => ($message->is_recalled || !$message->file_urls) ? null : array_map(fn($p) => $this->absoluteStorageUrl($p), $message->file_urls),
          'is_edited' => $message->is_edited,
          'is_recalled' => (bool) $message->is_recalled,
          'is_guest' => $isGuest,
          'sender' => $isGuest ? [
            'id' => null,
            'username' => $message->guest_name ?? 'Ẩn danh',
            'profile_name' => $message->guest_name ?? 'Ẩn danh',
            'avatar_url' => null,
            'is_ai' => false,
          ] : ($message->user ? [
            'id' => $message->user->id,
            'username' => $message->user->username ?? 'Ẩn danh',
            'profile_name' => ($message->user->profile->profile_name ?? null) ?? $message->user->username ?? 'Ẩn danh',
            'avatar_url' => $message->user->avatarUrl(),
            'profile_theme' => ProfileThemeService::forAuthor($message->user),
            'is_ai' => (bool) $message->user->is_ai,
          ] : [
            'id' => null,
            'username' => 'Ẩn danh',
            'profile_name' => 'Ẩn danh',
            'avatar_url' => null,
            'is_ai' => false,
          ]),
          'created_at' => $message->created_at ? $message->created_at->toISOString() : null,
          'created_at_human' => $message->created_at->diffForHumans(),
          'read_at' => $message->read_at?->toISOString(),
          'reply_to' => $this->formatReplyTo($message->replyTo),
          'reactions' => $this->formatReactions($message, $currentUser->id ?? 0),
          'mentions' => $msgMentions,
        ];
      });

    // Calculate pagination data
    // With DESC order: page 1 = newest, page N = older
    // next_page_url = older messages (page + 1)
    // prev_page_url = newer messages (page - 1)
    $hasMorePages = $page < $lastPage;
    $hasPrevPage = $page > 1;

    // Calculate from/to based on actual message count in this page
    $actualCount = $messages->count();
    $from = $actualCount > 0 ? $offset + 1 : 0;
    $to = $offset + $actualCount;

    $paginationData = [
      'current_page' => $page,
      'data' => $messages->values()->all(),
      'first_page_url' => url('/v1.0/chat/public/messages?page=1'),
      'from' => $from,
      'last_page' => $lastPage,
      'last_page_url' => url("/v1.0/chat/public/messages?page={$lastPage}"),
      'next_page_url' => $hasMorePages ? url('/v1.0/chat/public/messages?page=' . ($page + 1)) : null,
      'path' => url('/v1.0/chat/public/messages'),
      'per_page' => $perPage,
      'prev_page_url' => $hasPrevPage ? url('/v1.0/chat/public/messages?page=' . ($page - 1)) : null,
      'to' => $to,
      'total' => $totalMessages,
    ];

    return response()->json($paginationData);
  }

  /**
   * Send a message to the public chat room.
   *
   * @param  \Illuminate\Http\Request  $request
   * @return \Illuminate\Http\JsonResponse
   */
  public function sendPublicMessage(Request $request)
  {
    // Try to get authenticated user (optional)
    // Check both Sanctum guard and default guard
    $user = Auth::guard('sanctum')->user() ?? Auth::user();
    $isGuest = !$user;

    // Debug logging
    \Log::info('[PublicChat] sendPublicMessage auth check', [
      'has_bearer_token' => $request->bearerToken() !== null,
      'sanctum_user' => Auth::guard('sanctum')->user() ? Auth::guard('sanctum')->user()->id : null,
      'default_user' => Auth::user() ? Auth::user()->id : null,
      'final_user' => $user ? $user->id : null,
      'is_guest' => $isGuest,
    ]);

    $type = $request->input('type');

    if ($isGuest && ($request->hasFile('file') || $request->hasFile('files') || $type !== 'text')) {
      return response()->json(['message' => 'Bạn cần đăng nhập để gửi tệp hoặc media trong phòng chat công khai.'], 401);
    }

    $fileRules = ['nullable', 'file'];
    if ($type === 'video') {
      $fileRules[] = 'max:102400';  // 100MB max for video
      $fileRules[] = 'mimes:mp4,mov,avi,webm';
    } elseif ($type === 'image') {
      $fileRules[] = 'max:10240';  // 10MB max for image
      $fileRules[] = 'mimes:jpeg,png,jpg,gif,webp,heic,heif';
    } else {
      $fileRules[] = 'max:25600';  // 25MB max for other safe files
      $fileRules[] = 'mimes:pdf,doc,docx,xls,xlsx,ppt,pptx,txt,zip,rar,7z,mp3,wav,ogg,m4a,jpeg,png,jpg,gif,webp,mp4,mov,avi,webm';
    }

    // Multi-attachment support (image/video only): same per-file rules as the
    // single 'file' field, minus 'nullable' since array items are required-if-present.
    $filesItemRules = array_values(array_filter($fileRules, fn($r) => $r !== 'nullable'));

    // Validation rules - guest_name is only required for guests
    $rules = [
      'content' => 'required_without_all:file,files|string|max:5000',
      'file' => $fileRules,
      'files' => 'nullable|array|max:10',
      'files.*' => $filesItemRules,
      'type' => 'required|in:text,image,video,file',
      'reply_to_message_id' => 'nullable|integer|exists:cyo_conversation_messages,id',
    ];

    // Only require guest_name if user is not authenticated (no valid token)
    if ($isGuest) {
      // User is not authenticated, require guest_name
      $rules['guest_name'] = 'required|string|min:1|max:50';
    } else {
      // User is authenticated, guest_name is optional (should be null/not provided)
      $rules['guest_name'] = 'nullable|string|max:50';  // Ignore if provided
    }

    $request->validate($rules);

    // Find the single app-wide public chat
    $conversation = Conversation::where('is_public', true)
      ->first();

    if (!$conversation) {
      return response()->json(['message' => 'Public chat not found'], 404);
    }

    // Validate guest_name format if provided (for guests)
    if ($isGuest) {
      $guestName = trim($request->guest_name);
      if (empty($guestName) || strlen($guestName) < 1 || strlen($guestName) > 50) {
        return response()->json(['message' => 'Tên hiển thị phải từ 1-50 ký tự'], 422);
      }
    }

    // Validate that reply_to message belongs to this public conversation
    if ($request->reply_to_message_id) {
      $replyTarget = Message::find($request->reply_to_message_id);
      if (!$replyTarget || (int) $replyTarget->conversation_id !== (int) $conversation->id) {
        return response()->json(['message' => 'Tin nhắn được trả lời không tồn tại trong cuộc trò chuyện này.'], 422);
      }
      if ($replyTarget->is_recalled) {
        return response()->json(['message' => 'Không thể trả lời tin nhắn đã bị thu hồi.'], 422);
      }
    }

    $messageData = [
      'conversation_id' => $conversation->id,
      'user_id' => $user ? $user->id : null,
      'guest_name' => $isGuest ? $request->guest_name : null,
      'content' => $request->content,
      'type' => $request->type,
      'reply_to_message_id' => $request->reply_to_message_id,
    ];

    // Handle multiple attachments (image/video only). When 'files[]' is present, it takes
    // precedence over the legacy singular 'file' field.
    if ($request->hasFile('files') && in_array($request->type, ['image', 'video'], true)) {
      $fileUrls = [];

      foreach ($request->file('files') as $file) {
        if ($request->type === 'image' && \App\Services\HeicImageConverter::isHeic($file)) {
          $converted = \App\Services\HeicImageConverter::convertAndStore($file, 'chat_files');
          if ($converted === null) {
            return response()->json(['message' => 'Không thể xử lý ảnh HEIC này, vui lòng thử ảnh khác.'], 422);
          }
          $path = $converted['path'];
        } else {
          $path = $file->store('chat_files', 'public');
        }

        $fileUrls[] = $path;
      }

      $messageData['file_urls'] = $fileUrls;
      $messageData['file_url'] = $fileUrls[0] ?? null;
    } elseif ($request->hasFile('file')) {
      $file = $request->file('file');

      if ($request->type === 'image' && \App\Services\HeicImageConverter::isHeic($file)) {
        $converted = \App\Services\HeicImageConverter::convertAndStore($file, 'chat_files');
        if ($converted === null) {
          return response()->json(['message' => 'Không thể xử lý ảnh HEIC này, vui lòng thử ảnh khác.'], 422);
        }
        $path = $converted['path'];
      } else {
        $path = $file->store('chat_files', 'public');
      }

      $messageData['file_url'] = $path;
    }

    $message = Message::create($messageData);

    // Update conversation's updated_at timestamp
    $conversation->touch();

    // Add participant to conversation if user is authenticated
    if (!$isGuest && $user) {
      // Check if user is already a participant
      if (!$conversation->hasParticipant($user->id)) {
        // Add user as participant
        $conversation->participants()->attach($user->id);
      }
    }

    // Load relationships for the response
    if (!$isGuest && $message->user_id) {
      // Reload with relationships
      $message = Message::with('user.profile', 'replyTo.user.profile')->find($message->id);
      if (!$message->user) {
        \Log::warning('[PublicChat] sendPublicMessage: User not found after reload', [
          'message_id' => $message->id,
          'user_id' => $message->user_id,
        ]);
      }
    } else {
      // Guest: still load replyTo for the response
      $message->load('replyTo.user.profile');
    }

    // Prepare message data for broadcasting
    $messageData = [
      'id' => $message->id,
      'content' => $message->content,
      'type' => $message->type,
      'file_url' => $message->file_url ? $this->absoluteStorageUrl($message->file_url) : null,
      'file_urls' => $message->file_urls ? array_map(fn($p) => $this->absoluteStorageUrl($p), $message->file_urls) : null,
      'is_edited' => $message->is_edited,
      'is_guest' => $isGuest,
      'sender' => $isGuest ? [
        'id' => null,
        'username' => $message->guest_name ?? 'Ẩn danh',
        'profile_name' => $message->guest_name ?? 'Ẩn danh',
        'avatar_url' => null,
        'is_ai' => false,
      ] : ($message->user ? [
        'id' => $message->user->id,
        'username' => $message->user->username ?? 'Ẩn danh',
        'profile_name' => ($message->user->profile->profile_name ?? null) ?? $message->user->username ?? 'Ẩn danh',
        'avatar_url' => $message->user->avatarUrl(),
        'profile_theme' => ProfileThemeService::forAuthor($message->user),
        'is_ai' => (bool) $message->user->is_ai,
      ] : [
        'id' => null,
        'username' => 'Ẩn danh',
        'profile_name' => 'Ẩn danh',
        'avatar_url' => null,
        'is_ai' => false,
      ]),
      'created_at' => $message->created_at ? $message->created_at->toISOString() : null,
      'created_at_human' => $message->created_at->diffForHumans(),
      'read_at' => $message->read_at?->toISOString(),
      'reply_to' => $this->formatReplyTo($message->replyTo),
      'reactions' => $this->formatReactions($message, $user->id ?? 0),
    ];

    // Broadcast the message to other participants
    broadcast(new MessageSent($conversation->id, $messageData))->toOthers();

    // Send push notifications to other participants (only for authenticated users)
    if (!$isGuest && $user) {
      $this->sendChatPushNotifications($conversation, $messageData, $user->id);
    }

    // Notify the author of the original message if this is a reply (only authenticated users)
    if (!$isGuest && $user && $message->reply_to_message_id && $message->replyTo) {
      NotificationService::createMessageReplyNotification($message->replyTo, $message, $user->id);
    }

    // Handle @mentions in public message content (only authenticated users)
    $resolvedPublicMentions = [];
    if (!$isGuest && $user && $message->content) {
      // Public chat: any valid user can be mentioned (no participant restriction)
      $resolvedPublicMentions = NotificationService::resolveMentions($message->content);
      foreach ($resolvedPublicMentions as $m) {
        if ($m['user_id'] === null) {
          continue; // @all in public chat — skip individual notifications
        }
        NotificationService::createMentionedInMessageNotification($m['user_id'], $message, $user->id);
      }
    }

    $messageData['mentions'] = $resolvedPublicMentions;

    // This legacy public-chat endpoint bypasses the Conversation-based
    // sendMessage() entirely, so /ai, /summary, and /help need to be wired
    // in here too - maybeTriggerAi() already no-ops for guests (user_id is
    // null) via its own guard.
    $this->maybeTriggerAi($conversation, $message);

    return response()->json($messageData, 201);
  }

  /**
   * Get participants list for the public chat room.
   * Returns users from cyo_conversation_participants table and guests from messages.
   *
   * @return \Illuminate\Http\JsonResponse
   */
  public function getPublicChatParticipants()
  {
    // Find the single app-wide public chat
    $conversation = Conversation::where('is_public', true)
      ->first();

    if (!$conversation) {
      return response()->json(['participants' => [], 'total' => 0]);
    }

    // Get participants from cyo_conversation_participants table
    $now = Carbon::now();
    $users = $conversation
      ->participants()
      ->where('is_ai', false)
      ->notBlockedWithViewer()
      ->with('profile')
      ->get()
      ->map(function ($user) use ($now) {
        // Check if user is online (last_activity within 5 minutes)
        $isOnline = false;
        $lastActivityString = null;
        if ($user->last_activity) {
          // last_activity might be a string or Carbon instance
          $lastActivity = $user->last_activity instanceof Carbon
            ? $user->last_activity
            : Carbon::parse($user->last_activity);
          $isOnline = $lastActivity->diffInMinutes($now) <= 5;
          $lastActivityString = $lastActivity->toISOString();
        }

        return [
          'id' => $user->id,
          'username' => $user->username,
          'profile_name' => $user->profile->profile_name ?? $user->username,
          'avatar_url' => $user->avatarUrl(),
          'profile_theme' => ProfileThemeService::forAuthor($user),
          'is_guest' => false,
          'last_activity' => $lastActivityString,
          'is_online' => $isOnline,
        ];
      });

    // Get unique guest names from messages (guests are not stored in participants table)
    $guestNames = $conversation
      ->messages()
      ->where('conversation_id', $conversation->id)
      ->whereNotNull('guest_name')
      ->distinct()
      ->pluck('guest_name')
      ->unique();

    // Add guest users
    $guests = $guestNames->map(function ($guestName) {
      return [
        'id' => null,
        'username' => $guestName,
        'profile_name' => $guestName,
        'avatar_url' => null,
        'is_guest' => true,
      ];
    });

    // Combine and return
    $participants = $users->concat($guests)->values();

    return response()->json([
      'participants' => $participants,
      'total' => $participants->count(),
    ]);
  }
}
