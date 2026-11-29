<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
  public function up(): void
  {
    Schema::create('cyo_confessions', function (Blueprint $table) {
      $table->id();
      $table->unsignedInteger('cfs_number')->nullable()->unique();
      $table->string('category', 32)->default('confession')->index();
      $table->text('content');
      $table->json('image_urls')->nullable();
      $table->string('author_alias', 120)->nullable();
      $table->boolean('agreed_rules')->default(true);
      $table->string('status', 24)->default('pending')->index();
      $table->text('admin_notes')->nullable();
      $table->string('facebook_post_url', 500)->nullable();
      $table->unsignedBigInteger('reviewed_by')->nullable()->index();
      $table->timestamp('reviewed_at')->nullable();
      $table->timestamp('posted_at')->nullable();
      $table->string('platform', 20)->default('web');
      $table->string('ip_hash', 64)->nullable()->index();
      $table->timestamps();
    });
  }

  public function down(): void
  {
    Schema::dropIfExists('cyo_confessions');
  }
};
