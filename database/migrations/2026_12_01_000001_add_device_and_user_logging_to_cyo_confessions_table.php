<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
  public function up(): void
  {
    Schema::table('cyo_confessions', function (Blueprint $table) {
      $table->foreignId('user_id')->nullable()->after('id')->constrained('cyo_auth_accounts')->nullOnDelete();
      $table->string('ip_address', 45)->nullable()->after('ip_hash')->index();
      $table->text('user_agent')->nullable()->after('ip_address');
      $table->string('device_info', 500)->nullable()->after('user_agent');
      $table->json('client_meta')->nullable()->after('device_info');
    });
  }

  public function down(): void
  {
    Schema::table('cyo_confessions', function (Blueprint $table) {
      $table->dropForeign(['user_id']);
      $table->dropIndex(['ip_address']);
      $table->dropColumn([
        'user_id',
        'ip_address',
        'user_agent',
        'device_info',
        'client_meta',
      ]);
    });
  }
};
