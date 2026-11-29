<?php

use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
  /**
   * Run the migrations.
   */
  public function up(): void
  {
    Schema::table('cyo_online_record', function (Blueprint $table) {
      $table->unsignedBigInteger('total_visits')->default(0)->after('recorded_at');
      $table->unsignedInteger('today_visits')->default(0)->after('total_visits');
      $table->date('today_date')->nullable()->after('today_visits');
    });

    // Seed total_visits from the current cyo_online_users AUTO_INCREMENT / MAX(id)
    $maxId = (int) (DB::table('cyo_online_users')->max('id') ?? 0);
    $autoIncTotal = 0;

    try {
      if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
        $tableName = DB::getTablePrefix() . 'cyo_online_users';
        $row = DB::selectOne(
          'SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
          [$tableName]
        );
        if ($row && isset($row->AUTO_INCREMENT) && (int) $row->AUTO_INCREMENT > 1) {
          $autoIncTotal = (int) $row->AUTO_INCREMENT - 1;
        }
      }
    } catch (\Throwable $e) {
      // Ignore on drivers or environments without information_schema access
    }

    $initialTotal = max($maxId, $autoIncTotal);
    $today = Carbon::today();
    $initialToday = (int) DB::table('cyo_online_users')
      ->where('last_activity', '>=', $today)
      ->count();

    $existing = DB::table('cyo_online_record')->orderBy('id')->first();

    if ($existing) {
      DB::table('cyo_online_record')
        ->where('id', $existing->id)
        ->update([
          'total_visits' => $initialTotal,
          'today_visits' => $initialToday,
          'today_date' => $today->toDateString(),
        ]);
    } else {
      DB::table('cyo_online_record')->insert([
        'id' => 1,
        'max_online' => $initialToday,
        'recorded_at' => Carbon::now(),
        'total_visits' => $initialTotal,
        'today_visits' => $initialToday,
        'today_date' => $today->toDateString(),
      ]);
    }
  }

  /**
   * Reverse the migrations.
   */
  public function down(): void
  {
    Schema::table('cyo_online_record', function (Blueprint $table) {
      $table->dropColumn(['total_visits', 'today_visits', 'today_date']);
    });
  }
};
