<?php

namespace Tests\Unit;

use App\Jobs\GenerateCommentAiReply;
use App\Models\AuthAccount;
use App\Models\TopicComment;
use Tests\TestCase;

class GenerateCommentAiReplyTest extends TestCase
{
  public function test_detect_slash_command_recognizes_ai_and_summary(): void
  {
    $this->assertSame('ai', GenerateCommentAiReply::detectSlashCommand('/ai giải thích giúp mình'));
    $this->assertSame('ai', GenerateCommentAiReply::detectSlashCommand('bạn ơi /ai cho hỏi'));
    $this->assertSame('summary', GenerateCommentAiReply::detectSlashCommand('/summary'));
    $this->assertSame('summary', GenerateCommentAiReply::detectSlashCommand('/summary tóm tắt ý chính'));
    $this->assertNull(GenerateCommentAiReply::detectSlashCommand('/help'));
    $this->assertNull(GenerateCommentAiReply::detectSlashCommand('https://example.com/ai/test'));
  }

  public function test_is_addressed_to_ai_accepts_slash_commands_and_mentions(): void
  {
    $ai = new AuthAccount(['username' => 'yoyo.ai']);
    $ai->id = 999;

    $slashAi = new TopicComment(['user_id' => 1, 'comment' => '/ai tóm giúp mình', 'moderation_status' => 'approved']);
    $this->assertTrue(GenerateCommentAiReply::isAddressedToAi($slashAi, $ai));

    $slashSummary = new TopicComment(['user_id' => 1, 'comment' => '/summary', 'moderation_status' => 'approved']);
    $this->assertTrue(GenerateCommentAiReply::isAddressedToAi($slashSummary, $ai));

    $mention = new TopicComment(['user_id' => 1, 'comment' => 'Chào @yoyo.ai.', 'moderation_status' => 'approved']);
    $this->assertTrue(GenerateCommentAiReply::isAddressedToAi($mention, $ai));

    $ownAi = new TopicComment(['user_id' => 999, 'comment' => '/ai tự nói', 'moderation_status' => 'approved']);
    $this->assertFalse(GenerateCommentAiReply::isAddressedToAi($ownAi, $ai));

    $pending = new TopicComment(['user_id' => 1, 'comment' => '/ai test', 'moderation_status' => 'pending']);
    $this->assertFalse(GenerateCommentAiReply::isAddressedToAi($pending, $ai));
  }
}
