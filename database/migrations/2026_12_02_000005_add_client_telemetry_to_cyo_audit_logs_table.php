<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
  public function up(): void
  {
    Schema::table('cyo_audit_logs', function (Blueprint $table) {
      $table->string('ip_address', 45)->nullable()->after('status')->index();
      $table->string('platform', 20)->nullable()->after('ip_address')->index();
      $table->text('user_agent')->nullable()->after('platform');
      $table->string('device_info', 500)->nullable()->after('user_agent');
      $table->json('client_meta')->nullable()->after('device_info');
    });
  }

  public function down(): void
  {
    Schema::table('cyo_audit_logs', function (Blueprint $table) {
      $table->dropIndex(['ip_address']);
      $table->dropIndex(['platform']);
      $table->dropColumn([
        'ip_address',
        'platform',
        'user_agent',
        'device_info',
        'client_meta',
      ]);
    });
  }
};
