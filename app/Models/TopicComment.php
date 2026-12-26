<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use App\Services\PointsService;
use App\Services\NotificationService;

/**
 * Represents a comment on a topic.
 *
 * @property int $id
 * @property int|null $replying_to The ID of the comment this is a reply to.
 * @property int $topic_id
 * @property int $user_id
 * @property string $comment
 * @property string $comment_html
 * @property bool $is_anonymous Whether the comment is anonymous
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read \App\Models\Topic $topic
 * @property-read \App\Models\AuthAccount $user
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\TopicCommentVote[] $votes
 * @property-read \Illuminate\Database\Eloquent\Collection|\App\Models\TopicComment[] $replies
 */
class TopicComment extends Model
{
  use HasFactory;

  /**
   * The accessors to append to the model's array form.
   *
   * @var array<int, string>
   */
  protected $appends = ['is_edited'];

  /**
   * Check if the comment has been edited.
   *
   * @return bool
   */
  public function getIsEditedAttribute()
  {
    return !is_null($this->edited_at);
  }

  /**
   * The table associated with the model.
   *
   * @var string
   */
  protected $table = 'cyo_topic_comments';

  /**
   * The attributes that are mass assignable.
   *
   * @var array<int, string>
   */
  protected $fillable = [
    'replying_to',
    'target_comment_id',
    'topic_id',
    'user_id',
    'comment',
    'comment_html',
    'image_urls',
    'is_anonymous',
    'deleted_parent_username',
    'moderation_status',
    'ai_reply_requested_at',
  ];

  protected $casts = [
    'image_urls' => 'array',
    'edited_at' => 'datetime',
    'ai_reply_requested_at' => 'datetime',
  ];

  /**
   * The window Yoyo AI's "thinking" line stays visible for a comment. The job
   * clears the timestamp when it finishes, so this only matters when a queue
   * worker died or never picked the job up.
   */
  public const AI_THINKING_TTL_SECONDS = 300;

  public function isAiThinking(): bool
  {
    if ($this->ai_reply_requested_at === null) {
      return false;
    }

    return $this->ai_reply_requested_at->gt(now()->subSeconds(self::AI_THINKING_TTL_SECONDS));
  }

  /**
   * Get the topic that the comment belongs to.
   *
   * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
   */
  public function topic()
  {
    return $this->belongsTo(Topic::class, 'topic_id');
  }

  /**
   * Get the user who created the comment.
   *
   * @return \Illuminate\Database\Eloquent\Relations\BelongsTo
   */
  public function user()
  {
    return $this->belongsTo(AuthAccount::class, 'user_id');
  }

  /**
   * Get the votes for the comment.
   *
   * @return \Illuminate\Database\Eloquent\Relations\HasMany
   */
  public function votes()
  {
    return $this->hasMany(TopicCommentVote::class, 'comment_id');
  }

  /**
   * Get the replies for the comment.
   *
   * @return \Illuminate\Database\Eloquent\Relations\HasMany
   */
  public function replies()
  {
    return $this->hasMany(TopicComment::class, 'replying_to')
      ->visibleModeration()
      ->notFromBlockedUsers()
      ->with(['user.profile', 'votes.user'])
      ->orderBy('created_at', 'asc'); // Recursive
  }

  /**
   * Drop comments authored by anyone the current viewer has blocked or who
   * has blocked the viewer. No-op for guests.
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
   * Limit a comment query to what the current viewer is allowed to see under
   * AI moderation: everything that was approved, plus the viewer's own
   * pending/rejected comments (so they still see what they just posted and
   * aren't confused by it vanishing). Admins see everything.
   *
   * @param  \Illuminate\Database\Eloquent\Builder  $query
   * @return \Illuminate\Database\Eloquent\Builder
   */
  public function scopeVisibleModeration($query)
  {
    $viewer = auth()->user();

    if ($viewer && $viewer->hasRole('admin')) {
      return $query;
    }

    return $query->where(function ($q) use ($viewer) {
      $q->where('moderation_status', 'approved');
      if ($viewer) {
        $q->orWhere('user_id', $viewer->id);
      }
    });
  }

  /**
   * The "booted" method of the model.
   *
   * @return void
   */
  protected static function boot()
  {
    parent::boot();

    // Stamp edited_at only when the author actually changes the comment
    // text, not on moderation updates (moderation_status) which also touch
    // the row via update().
    static::updating(function ($comment) {
      if ($comment->isDirty(['comment', 'comment_html'])) {
        $comment->edited_at = now();
      }
    });

    // Add points when a comment is created (+2 points)
    static::created(function ($comment) {
      PointsService::onCommentCreated($comment->user_id);

      // Create notification for comment reply.
      // Use target_comment_id (the actual comment replied to) when nesting was capped,
      // so the right person gets notified even if replying_to was redirected.
      $notifyTargetId = $comment->target_comment_id ?? $comment->replying_to;
      if ($notifyTargetId) {
        $parentComment = TopicComment::find($notifyTargetId);
        if ($parentComment) {
          NotificationService::createCommentRepliedNotification($comment, $parentComment, $comment->user_id);
        }
      }
    });

    // Deduct points when a comment is deleted (-2 points)
    static::deleted(function ($comment) {
      PointsService::onCommentDeleted($comment->user_id);

      // Remove any notifications that were sent referencing this comment
      Notification::where('notifiable_type', TopicComment::class)
        ->where('notifiable_id', $comment->id)
        ->delete();
    });
  }
}
