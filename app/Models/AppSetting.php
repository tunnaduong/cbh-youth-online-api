<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

/**
 * Key-value persistent configuration stored in `cyo_app_settings`.
 *
 * @property int $id
 * @property string $key
 * @property array|null $value
 * @property int|null $updated_by
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class AppSetting extends Model
{
  protected $table = 'cyo_app_settings';

  private static bool $tableChecked = false;

  protected $fillable = [
    'key',
    'value',
    'updated_by',
  ];

  protected $casts = [
    'value' => 'array',
  ];

  public function updatedBy()
  {
    return $this->belongsTo(AuthAccount::class, 'updated_by');
  }

  /**
   * Ensure the settings table exists on first use when migrations haven't
   * been run on the server yet.
   */
  public static function ensureTable(): void
  {
    if (self::$tableChecked) {
      return;
    }

    if (!Cache::get('app_settings:table_ok')) {
      if (!Schema::hasTable('cyo_app_settings')) {
        Schema::create('cyo_app_settings', function (Blueprint $table) {
          self::defineTable($table);
        });
      }
      Cache::forever('app_settings:table_ok', true);
    }

    self::$tableChecked = true;
  }

  public static function resetTableCheck(): void
  {
    self::$tableChecked = false;
    Cache::forget('app_settings:table_ok');
  }

  public static function defineTable(Blueprint $table): void
  {
    $table->id();
    $table->string('key', 120)->unique();
    $table->json('value')->nullable();
    $table->unsignedBigInteger('updated_by')->nullable();
    $table->timestamps();
  }
}
