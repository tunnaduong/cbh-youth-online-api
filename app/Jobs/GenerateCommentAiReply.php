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
use Illuminate\Support\Facades\RateLimiter;

/**
 * Yoyo AI answers a forum comment that replied to one of its comments,
 * tagged it (@yoyo.ai), or invoked /ai or /summary, as a reply under that comment.
 *
 * Dispatched once the comment is visible - right after posting/editing when
 * moderation passes it, or when an admin approves it.
 */
class GenerateCommentAiReply implements ShouldQueue
{
  use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

  // Per member, so tagging Yoyo AI cannot be used to flood a thread.
  private const MAX_PER_HOUR = 15;

  public int $timeout = 150;
  public int $tries = 1;

  public function __construct(private int $commentId) {}

  /**
   * Queue an answer if the comment is addressed to Yoyo AI. Returns whether
   * an answer was queued so clients can show the "Yoyo AI is thinking" line.
   */
  public static function dispatchFor(TopicComment $comment): bool
  {
    $marked = false;
    try {
      $aiAccount = self::aiAccount();
      if (!$aiAccount || !self::isAddressedToAi($comment, $aiAccount)) {
        return false;
      }

      $key = 'ai-comment-reply:' . $comment->user_id;
      if (RateLimiter::tooManyAttempts($key, self::MAX_PER_HOUR)) {
        return false;
      }
      RateLimiter::hit($key, 3600);

      $requestedAt = now();
      TopicComment::whereKey($comment->id)->update(['ai_reply_requested_at' => $requestedAt]);
      $marked = true;

      self::dispatch($comment->id)->afterCommit();
      return true;
    } catch (\Throwable $e) {
      if ($marked) {
        try {
          TopicComment::whereKey($comment->id)->update(['ai_reply_requested_at' => null]);
        } catch (\Throwable $ignored) {
        }
      }
      // Never let the extra reply break posting the comment.
      Log::warning('GenerateCommentAiReply dispatch failed', ['comment' => $comment->id, 'error' => $e->getMessage()]);
      return false;
    }
  }

  /**
   * A reply to one of Yoyo AI's comments, a comment that tags it (@yoyo.ai),
   * or a comment using /ai or /summary. Never Yoyo AI's own comments, so it
   * cannot end up answering itself.
   */
  public static function isAddressedToAi(TopicComment $comment, AuthAccount $aiAccount): bool
  {
    if ((int) $comment->user_id === (int) $aiAccount->id) {
      return false;
    }
    if (($comment->moderation_status ?? 'approved') !== 'approved') {
      return false;
    }

    if (self::detectSlashCommand((string) $comment->comment) !== null) {
      return true;
    }

    $targetId = $comment->target_comment_id ?? $comment->replying_to;
    if ($targetId && (int) TopicComment::where('id', $targetId)->value('user_id') === (int) $aiAccount->id) {
      return true;
    }

    // rtrim: "@yoyo.ai." at the end of a sentence is captured with its dot.
    $mentions = array_map(fn($u) => strtolower(rtrim($u, '.-')), NotificationService::parseMentions((string) $comment->comment));

    return in_array(strtolower((string) $aiAccount->username), $mentions, true);
  }

  /**
   * Detect /ai or /summary slash command in a comment ('summary' | 'ai' | null).
   */
  public static function detectSlashCommand(string $text): ?string
  {
    if (preg_match('/(?:^|\s)\/summary(?:\s|$|[.,!?:;])/iu', $text)) {
      return 'summary';
    }
    if (preg_match('/(?:^|\s)\/ai(?:\s|$|[.,!?:;])/iu', $text)) {
      return 'ai';
    }

    return null;
  }

  public function handle(AiChatService $ai): void
  {
    try {
      $this->answer($ai);
    } finally {
      // Whatever happened (answer, skip, failure), the "Yoyo AI is thinking"
      // line under the comment must disappear.
      TopicComment::whereKey($this->commentId)->update(['ai_reply_requested_at' => null]);
    }
  }

  private function answer(AiChatService $ai): void
  {
    $comment = TopicComment::with('user.profile')->find($this->commentId);
    $aiAccount = self::aiAccount();
    if (!$comment || !$aiAccount || !self::isAddressedToAi($comment, $aiAccount)) {
      return;
    }

    $topic = Topic::find($comment->topic_id);
    if (!$topic || ($topic->moderation_status ?? 'approved') !== 'approved') {
      return;
    }

    // Answer each comment once, even if the job ran twice.
    $alreadyAnswered = TopicComment::where('user_id', $aiAccount->id)
      ->where(function ($q) use ($comment) {
        $q->where('target_comment_id', $comment->id)
          ->orWhere(fn($q2) => $q2->where('replying_to', $comment->id)->whereNull('target_comment_id'));
      })
      ->exists();
    if ($alreadyAnswered) {
      return;
    }

    $body = trim((string) ($topic->description ?? ''));
    if ($body === '' && !empty($topic->content_html)) {
      $body = trim(html_entity_decode(strip_tags($topic->content_html), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    $command = self::detectSlashCommand((string) $comment->comment);
    [$thread, $threadIds] = $this->threadWithIds($comment, $aiAccount);
    $recentComments = $this->postCommentsContext($topic->id, $threadIds, $aiAccount, $command === 'summary' ? 25 : 10);

    try {
      $text = $ai->replyToComment(
        (string) $topic->title,
        mb_substr($body, 0, 2500),
        $thread,
        $recentComments,
        $command === 'summary' ? 'summary' : 'reply'
      );
    } catch (\Throwable $e) {
      Log::warning('GenerateCommentAiReply AI call failed', ['comment' => $comment->id, 'error' => $e->getMessage()]);
      return;
    }

    if ($text === null || !TopicComment::whereKey($comment->id)->exists()) {
      return;
    }

    [$replyingTo, $targetId] = self::placement($comment);

    // The created hook notifies the member that Yoyo AI replied to them.
    TopicComment::create([
      'topic_id' => $topic->id,
      'user_id' => $aiAccount->id,
      'replying_to' => $replyingTo,
      'target_comment_id' => $targetId,
      'comment' => $text,
      'comment_html' => GeneratePostPraiseComment::toHtml($text),
      'is_anonymous' => false,
    ]);
  }

  /**
   * Where the reply goes, with the same 3-level cap as
   * TopicsController::addComment: under the comment itself, unless that is
   * already level 3 - then under its level-2 parent, remembering the comment
   * as the target so clients place the reply right after it.
   *
   * @return array{0: int, 1: ?int}  [replying_to, target_comment_id]
   */
  public static function placement(TopicComment $comment): array
  {
    $current = $comment;
    $parent = $current->replying_to ? TopicComment::find($current->replying_to) : null;
    while ($current && $parent && $parent->replying_to) {
      $current = $parent;
      $parent = TopicComment::find($current->replying_to);
    }

    if ($current && (int) $current->id !== (int) $comment->id) {
      return [(int) $current->id, (int) $comment->id];
    }

    return [(int) $comment->id, null];
  }

  /**
   * The chain the comment answers, oldest first: its ancestors up to the
   * top-level comment, then the comment itself (at most 6).
   *
   * @return array{0: array, 1: array<int, int>}
   */
  private function threadWithIds(TopicComment $comment, AuthAccount $aiAccount): array
  {
    $chain = [$comment];
    $seen = [$comment->id => true];
    $nextId = $comment->target_comment_id ?? $comment->replying_to;
    while ($nextId && count($chain) < 6 && !isset($seen[$nextId])) {
      $parent = TopicComment::with('user.profile')->find($nextId);
      if (!$parent) {
        break;
      }
      $seen[$parent->id] = true;
      $chain[] = $parent;
      $nextId = $parent->replying_to;
    }

    $entries = array_map(fn(TopicComment $c) => $this->formatCommentEntry($c, $aiAccount), array_reverse($chain));

    return [$entries, array_keys($seen)];
  }

  /**
   * Other recent approved comments on the same post (not already in the reply
   * chain) so Yoyo AI understands the broader discussion and /summary can
   * summarize the comment section.
   */
  private function postCommentsContext(int $topicId, array $excludeIds, AuthAccount $aiAccount, int $limit = 10): array
  {
    $comments = TopicComment::with('user.profile')
      ->where('topic_id', $topicId)
      ->where('moderation_status', 'approved')
      ->when(!empty($excludeIds), fn($q) => $q->whereNotIn('id', $excludeIds))
      ->orderByDesc('created_at')
      ->limit($limit)
      ->get()
      ->reverse()
      ->values();

    return $comments->map(fn(TopicComment $c) => $this->formatCommentEntry($c, $aiAccount))->all();
  }

  private function formatCommentEntry(TopicComment $c, AuthAccount $aiAccount): array
  {
    $isAi = (int) $c->user_id === (int) $aiAccount->id;
    $name = $c->is_anonymous
      ? 'Người dùng ẩn danh'
      : ($c->user->profile->profile_name ?? $c->user->username ?? 'Thành viên');

    return [
      'name' => $name,
      'is_ai' => $isAi,
      'content' => mb_substr(trim((string) $c->comment) ?: '(bình luận chỉ có ảnh)', 0, 1500),
    ];
  }

  private static function aiAccount(): ?AuthAccount
  {
    return AuthAccount::where('is_ai', true)->first();
  }
}
