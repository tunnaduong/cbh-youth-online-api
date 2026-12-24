<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
  public function up(): void
  {
    Schema::table('cyo_topics', function (Blueprint $table) {
      if (!Schema::hasColumn('cyo_topics', 'is_ai_generated')) {
        $table->boolean('is_ai_generated')->default(false)->after('anonymous');
      }
    });
  }

  public function down(): void
  {
    Schema::table('cyo_topics', function (Blueprint $table) {
      if (Schema::hasColumn('cyo_topics', 'is_ai_generated')) {
        $table->dropColumn('is_ai_generated');
      }
    });
  }
};
