<?php

namespace App\Jobs;

use App\Models\AuthAccount;
use App\Models\Topic;
use App\Models\TopicComment;
use App\Services\AiChatService;
use App\Services\NotificationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Yoyo AI leaves the first comment under a member's new post: praise for what
 * is good about it, a gentle suggestion, encouragement (AiChatService::praisePost).
 *
 * Dispatched when a post becomes visible - on creation when moderation passes
 * it straight away, or when an admin approves it from the queue - so a post
 * that is never published never gets one. Every condition is checked again
 * here, since the post may have changed while the job waited.
 */
class GeneratePostPraiseComment implements ShouldQueue
{
  use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

  public int $timeout = 150;
  public int $tries = 1;

  public function __construct(private int $topicId) {}

  /**
   * Queue the comment for a post if it qualifies. Safe to call more than once
   * for the same post: the job itself skips a post Yoyo AI already commented on.
   */
  public static function dispatchFor(Topic $topic): void
  {
    if (!self::qualifies($topic)) {
      return;
    }

    try {
      self::dispatch($topic->id)
        ->delay(now()->addSeconds(max(0, (int) config('forum.ai_praise_delay', 45))))
        ->afterCommit();
    } catch (\Throwable $e) {
      // Never let the extra comment break publishing the post.
      Log::warning('GeneratePostPraiseComment dispatch failed', ['topic' => $topic->id, 'error' => $e->getMessage()]);
    }
  }

  /**
   * Posts Yoyo AI comments on: published, visible to others, by an ordinary
   * account. The youth union's posts (its account, and anything in the
   * "Tin tức Đoàn" subforum) are official news, not member posts, so they
   * never get one.
   */
  public static function qualifies(Topic $topic): bool
  {
    if (!config('forum.ai_praise_comments', true)) {
      return false;
    }

    if (($topic->moderation_status ?? 'approved') !== 'approved' || $topic->hidden || $topic->privacy === 'private') {
      return false;
    }

    $newsSubforumId = Topic::newsSubforumId();
    if ($newsSubforumId && (int) $topic->subforum_id === $newsSubforumId) {
      return false;
    }

    $author = $topic->relationLoaded('user') ? $topic->user : AuthAccount::find($topic->user_id);
    if (!$author || $author->is_ai) {
      return false;
    }

    $schoolAccount = config('forum.school_account') ?: 'DoanTruongCBH';
    if (strcasecmp((string) $author->username, $schoolAccount) === 0) {
      return false;
    }

    return true;
  }

  public function handle(AiChatService $ai): void
  {
    $topic = Topic::with('user.profile')->find($this->topicId);
    if (!$topic || !self::qualifies($topic)) {
      return;
    }

    $aiAccount = AuthAccount::where('is_ai', true)->first();
    if (!$aiAccount) {
      return;
    }

    if (TopicComment::where('topic_id', $topic->id)->where('user_id', $aiAccount->id)->exists()) {
      return;
    }

    $body = trim((string) ($topic->description ?? ''));
    if ($body === '' && !empty($topic->content_html)) {
      $body = trim(html_entity_decode(strip_tags($topic->content_html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }
    $body = mb_substr($body, 0, 4000);

    $authorName = $topic->anonymous
      ? 'một thành viên ẩn danh'
      : ($topic->user->profile->profile_name ?? $topic->user->username ?? 'bạn');

    try {
      $text = $ai->praisePost(
        (string) $topic->title,
        $body,
        $authorName,
        $topic->getImageUrls()->count(),
        !empty($topic->cdn_video_id),
        !empty($topic->cdn_document_id)
      );
    } catch (\Throwable $e) {
      Log::warning('GeneratePostPraiseComment AI call failed', ['topic' => $topic->id, 'error' => $e->getMessage()]);
      return;
    }

    if ($text === null) {
      return;
    }

    // The post could have been deleted or hidden during the model call.
    $topic->refresh();
    if (!self::qualifies($topic)) {
      return;
    }

    $comment = TopicComment::create([
      'topic_id' => $topic->id,
      'user_id' => $aiAccount->id,
      'comment' => $text,
      'comment_html' => self::toHtml($text),
      'is_anonymous' => false,
    ]);

    try {
      NotificationService::createTopicCommentedNotification($topic, $comment, $aiAccount->id);
    } catch (\Throwable $e) {
      Log::warning('GeneratePostPraiseComment notification failed', ['topic' => $topic->id, 'error' => $e->getMessage()]);
    }
  }

  /**
   * Plain text -> paragraphs, escaped: the model's words never reach the page
   * as markup.
   */
  private static function toHtml(string $text): string
  {
    $paragraphs = preg_split('/\n\s*\n/u', trim($text)) ?: [];

    return implode('', array_map(
      fn($p) => '<p>' . nl2br(e(trim($p)), false) . '</p>',
      array_filter($paragraphs, fn($p) => trim($p) !== '')
    ));
  }
}
