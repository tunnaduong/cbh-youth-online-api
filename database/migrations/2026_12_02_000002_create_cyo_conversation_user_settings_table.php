<?php

use App\Models\ConversationUserSetting;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Per-user, per-conversation list settings (Messenger-style swipe / long-press
 * actions on the chat list): pin, archive, mute, mark as unread, and "delete
 * for me" (cleared_at hides the history before it). A separate table rather
 * than pivot columns so it also works for the public chat, where the viewer
 * is not necessarily a participant.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('cyo_conversation_user_settings')) {
            return; // already created on first use (ConversationUserSetting::ensureTable)
        }

        Schema::create('cyo_conversation_user_settings', function (Blueprint $table) {
            ConversationUserSetting::defineTable($table);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cyo_conversation_user_settings');
    }
};
