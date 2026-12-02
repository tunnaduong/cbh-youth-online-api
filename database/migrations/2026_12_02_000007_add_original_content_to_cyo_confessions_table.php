<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
  public function up(): void
  {
    Schema::table('cyo_confessions', function (Blueprint $table) {
      $table->text('original_content')->nullable()->after('content');
    });

    DB::table('cyo_confessions')
      ->whereNull('original_content')
      ->update(['original_content' => DB::raw('content')]);
  }

  public function down(): void
  {
    Schema::table('cyo_confessions', function (Blueprint $table) {
      $table->dropColumn('original_content');
    });
  }
};
