<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * Represents a chat conversation.
 *
 * @property int $id
 * @property string $type Can be 'private' or 'group'.
 * @property string|null $name The name of the conversation, used for group chats.
 * @property int|null $created_by The user who created the group (null for private/legacy conversations).
 * @property bool $is_public True only for the single, app-wide public chat ("Tán gẫu linh tinh").
 * @property bool $is_shop_support True for a customer's shared support thread with every shop admin (see ShopController::contactShop()).
 * @property string|null $avatar_url Group avatar storage path (groups only).
 * @property string|null $invite_token Active invite-link token for this group, if any.
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\Message[] $messages
 * @property-read \App\Models\Message|null $latestMessage
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\AuthAccount[] $participants
 * @property-read \App\Models\AuthAccount|null $creator
 */
class Conversation extends Model
{
    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'cyo_conversations';

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'type',
        'name',
        'created_by',
        'is_public',
        'is_shop_support',
        'shop_ai_enabled',
        'avatar_url',
        'invite_token',
        'background_content_id',
        'perm_change_name',
        'perm_change_avatar',
        'perm_change_background',
        'perm_remove_members',
        'perm_share_invite_link',
        'perm_invite_members',
    ];

    /**
     * Group-management permission keys and their allowed setting values.
     * 'owner' = owner only, 'deputy' = owner + deputy, 'member' = everyone.
     * perm_share_invite_link additionally allows 'none' (link sharing disabled).
     * perm_remove_members never allows 'member'.
     *
     * @var array<string, array<int, string>>
     */
    public const PERMISSION_KEYS = [
        'perm_change_name' => ['owner', 'deputy', 'member'],
        'perm_change_avatar' => ['owner', 'deputy', 'member'],
        'perm_change_background' => ['owner', 'deputy', 'member'],
        'perm_remove_members' => ['owner', 'deputy'],
        'perm_share_invite_link' => ['owner', 'deputy', 'member', 'none'],
        'perm_invite_members' => ['owner', 'deputy', 'member'],
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'is_public' => 'boolean',
        'is_shop_support' => 'boolean',
        'shop_ai_enabled' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Get all messages in the conversation.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /**
     * Get the latest message in the conversation.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasOne
     */
    public function latestMessage()
    {
        return $this->hasOne(Message::class)->latest();
    }

    /**
     * The user who created this conversation (groups only).
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function creator()
    {
        return $this->belongsTo(AuthAccount::class, 'created_by');
    }

    /**
     * The currently-selected chat background image, if any.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
     */
    public function backgroundContent()
    {
        return $this->belongsTo(UserContent::class, 'background_content_id');
    }

    /**
     * Every background image this conversation has used, most recently used first.
     *
     * @return \Illuminate\Database\Eloquent\Relations\HasMany
     */
    public function backgroundHistory(): HasMany
    {
        return $this->hasMany(ConversationBackgroundHistory::class, 'conversation_id')
            ->with('content')
            ->orderByDesc('used_at');
    }

    /**
     * The participants that belong to the conversation.
     *
     * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
     */
    public function participants(): BelongsToMany
    {
        return $this->belongsToMany(AuthAccount::class, 'cyo_conversation_participants', 'conversation_id', 'user_id')
            ->withPivot('last_read_at', 'role')
            ->withTimestamps();
    }

    /**
     * Check if a user is a participant in the conversation.
     *
     * @param  int  $userId
     * @return bool
     */
    public function hasParticipant($userId): bool
    {
        return $this->participants()->where('user_id', $userId)->exists();
    }

    /**
     * True when this is a private 1-on-1 conversation between a human and
     * the Yoyo AI account - the one place a plain message with no /ai and no
     * reply-to-AI still gets an AI reply automatically (see
     * ChatController::maybeTriggerAi()), and where GenerateAiChatReply pulls
     * in recent chat history as context even without an explicit /summary,
     * since the whole conversation is with the AI anyway.
     */
    public function isPrivateAiConversation(): bool
    {
        return $this->type === 'private' && $this->participants()->where('is_ai', true)->exists();
    }

    /**
     * Check if a user is the owner of this group conversation.
     *
     * @param  int  $userId
     * @return bool
     */
    public function isOwner($userId): bool
    {
        $participant = $this->participants()->where('user_id', $userId)->first();

        return $participant && $participant->pivot->role === 'owner';
    }

    /**
     * Check if a user is a deputy (phó nhóm) of this group conversation.
     *
     * @param  int  $userId
     * @return bool
     */
    public function isDeputy($userId): bool
    {
        $participant = $this->participants()->where('user_id', $userId)->first();

        return $participant && $participant->pivot->role === 'deputy';
    }

    /**
     * Check if a user can manage this group (owner or deputy) — i.e. kick members,
     * assign/unassign deputies. Renaming/changing the avatar/adding members is open
     * to every participant, so those don't use this check.
     *
     * @param  int  $userId
     * @return bool
     */
    public function isManager($userId): bool
    {
        return $this->isOwner($userId) || $this->isDeputy($userId);
    }

    /**
     * Check whether a user is allowed to perform a permission-gated group action
     * (renaming, changing avatar/background, removing members, sharing the invite
     * link, inviting members). Not applicable to private chats or the public chat —
     * callers should only invoke this for real groups.
     *
     * @param  int  $userId
     * @param  string  $permissionKey  One of the keys in self::PERMISSION_KEYS
     * @return bool
     */
    public function canPerform($userId, string $permissionKey): bool
    {
        $setting = $this->{$permissionKey} ?? 'member';

        if ($setting === 'none') {
            return false;
        }

        if ($setting === 'member') {
            return true;
        }

        if ($setting === 'deputy') {
            return $this->isManager($userId);
        }

        // 'owner'
        return $this->isOwner($userId);
    }

    /**
     * A user may access this conversation without being a participant only if it's the
     * single app-wide public chat — everyone can read/post there.
     *
     * @param  int  $userId
     * @return bool
     */
    public function isAccessibleBy($userId): bool
    {
        return $this->is_public || $this->hasParticipant($userId);
    }

    /**
     * Get the number of unread messages for a user.
     *
     * @param  int  $userId
     * @return int
     */
    public function unreadMessagesCount($userId, $since = null): int
    {
        $participant = $this->participants()
            ->where('user_id', $userId)
            ->first();

        if (!$participant) {
            return 0;
        }

        $lastRead = $participant->pivot->last_read_at;
        // "Deleted for me" (ConversationUserSetting::cleared_at): nothing
        // before it counts as unread either.
        if ($since && (!$lastRead || \Illuminate\Support\Carbon::parse($since)->gt(\Illuminate\Support\Carbon::parse($lastRead)))) {
            $lastRead = $since;
        }

        return $this->messages()
            // "!= $userId" alone evaluates to NULL (not true) in SQL for a
            // guest-authored message (user_id IS NULL, e.g. an unauthenticated
            // visitor in the public chat) or a system message, silently
            // excluding those from the count even though they're genuinely
            // unread content from someone else.
            ->where(function ($query) use ($userId) {
                $query->whereNull('user_id')->orWhere('user_id', '!=', $userId);
            })
            ->when($lastRead, function ($query) use ($lastRead) {
                return $query->where('created_at', '>', $lastRead);
            })
            ->count();
    }
}
