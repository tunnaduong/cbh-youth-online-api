<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
  public function up(): void
  {
    Schema::table('cyo_confessions', function (Blueprint $table) {
      $table->timestamp('scheduled_at')->nullable()->after('reviewed_at')->index();
      $table->string('facebook_post_id', 120)->nullable()->after('facebook_post_url');
      $table->text('publish_error')->nullable()->after('facebook_post_id');
      $table->unsignedSmallInteger('publish_attempts')->default(0)->after('publish_error');
    });
  }

  public function down(): void
  {
    Schema::table('cyo_confessions', function (Blueprint $table) {
      $table->dropIndex(['scheduled_at']);
      $table->dropColumn([
        'scheduled_at',
        'facebook_post_id',
        'publish_error',
        'publish_attempts',
      ]);
    });
  }
};
