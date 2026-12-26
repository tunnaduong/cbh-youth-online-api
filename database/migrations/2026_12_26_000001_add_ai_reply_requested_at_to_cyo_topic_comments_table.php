<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
  public function up(): void
  {
    Schema::table('cyo_topic_comments', function (Blueprint $table) {
      if (!Schema::hasColumn('cyo_topic_comments', 'ai_reply_requested_at')) {
        $table->timestamp('ai_reply_requested_at')->nullable()->after('moderation_status');
      }
    });
  }

  public function down(): void
  {
    Schema::table('cyo_topic_comments', function (Blueprint $table) {
      if (Schema::hasColumn('cyo_topic_comments', 'ai_reply_requested_at')) {
        $table->dropColumn('ai_reply_requested_at');
      }
    });
  }
};
