<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
  public function up(): void
  {
    Schema::table('cyo_feedback', function (Blueprint $table) {
      $table->text('user_agent')->nullable()->after('ip_address');
      $table->json('client_meta')->nullable()->after('user_agent');
    });
  }

  public function down(): void
  {
    Schema::table('cyo_feedback', function (Blueprint $table) {
      $table->dropColumn(['user_agent', 'client_meta']);
    });
  }
};
