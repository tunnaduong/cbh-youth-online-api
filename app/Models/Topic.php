<?php

namespace App\Models;

use Illuminate\Support\Facades\Log;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Str;
use App\Services\PointsService;
use App\Services\ImageVariantService;

/**
 * Represents a topic or post in the forum.
 *
 * @property int $id
 * @property int|null $subforum_id
 * @property int $user_id
 * @property string $title
 * @property string $description The raw markdown content.
 * @property string|null $content_html The rendered HTML content.
 * @property bool $pinned
 * @property string|null $cdn_image_id Comma-separated string of UserContent IDs.
 * @property string|null $cdn_video_id Comma-separated string of UserContent IDs (videos).
 * @property bool $hidden
 * @property bool $anonymous
 * @property string $privacy
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\AuthAccount $user
 * @property-read \App\Models\AuthAccount $author
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\TopicView[] $views
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\TopicVote[] $votes
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\TopicComment[] $comments
 * @property-read \App\Models\ForumSubforum|null $subforum
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\AuthAccount[] $savedTopics
 * @property-read \App\Models\UserContent|null $cdnUserContent
 * @property-read array $image_urls
 * @property-read string|null $content
 * @property-read string $comments_count
 * @property-read string|null $created_at_human
 * @property-read array $votes_formatted
 */
class Topic extends Model
{
  use HasFactory;

  /**
   * The table associated with the model.
   *
   * @var string
   */
  protected $table = 'cyo_topics';

  /**
   * Indicates if the IDs are auto-incrementing.
   *
   * @var bool
   */
  public $incrementing = true;

  /**
   * The "type" of the primary key ID.
   *
   * @var string
   */
  protected $keyType = 'int';

  /**
   * The attributes that are mass assignable.
   *
   * @var array<int, string>
   */
  protected $fillable = [
    'subforum_id',
    'user_id',
    'title',
    'description',
    'content_html',
    'pinned',
    'cdn_image_id',
    'cdn_document_id',
    'hidden',
    'hidden_from_latest',
    'anonymous',
    'is_ai_generated',
    'privacy',
    'is_muted',
    'cdn_video_id',
    'moderation_status',
    'cover_image',
  ];

  /**
   * The attributes that should be cast.
   *
   * @var array<string, string>
   */
  protected $casts = [
    'is_muted' => 'boolean',
    'is_ai_generated' => 'boolean',
    'edited_at' => 'datetime',
  ];

  /**
   * The accessors to append to the model's array form.
   *
   * @var array<int, string>
   */
  protected $appends = ['content', 'document_urls', 'video_urls', 'is_edited'];

  /**
   * Get the user that owns the topic.
   *
   * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
   */
  public function user()
  {
    return $this->belongsTo(AuthAccount::class, 'user_id');
  }

  /**
   * Get the author of the topic (alias for user).
   *
   * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
   */
  public function author()
  {
    return $this->belongsTo(AuthAccount::class, 'user_id'); // Adjust 'user_id' if necessary
  }

  /**
   * Get the views for the topic.
   *
   * @return \Illuminate\Database\Eloquent\Relations\HasMany
   */
  public function views()
  {
    return $this->hasMany(TopicView::class, 'topic_id'); // Adjust 'topic_id' if necessary
  }

  /**
   * Get the votes for the topic.
   *
   * @return \Illuminate\Database\Eloquent\Relations\HasMany
   */
  public function votes()
  {
    return $this->hasMany(TopicVote::class, 'topic_id');
  }

  /**
   * Get the comments for the topic.
   *
   * @return \Illuminate\Database\Eloquent\Relations\HasMany
   */
  public function comments()
  {
    return $this->hasMany(TopicComment::class, 'topic_id'); // Adjust 'topic_id' if necessary
  }

  /**
   * Whether the post carries media (image, document or video). The cdn_*
   * columns hold comma-separated CDN ids and are empty/null when unused.
   *
   * @return bool
   */
  public function hasAttachments(): bool
  {
    foreach (['cdn_image_id', 'cdn_document_id', 'cdn_video_id'] as $column) {
      if (trim((string) $this->{$column}) !== '') {
        return true;
      }
    }

    return false;
  }

  /**
   * Check if the topic is pinned.
   *
   * @return bool
   */
  public function isPinned()
  {
    return $this->pinned;
  }

  /**
   * Get the subforum that the topic belongs to.
   *
   * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
   */
  public function subforum()
  {
    return $this->belongsTo(ForumSubforum::class, 'subforum_id');
  }

  /**
   * Get the hashtags attached to the topic.
   *
   * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
   */
  public function hashtags()
  {
    return $this->belongsToMany(Hashtag::class, 'cyo_topic_hashtags', 'topic_id', 'hashtag_id')->withTimestamps();
  }

  /**
   * Check if the topic is saved by a specific user.
   *
   * @param  int  $userId
   * @return bool
   */
  public function isSavedByUser($userId)
  {
    return $this->savedTopics()->where('user_id', $userId)->exists();
  }

  /**
   * The users that have saved the topic.
   *
   * @return \Illuminate\Database\Eloquent\Relations\BelongsToMany
   */
  public function savedTopics()
  {
    // Adjust the relationship to match your database structure
    return $this->belongsToMany(AuthAccount::class, 'cyo_user_saved_topics', 'topic_id', 'user_id');
    // Make sure to specify the local key and foreign key if they differ from default naming conventions
  }

  /**
   * Get the user content (images) associated with the topic.
   *
   * @return \Illuminate\Database\Eloquent\Relations\HasOne
   */
  public function cdnUserContent()
  {
    if (empty($this->cdn_image_id)) {
      return $this->hasOne(UserContent::class, 'id', 'cdn_image_id');
    }

    $imageIds = array_filter(explode(',', $this->cdn_image_id));
    return $this->hasOne(UserContent::class, 'id', 'cdn_image_id')
      ->whereIn('id', $imageIds);
  }

  /**
   * Helper method to get an ordered collection of image models.
   *
   * @return \Illuminate\Database\Eloquent\Collection
   */
  public function getImageUrls()
  {
    if (empty($this->cdn_image_id)) {
      return collect([]);
    }

    $imageIds = array_values(array_filter(
      array_map('trim', explode(',', (string) $this->cdn_image_id)),
      fn($id) => ctype_digit($id) && (int) $id > 0
    ));
    if (empty($imageIds)) {
      return collect([]);
    }

    $disk = Storage::disk('public');

    return UserContent::whereIn('id', $imageIds)
      ->orderByRaw("CASE id " . implode(' ', array_map(function ($id, $index) {
        return "WHEN {$id} THEN {$index}";
      }, $imageIds, array_keys($imageIds))) . " END")
      ->get()
      ->filter(fn($content) => !empty($content->file_path) && $disk->exists($content->file_path))
      ->values();
  }

  /**
   * Get the image URLs for the topic.
   *
   * @return array
   */
  public function getImageUrlsAttribute()
  {
    return $this->getImageUrls()->map(function ($content) {
      return ImageVariantService::urlForPath($content->file_path);
    })->all();
  }

  /**
   * Generated cover picture (first video frame / the text as a page), for
   * posts with no photo. Null when there is none.
   */
  public function getCoverUrlAttribute(): ?string
  {
    return $this->cover_image
      ? ImageVariantService::urlForPath($this->cover_image)
      : null;
  }

  /**
   * Helper method to get an ordered collection of document models.
   *
   * @return \Illuminate\Database\Eloquent\Collection
   */
  public function getDocuments()
  {
    if (empty($this->cdn_document_id)) {
      return collect([]);
    }

    $documentIds = array_filter(explode(',', $this->cdn_document_id));
    return UserContent::whereIn('id', $documentIds)
      ->orderByRaw("CASE id " . implode(' ', array_map(function ($id, $index) {
        return "WHEN {$id} THEN {$index}";
      }, $documentIds, array_keys($documentIds))) . " END")
      ->get();
  }

  /**
   * Get the document URLs for the topic.
   *
   * @return array
   */
  public function getDocumentUrlsAttribute()
  {
    return $this->getDocuments()->map(function ($content) {
      return config('app.url') . Storage::url($content->file_path);
    })->all();
  }

  /**
   * Helper method to get an ordered collection of video models.
   *
   * @return \Illuminate\Database\Eloquent\Collection
   */
  public function getVideos()
  {
    if (empty($this->cdn_video_id)) {
      return collect([]);
    }

    $videoIds = array_values(array_filter(
      array_map('trim', explode(',', (string) $this->cdn_video_id)),
      fn($id) => ctype_digit($id) && (int) $id > 0
    ));
    if (empty($videoIds)) {
      return collect([]);
    }

    return UserContent::whereIn('id', $videoIds)
      ->orderByRaw("CASE id " . implode(' ', array_map(function ($id, $index) {
        return "WHEN {$id} THEN {$index}";
      }, $videoIds, array_keys($videoIds))) . " END")
      ->get();
  }

  /**
   * Get the video URLs for the topic.
   *
   * @return array
   */
  public function getVideoUrlsAttribute()
  {
    return $this->getVideos()->map(function ($content) {
      return config('app.url') . Storage::url($content->file_path);
    })->all();
  }

  /**
   * Get the HTML content of the topic.
   *
   * @return string|null
   */
  public function getContentAttribute()
  {
    return $this->content_html;
  }

  /**
   * Check if the topic has been edited.
   *
   * @return bool
   */
  public function getIsEditedAttribute()
  {
    return !is_null($this->edited_at);
  }

  /**
   * Get the formatted comment count.
   *
   * @param  int  $value
   * @return string
   */
  public function getCommentsCountAttribute($value)
  {
    return $this->roundToNearestFive($value) . "+";
  }

  /**
   * Get the created_at timestamp in a human-readable format.
   *
   * @param  mixed  $value
   * @return string|null
   */
  public function getCreatedAtHumanAttribute($value)
  {
    return $this->created_at
      ? $this->created_at->diffForHumans()
      : null;
  }

  /**
   * Round a number down to the nearest multiple of five for display.
   *
   * @param  int  $count
   * @return string
   */
  private function roundToNearestFive($count)
  {
    if ($count <= 5) {
      // If <= 5, pad with a leading zero
      return str_pad($count, 2, '0', STR_PAD_LEFT);
    } else {
      // Round down to the nearest multiple of 5 and pad to 2 digits
      return str_pad(floor($count / 5) * 5, 2, '0', STR_PAD_LEFT);
    }
  }

  /**
   * Get the URL slug for the topic.
   *
   * @return string
   */
  public function getSlug()
  {
    $slug = Str::slug($this->title, '-', 'vi');
    return empty($slug) ? 'untitled' : $slug;
  }

  /**
   * Get the full URL for the topic.
   *
   * @return string
   */
  public function getUrl()
  {
    $username = $this->user?->username ?? 'unknown';
    return "/{$username}/posts/{$this->id}-" . $this->getSlug();
  }

  /**
   * Drop topics authored by anyone the current viewer has blocked or who has
   * blocked the viewer. No-op for guests.
   *
   * @param  \Illuminate\Database\Eloquent\Builder  $query
   * @return \Illuminate\Database\Eloquent\Builder
   */
  public function scopeNotFromBlockedUsers($query)
  {
    $ids = \App\Support\UserBlocks::eitherWayIdsForViewer();

    return empty($ids) ? $query : $query->whereNotIn('user_id', $ids);
  }

  /**
   * Scope a query to only include topics visible to the current user.
   *
   * @param  \Illuminate\Database\Eloquent\Builder  $query
   * @return \Illuminate\Database\Eloquent\Builder
   */
  public function scopeVisibleToCurrentUser($query)
  {
    if (auth()->check()) {
      $userId = auth()->id();
      $followingIds = \App\Models\Follower::where('follower_id', $userId)
        ->pluck('followed_id')
        ->toArray();

      return $query->where(function ($q) use ($userId, $followingIds) {
        $q->where('privacy', 'public')
          // User's own posts (of any privacy)
          ->orWhere('user_id', $userId)
          // Followers-only posts from followed users
          ->orWhere(function ($subQ) use ($followingIds) {
            $subQ->where('privacy', 'followers')
              ->whereIn('user_id', $followingIds);
          });
      });
    }

    // For guests, only public posts
    return $query->where('privacy', 'public');
  }

  /**
   * Scope a query to only include public topics.
   *
   * @param  \Illuminate\Database\Eloquent\Builder  $query
   * @return \Illuminate\Database\Eloquent\Builder
   */
  public function scopePublicOnly($query)
  {
    return $query->where('privacy', 'public');
  }

  /**
   * Scope a query to only include private topics.
   *
   * @param  \Illuminate\Database\Eloquent\Builder  $query
   * @return \Illuminate\Database\Eloquent\Builder
   */
  public function scopePrivateOnly($query)
  {
    return $query->where('privacy', 'private');
  }

  /**
   * Scope a query to only include followers-only topics.
   *
   * @param  \Illuminate\Database\Eloquent\Builder  $query
   * @return \Illuminate\Database\Eloquent\Builder
   */
  public function scopeFollowersOnly($query)
  {
    return $query->where('privacy', 'followers');
  }

  /**
   * ID của subforum Tin tức Đoàn (config/forum.php).
   *
   * @return int
   */
  public static function newsSubforumId()
  {
    return (int) config('forum.news_subforum_id');
  }

  /**
   * Scope a query to exclude topics in the "Tin tức Đoàn" subforum.
   *
   * Phải xét NULL riêng vì bài đăng ở Bảng tin không thuộc subforum nào,
   * mà NULL != <id> trong SQL cho ra NULL (không phải TRUE) nên sẽ bị
   * WHERE loại bỏ.
   *
   * @param  \Illuminate\Database\Eloquent\Builder  $query
   * @return \Illuminate\Database\Eloquent\Builder
   */
  public function scopeExcludingNewsSubforum($query)
  {
    return $query->where(function ($q) {
      $q->whereNull('subforum_id')
        ->orWhere('subforum_id', '!=', static::newsSubforumId());
    });
  }

  /**
   * Scope a query to posts for the home page lists: leaves out the youth union
   * account (forum.school_account) and teachers, whose posts belong in their
   * own places ("Tin tức Đoàn"). Admin posts are still included.
   *
   * @param  \Illuminate\Database\Eloquent\Builder  $query
   * @return \Illuminate\Database\Eloquent\Builder
   */
  public function scopeFromMembers($query)
  {
    $schoolAccount = config('forum.school_account') ?: 'DoanTruongCBH';

    return $query->whereNotIn(
      $query->qualifyColumn('user_id'),
      AuthAccount::query()
        ->select('id')
        ->where(function ($q) use ($schoolAccount) {
          $q->where('role', 'teacher')
            ->orWhere('username', $schoolAccount);
        })
    );
  }

  /**
   * Scope a query to only include topics in the "Tin tức Đoàn" subforum.
   *
   * @param  \Illuminate\Database\Eloquent\Builder  $query
   * @return \Illuminate\Database\Eloquent\Builder
   */
  public function scopeInNewsSubforum($query)
  {
    return $query->where('subforum_id', static::newsSubforumId());
  }

  /**
   * The "booted" method of the model.
   *
   * @return void
   */
  protected static function boot()
  {
    parent::boot();

    static::creating(function ($topic) {
      if (empty($topic->id)) {
        $topic->id = static::generateRandomizedId();
      }
    });

    // Stamp edited_at only when the author actually changes editable
    // content, not on moderation/admin updates (moderation_status, hidden,
    // pinned) which also touch the row via update() or save().
    static::updating(function ($topic) {
      $editableFields = [
        'title',
        'description',
        'content_html',
        'subforum_id',
        'cdn_image_id',
        'cdn_document_id',
        'cdn_video_id',
        'privacy',
        'anonymous',
      ];

      if ($topic->isDirty($editableFields)) {
        $topic->edited_at = now();
      }
    });

    // Cover picture for posts without a photo (first video frame or the text
    // drawn as a page). Built in the queue; see TopicCoverService.
    static::saved(function ($topic) {
      if (
        $topic->wasRecentlyCreated
        || $topic->wasChanged(['title', 'description', 'cdn_image_id', 'cdn_video_id'])
      ) {
        \App\Jobs\GenerateTopicCover::dispatch($topic->id)->afterCommit();
      }
    });

    // Add points when a topic is created (+10 points)
    static::created(function ($topic) {
      PointsService::onPostCreated($topic->user_id);
    });

    // Capture comment IDs before deletion, since the DB cascades comment
    // deletion for us and TopicComment::deleted won't fire for them.
    static::deleting(function ($topic) {
      $topic->commentIdsPendingDeletion = TopicComment::where('topic_id', $topic->id)->pluck('id')->all();
    });

    // Deduct points when a topic is deleted (-10 points)
    static::deleted(function ($topic) {
      PointsService::onPostDeleted($topic->user_id);

      if ($topic->cover_image) {
        Storage::disk('public')->delete($topic->cover_image);
      }

      // Remove any notifications that were sent referencing this topic
      Notification::where('notifiable_type', Topic::class)
        ->where('notifiable_id', $topic->id)
        ->delete();

      // Remove any notifications referencing comments that were cascade-deleted with it
      if (!empty($topic->commentIdsPendingDeletion)) {
        Notification::where('notifiable_type', TopicComment::class)
          ->whereIn('notifiable_id', $topic->commentIdsPendingDeletion)
          ->delete();
      }
    });
  }

  /**
   * Generate a unique randomized ID for the model.
   *
   * @return int
   */
  public static function generateRandomizedId(): int
  {
    do {
      // Generate a random number between 100000 and 999999999
      $randomizedId = rand(100000, 999999999);
    } while (static::where('id', $randomizedId)->exists());

    return $randomizedId;
  }

  /**
   * Get the formatted votes for the topic.
   *
   * @return \Illuminate\Support\Collection
   */
  public function getVotesFormattedAttribute()
  {
    return $this->votes->map(function ($vote) {
      return [
        'username' => $vote->user->username,
        'vote_value' => $vote->vote_value,
        'created_at' => $vote->created_at,
        'updated_at' => $vote->updated_at,
      ];
    });
  }
}
