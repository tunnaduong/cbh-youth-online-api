<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * One user's list settings for one conversation (see the
 * create_cyo_conversation_user_settings migration).
 *
 * @property int $id
 * @property int $conversation_id
 * @property int $user_id
 * @property \Illuminate\Support\Carbon|null $pinned_at
 * @property \Illuminate\Support\Carbon|null $archived_at Archived until a message newer than this arrives.
 * @property \Illuminate\Support\Carbon|null $muted_until No chat push for this conversation until then.
 * @property bool $marked_unread "Mark as unread" - cleared when the user reads the conversation.
 * @property \Illuminate\Support\Carbon|null $cleared_at "Delete for me": history up to this moment is hidden.
 */
class ConversationUserSetting extends Model
{
    protected $table = 'cyo_conversation_user_settings';

    /** "Mute until I turn it back on" is stored as this far-future date. */
    public const MUTED_FOREVER = '2099-12-31 23:59:59';

    protected $fillable = [
        'conversation_id',
        'user_id',
        'pinned_at',
        'archived_at',
        'muted_until',
        'marked_unread',
        'cleared_at',
    ];

    protected $casts = [
        'pinned_at' => 'datetime',
        'archived_at' => 'datetime',
        'muted_until' => 'datetime',
        'marked_unread' => 'boolean',
        'cleared_at' => 'datetime',
    ];

    /**
     * Creates the table on first use when `php artisan migrate` has not been
     * run on the server yet, so the chat list never 500s on a missing table.
     */
    public static function ensureTable(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }

        if (! Cache::get('conversation_user_settings:table_ok')) {
            if (! Schema::hasTable('cyo_conversation_user_settings')) {
                Schema::create('cyo_conversation_user_settings', function (Blueprint $table) {
                    self::defineTable($table);
                });
            }
            Cache::forever('conversation_user_settings:table_ok', true);
        }

        $checked = true;
    }

    public static function defineTable(Blueprint $table): void
    {
        $table->id();
        $table->unsignedBigInteger('conversation_id');
        $table->unsignedBigInteger('user_id');
        $table->timestamp('pinned_at')->nullable();
        $table->timestamp('archived_at')->nullable();
        $table->timestamp('muted_until')->nullable();
        $table->boolean('marked_unread')->default(false);
        $table->timestamp('cleared_at')->nullable();
        $table->timestamps();

        $table->unique(['conversation_id', 'user_id']);
        $table->index('user_id');
    }

    public function isMuted(): bool
    {
        return $this->muted_until !== null && $this->muted_until->isFuture();
    }

    public function isMutedForever(): bool
    {
        return $this->muted_until !== null && $this->muted_until->year >= 2099;
    }

    /**
     * Archived only until a newer message arrives (Messenger behaviour: a new
     * message brings an archived chat back to the inbox).
     */
    public function isArchivedFor($latestMessageAt): bool
    {
        if ($this->archived_at === null) {
            return false;
        }

        return $latestMessageAt === null || $latestMessageAt->lte($this->archived_at);
    }

    /**
     * User ids (among $userIds) who muted the conversation right now.
     *
     * @param  array<int>  $userIds
     * @return array<int>
     */
    public static function mutedUserIds(int $conversationId, array $userIds): array
    {
        if (empty($userIds)) {
            return [];
        }
        static::ensureTable();

        return static::where('conversation_id', $conversationId)
            ->whereIn('user_id', $userIds)
            ->where('muted_until', '>', now())
            ->pluck('user_id')
            ->map(fn($id) => (int) $id)
            ->all();
    }
}
