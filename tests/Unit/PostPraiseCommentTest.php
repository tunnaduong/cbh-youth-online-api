<?php

namespace Tests\Unit;

use App\Jobs\GeneratePostPraiseComment;
use App\Models\AuthAccount;
use App\Models\Topic;
use App\Services\AiChatService;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PostPraiseCommentTest extends TestCase
{
  private function topic(array $attrs = [], array $author = []): Topic
  {
    $topic = new Topic(array_merge([
      'title' => 'SEELI - xem, chụp, buông',
      'description' => 'Ứng dụng ghi lại kỷ niệm',
      'privacy' => 'public',
      'hidden' => 0,
      'subforum_id' => 5,
    ], $attrs));
    $topic->moderation_status = $attrs['moderation_status'] ?? 'approved';
    $topic->setRelation('user', new AuthAccount(array_merge(['username' => 'hocsinh', 'is_ai' => false], $author)));

    return $topic;
  }

  private function fakeModel(string $reply): void
  {
    config(['services.chat_api.key' => null, 'services.gemini.keys' => ['fake-key']]);
    Http::fake([
      'generativelanguage.googleapis.com/*' => Http::response([
        'candidates' => [['content' => ['parts' => [['text' => $reply]]]]],
      ]),
    ]);
  }

  public function test_member_post_qualifies(): void
  {
    config(['forum.ai_praise_comments' => true]);
    $this->assertTrue(GeneratePostPraiseComment::qualifies($this->topic()));
  }

  public function test_youth_union_posts_are_skipped(): void
  {
    config(['forum.ai_praise_comments' => true, 'forum.school_account' => 'DoanTruongCBH', 'forum.news_subforum_id' => 32]);

    $this->assertFalse(GeneratePostPraiseComment::qualifies($this->topic([], ['username' => 'DoanTruongCBH'])));
    $this->assertFalse(GeneratePostPraiseComment::qualifies($this->topic([], ['username' => 'doantruongcbh'])));
    $this->assertFalse(GeneratePostPraiseComment::qualifies($this->topic(['subforum_id' => 32])));
  }

  public function test_unpublished_private_ai_and_disabled_are_skipped(): void
  {
    config(['forum.ai_praise_comments' => true]);

    $this->assertFalse(GeneratePostPraiseComment::qualifies($this->topic(['moderation_status' => 'pending'])));
    $this->assertFalse(GeneratePostPraiseComment::qualifies($this->topic(['hidden' => 1])));
    $this->assertFalse(GeneratePostPraiseComment::qualifies($this->topic(['privacy' => 'private'])));
    $this->assertFalse(GeneratePostPraiseComment::qualifies($this->topic([], ['is_ai' => true])));

    config(['forum.ai_praise_comments' => false]);
    $this->assertFalse(GeneratePostPraiseComment::qualifies($this->topic()));
  }

  public function test_praise_is_cleaned_of_markdown_mentions_and_model_names(): void
  {
    $this->fakeModel("**Triết lý** của bạn rất hay, @hocsinh ơi!\n\nGemini nghĩ bạn nên thêm ảnh chụp màn hình.");

    $text = app(AiChatService::class)->praisePost('SEELI', 'Nội dung', 'Bạn A', 2);

    $this->assertSame("Triết lý của bạn rất hay, hocsinh ơi!\n\nYoyo AI nghĩ bạn nên thêm ảnh chụp màn hình.", $text);
  }

  public function test_skip_reply_leaves_no_comment(): void
  {
    $this->fakeModel('[SKIP]');

    $this->assertNull(app(AiChatService::class)->praisePost('test', 'asdf', 'Bạn A'));
  }
}
