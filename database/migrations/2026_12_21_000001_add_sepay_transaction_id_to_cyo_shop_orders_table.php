<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
  public function up(): void
  {
    Schema::table('cyo_shop_orders', function (Blueprint $table) {
      $table->string('sepay_transaction_id')->nullable()->unique()->after('payment_code');
    });
  }

  public function down(): void
  {
    Schema::table('cyo_shop_orders', function (Blueprint $table) {
      $table->dropUnique(['sepay_transaction_id']);
      $table->dropColumn('sepay_transaction_id');
    });
  }
};
