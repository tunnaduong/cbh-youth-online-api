<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Confession submitted via /confession for review and publishing to the
 * CBH Youth Online Facebook page (#CBHCFS).
 *
 * Public submissions require no login; if the sender is authenticated or sends
 * client metadata, the user_id, IP, user agent and device details are logged for
 * moderation and abuse investigation in /admin/confessions.
 *
 * @property int $id
 * @property int|null $user_id
 * @property int|null $cfs_number
 * @property string $category
 * @property string $content
 * @property string|null $original_content
 * @property array|null $image_urls
 * @property string|null $author_alias
 * @property bool $agreed_rules
 * @property string $status pending | approved | scheduled | posted | rejected
 * @property string|null $admin_notes
 * @property string|null $facebook_post_url
 * @property int|null $reviewed_by
 * @property \Illuminate\Support\Carbon|null $reviewed_at
 * @property \Illuminate\Support\Carbon|null $posted_at
 * @property string $platform web | ios | android
 * @property string|null $ip_address
 * @property string|null $user_agent
 * @property string|null $device_info
 * @property array|null $client_meta
 */
class Confession extends Model
{
  protected $table = 'cyo_confessions';

  public const CATEGORIES = [
    'confession',
    'crush',
    'study',
    'question',
    'memory',
    'other',
  ];

  public const STATUSES = [
    'pending',
    'approved',
    'scheduled',
    'posted',
    'rejected',
  ];

  public const PLATFORMS = ['web', 'ios', 'android'];

  private static ?bool $originalContentColumnAvailable = null;

  protected $fillable = [
    'user_id',
    'cfs_number',
    'category',
    'content',
    'original_content',
    'image_urls',
    'author_alias',
    'agreed_rules',
    'status',
    'admin_notes',
    'facebook_post_url',
    'facebook_post_id',
    'publish_error',
    'publish_attempts',
    'reviewed_by',
    'reviewed_at',
    'scheduled_at',
    'posted_at',
    'platform',
    'ip_hash',
    'ip_address',
    'user_agent',
    'device_info',
    'client_meta',
  ];

  protected $hidden = ['ip_hash'];

  protected $casts = [
    'user_id' => 'integer',
    'cfs_number' => 'integer',
    'image_urls' => 'array',
    'agreed_rules' => 'boolean',
    'publish_attempts' => 'integer',
    'reviewed_at' => 'datetime',
    'scheduled_at' => 'datetime',
    'posted_at' => 'datetime',
    'client_meta' => 'array',
  ];

  public function user()
  {
    return $this->belongsTo(AuthAccount::class, 'user_id');
  }

  public function reviewer()
  {
    return $this->belongsTo(AuthAccount::class, 'reviewed_by');
  }

  public static function hasOriginalContentColumn(): bool
  {
    if (self::$originalContentColumnAvailable === true) {
      return true;
    }

    try {
      if (Schema::hasColumn('cyo_confessions', 'original_content')) {
        self::$originalContentColumnAvailable = true;
        return true;
      }
    } catch (\Throwable $e) {
      // Pre-migration or unavailable DB connection: skip original_content writes/queries.
    }

    return false;
  }

  /**
   * Compute the next sequential #CBHCFS number inside an active transaction.
   */
  public static function nextCfsNumber(): int
  {
    $max = (int) DB::table('cyo_confessions')->lockForUpdate()->max('cfs_number');
    return $max + 1;
  }
}
