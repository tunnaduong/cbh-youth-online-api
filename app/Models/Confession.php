<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Anonymous confession submitted via /confession for review and manual
 * publishing to the CBH Youth Online Facebook page (#CBHCFS).
 *
 * Intentionally stores no user_id so submissions stay anonymous unless the
 * sender voluntarily fills in `author_alias`.
 *
 * @property int $id
 * @property int|null $cfs_number
 * @property string $category
 * @property string $content
 * @property array|null $image_urls
 * @property string|null $author_alias
 * @property bool $agreed_rules
 * @property string $status pending | approved | posted | rejected
 * @property string|null $admin_notes
 * @property string|null $facebook_post_url
 * @property int|null $reviewed_by
 * @property \Illuminate\Support\Carbon|null $reviewed_at
 * @property \Illuminate\Support\Carbon|null $posted_at
 * @property string $platform web | ios | android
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

  protected $fillable = [
    'cfs_number',
    'category',
    'content',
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
  ];

  protected $hidden = ['ip_hash'];

  protected $casts = [
    'cfs_number' => 'integer',
    'image_urls' => 'array',
    'agreed_rules' => 'boolean',
    'publish_attempts' => 'integer',
    'reviewed_at' => 'datetime',
    'scheduled_at' => 'datetime',
    'posted_at' => 'datetime',
  ];

  public function reviewer()
  {
    return $this->belongsTo(AuthAccount::class, 'reviewed_by');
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
