<?php

namespace App\Services;

use App\Mail\ContentApprovedMail;
use App\Mail\ContentPendingMail;
use App\Mail\ContentRejectedMail;
use App\Models\AuthAccount;
use App\Models\ModerationQueue;
use App\Models\Story;
use App\Models\Topic;
use App\Models\TopicComment;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * AI-powered content moderation for forum topics, comments and stories.
 *
 * Verdicts:
 *  - 'approved'     → publish immediately
 *  - 'rejected'     → block and return error to user
 *  - 'needs_review' → publish as pending (hidden until a human approves)
 */
class ContentModerationService
{
    private const API_URL = 'https://chat-api.chuyenbienhoa.com/v1/chat/completions';
    private const MODEL = 'gemini-auto';

    /** Shown in the queue when media (not the text) is what needs a human. */
    private const ATTACHMENT_REVIEW_REASON = 'Có ảnh/video/tệp đính kèm - AI không đọc được, cần người kiểm duyệt xem.';

    /** Photos are looked at by ImageModerationService; videos and documents still need a person. */
    private ImageModerationService $images;

    public function __construct()
    {
        $this->images = new ImageModerationService();
    }

    private const SYSTEM_PROMPT = <<<PROMPT
Bạn là hệ thống kiểm duyệt nội dung tự động của Chuyên Biên Hòa Youth Online (CYO) - cộng đồng học sinh THPT Chuyên Biên Hòa.

Nhiệm vụ: Đánh giá nội dung bài đăng/bình luận và trả về JSON quyết định kiểm duyệt.

Đây là cộng đồng của học sinh THPT (phần lớn dưới 18 tuổi). TUYỆT ĐỐI KHÔNG cho phép nội dung 18+/NSFW.

Tiêu chuẩn cộng đồng:
- TỪ CHỐI (rejected) - nội dung 18+/NSFW, áp dụng nghiêm ngặt nhất:
  * Nội dung khiêu dâm, mô tả hành vi tình dục, truyện/thơ/tâm sự có yếu tố tình dục lộ liễu.
  * Khỏa thân, bán khỏa thân, mô tả hoặc yêu cầu ảnh nhạy cảm ("nude", "ảnh hở", "check hàng"...).
  * Liên kết, tên trang web, nhóm chat hoặc từ khóa dẫn tới nội dung người lớn; rao bán/chia sẻ/xin nội dung khiêu dâm.
  * Gạ gẫm, mời gọi quan hệ tình dục, quấy rối tình dục người khác.
  * Mọi nội dung tự gắn nhãn "18+", "NSFW", "chỉ dành cho người lớn".
- TỪ CHỐI (rejected) - các vi phạm khác: ngôn từ thù địch, phân biệt chủng tộc/giới tính/tôn giáo rõ ràng; spam quảng cáo thương mại không liên quan; kêu gọi bạo lực; thông tin cá nhân nhạy cảm của người khác; lừa đảo; nội dung hoàn toàn vô nghĩa/ký tự rác.
- CẦN XEM XÉT (needs_review): Nội dung có thể vi phạm nhưng cần ngữ cảnh để xác định (tranh luận nhạy cảm, chính trị, tôn giáo, sức khỏe tâm thần, nội dung buồn/tiêu cực nhưng không rõ ràng vi phạm); ám chỉ/đùa cợt mang màu sắc tình dục nhưng chưa lộ liễu; nội dung có liên kết ngoài đáng ngờ; nội dung có thể là spam nhưng không chắc.
- CHẤP THUẬN (approved): Mọi nội dung hợp lệ khác, kể cả thảo luận học tập, chia sẻ kinh nghiệm, góp ý, hỏi đáp, tin tức, sáng tác, tâm sự bình thường, humor lành mạnh. Giáo dục giới tính/sức khỏe sinh sản nghiêm túc, đúng mực vẫn được chấp thuận - điều bị cấm là nội dung khiêu dâm, không phải kiến thức.

Lưu ý: Hãy bao dung với học sinh - ngôn ngữ teen, tiếng lóng thông thường, cách viết không chính thống là bình thường. Chỉ từ chối khi vi phạm rõ ràng và nghiêm trọng. NGOẠI LỆ: sự bao dung này KHÔNG áp dụng cho nội dung 18+/NSFW - với nhóm này hãy từ chối ngay cả khi chỉ ở mức vừa phải.

Trả về JSON theo đúng format sau (không có markdown, không có text khác):
{"verdict":"approved|rejected|needs_review","reason":"lý do ngắn gọn bằng tiếng Việt, tối đa 100 ký tự"}
PROMPT;

    /**
     * Moderate a topic (title + body). Returns moderation result.
     *
     * @return array{verdict: string, reason: string}
     */
    public function moderateTopic(string $title, string $body): array
    {
        $content = "Tiêu đề: {$title}\n\nNội dung: {$body}";
        return $this->callApi($content);
    }

    /**
     * Moderate a comment body. Returns moderation result.
     *
     * @return array{verdict: string, reason: string}
     */
    public function moderateComment(string $body): array
    {
        $content = "Bình luận: {$body}";
        return $this->callApi($content);
    }

    /**
     * Admins are the moderators: what they post, comment or put in a story
     * is published as it is - no AI check, no queue, and none of the
     * "pending / approved / rejected" emails and notifications.
     */
    public static function isExempt(?AuthAccount $user): bool
    {
        return $user !== null && \App\Models\AuthAccount::isStaffRole($user->role);
    }

    /**
     * Moderate the text on a story (its caption and text stickers). A story
     * with no text has nothing for the model to read.
     *
     * @return array{verdict: string, reason: string}
     */
    public function moderateStory(string $text): array
    {
        if (trim($text) === '') {
            return ['verdict' => 'approved', 'reason' => ''];
        }

        return $this->callApi("Tin (story) - chữ trên tin: {$text}");
    }

    /**
     * Everything a person wrote on a story: the caption and the text
     * stickers, link labels included.
     */
    public static function storyText(Story $story): string
    {
        $parts = [trim((string) $story->content)];

        foreach (($story->overlays['items'] ?? []) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $parts[] = trim((string) ($item['text'] ?? ''));
            $parts[] = trim((string) ($item['label'] ?? ''));
            $parts[] = trim((string) ($item['url'] ?? ''));
        }

        return trim(implode("\n", array_filter($parts, fn ($part) => $part !== '')));
    }

    /**
     * Apply a moderation result to a story. Returns ['action', 'message'].
     *
     * A story is a photo or a video, which the model never sees, so - like a
     * post with attachments - a story the text check lets through is still
     * held for a human unless it has no media at all.
     */
    public function applyToStory(Story $story, array $result): array
    {
        if (! Story::hasModerationStatus()) {
            return ['action' => 'approved', 'message' => null];
        }

        $verdict = $result['verdict'];
        $reason = $result['reason'] ?? '';

        if ($verdict === 'approved' && ! empty($story->media_url)) {
            $verdict = 'needs_review';
            $reason = self::ATTACHMENT_REVIEW_REASON;
        }

        $snapshot = json_encode([
            'body' => mb_substr(self::storyText($story), 0, 2000),
            'media_type' => $story->media_type,
            'media_url' => $story->media_url,
            'video_first_frame_url' => $story->video_first_frame_url,
            'background_color' => $story->background_color,
        ]);

        if ($verdict === 'approved') {
            $story->update(['moderation_status' => 'approved']);

            return ['action' => 'approved', 'message' => null];
        }

        if ($verdict === 'rejected') {
            $story->update(['moderation_status' => 'rejected']);
            ModerationQueue::create([
                'content_type' => 'story',
                'content_id' => $story->id,
                'user_id' => $story->user_id,
                'content_snapshot' => $snapshot,
                'status' => 'rejected',
                'ai_verdict' => 'rejected',
                'ai_reason' => $reason,
            ]);

            return ['action' => 'rejected', 'message' => $reason ?: 'Tin không đạt tiêu chuẩn cộng đồng.'];
        }

        // needs_review
        $story->update(['moderation_status' => 'pending']);
        ModerationQueue::create([
            'content_type' => 'story',
            'content_id' => $story->id,
            'user_id' => $story->user_id,
            'content_snapshot' => $snapshot,
            'status' => 'pending',
            'ai_verdict' => 'needs_review',
            'ai_reason' => $reason,
        ]);
        NotificationService::notifyAdminsPendingModeration($story, 'story', $reason);
        self::notifyAuthorPending($story, 'story', $reason);

        return ['action' => 'pending', 'message' => 'Tin của bạn đang chờ kiểm duyệt và sẽ hiển thị với mọi người sau khi được duyệt.'];
    }

    /**
     * Apply moderation result to a topic: set moderation_status, create queue entry if needed.
     * Returns ['action' => 'approved'|'pending'|'rejected', 'message' => string|null]
     */
    public function applyToTopic(Topic $topic, array $result, bool $skipImageModeration = false): array
    {
        $verdict = $result['verdict'];
        $reason = $result['reason'] ?? '';

        // The text model never saw the attachments. Never let it clear a post
        // whose attachments nobody has reviewed: a clean caption over an
        // abusive image would sail straight through. Photos are checked by
        // the vision model (skipped for trusted MCP requests); a rejection
        // stands, since the text alone was already enough to refuse it.
        if ($verdict === 'approved') {
            $attachmentReason = $this->reviewTopicAttachments($topic, $skipImageModeration);
            if ($attachmentReason !== null) {
                $verdict = 'needs_review';
                $reason = $attachmentReason;
            }
        }

        $snapshot = json_encode([
            'title' => $topic->title,
            'body' => mb_substr($topic->description ?? '', 0, 2000),
            // Remember the author's own visibility choice: holding a post for
            // review forces hidden=true, so approving it must restore this
            // rather than blindly publishing a post they wanted hidden.
            'original_hidden' => (bool) $topic->hidden,
        ]);

        if ($verdict === 'approved') {
            $topic->update(['moderation_status' => 'approved']);
            self::sendApprovedEmail($topic, 'topic');
            return ['action' => 'approved', 'message' => null];
        }

        if ($verdict === 'rejected') {
            $topic->update(['moderation_status' => 'rejected', 'hidden' => true]);
            ModerationQueue::create([
                'content_type' => 'topic',
                'content_id' => $topic->id,
                'user_id' => $topic->user_id,
                'content_snapshot' => $snapshot,
                'status' => 'rejected',
                'ai_verdict' => 'rejected',
                'ai_reason' => $reason,
            ]);
            return ['action' => 'rejected', 'message' => $reason ?: 'Nội dung không đạt tiêu chuẩn cộng đồng.'];
        }

        // needs_review
        $topic->update(['moderation_status' => 'pending', 'hidden' => true]);
        ModerationQueue::create([
            'content_type' => 'topic',
            'content_id' => $topic->id,
            'user_id' => $topic->user_id,
            'content_snapshot' => $snapshot,
            'status' => 'pending',
            'ai_verdict' => 'needs_review',
            'ai_reason' => $reason,
        ]);
        NotificationService::notifyAdminsPendingModeration($topic, 'topic', $reason);
        self::notifyAuthorPending($topic, 'topic', $reason);

        return ['action' => 'pending', 'message' => 'Bài viết của bạn đang chờ kiểm duyệt và sẽ được duyệt sớm.'];
    }

    /**
     * What is still to be checked on a post's attachments once the text is
     * approved. Null when they are all clearly fine (photos the vision model
     * approved); otherwise the reason to hold the post for a human.
     */
    private function reviewTopicAttachments(Topic $topic, bool $skipImageModeration = false): ?string
    {
        // Videos and documents are not read by any model: a person looks at them.
        if (trim((string) $topic->cdn_video_id) !== '' || trim((string) $topic->cdn_document_id) !== '') {
            return self::ATTACHMENT_REVIEW_REASON;
        }

        if ($skipImageModeration || trim((string) $topic->cdn_image_id) === '') {
            return null;
        }

        return $this->images->reviewPaths($topic->getImageUrls()->pluck('file_path')->all());
    }

    /**
     * Apply moderation result to a comment. Returns ['action', 'message'].
     */
    public function applyToComment(TopicComment $comment, array $result): array
    {
        $verdict = $result['verdict'];
        $reason = $result['reason'] ?? '';

        // Same rule as applyToTopic: the text model never saw these images.
        if ($verdict === 'approved' && !empty($comment->image_urls)) {
            $imageReason = $this->images->reviewPaths($comment->image_urls);
            if ($imageReason !== null) {
                $verdict = 'needs_review';
                $reason = $imageReason;
            }
        }

        $snapshot = json_encode([
            'topic_id' => $comment->topic_id,
            'body' => mb_substr($comment->comment ?? '', 0, 2000),
        ]);

        if ($verdict === 'approved') {
            $comment->update(['moderation_status' => 'approved']);
            self::sendApprovedEmail($comment, 'comment');
            return ['action' => 'approved', 'message' => null];
        }

        if ($verdict === 'rejected') {
            $comment->update(['moderation_status' => 'rejected']);
            ModerationQueue::create([
                'content_type' => 'comment',
                'content_id' => $comment->id,
                'user_id' => $comment->user_id,
                'content_snapshot' => $snapshot,
                'status' => 'rejected',
                'ai_verdict' => 'rejected',
                'ai_reason' => $reason,
            ]);
            return ['action' => 'rejected', 'message' => $reason ?: 'Bình luận không đạt tiêu chuẩn cộng đồng.'];
        }

        // needs_review
        $comment->update(['moderation_status' => 'pending']);
        ModerationQueue::create([
            'content_type' => 'comment',
            'content_id' => $comment->id,
            'user_id' => $comment->user_id,
            'content_snapshot' => $snapshot,
            'status' => 'pending',
            'ai_verdict' => 'needs_review',
            'ai_reason' => $reason,
        ]);
        NotificationService::notifyAdminsPendingModeration($comment, 'comment', $reason);
        self::notifyAuthorPending($comment, 'comment', $reason);

        return ['action' => 'pending', 'message' => 'Bình luận của bạn đang chờ kiểm duyệt.'];
    }

    /**
     * Tell the author their topic/comment is being held for a human review:
     * an in-app/push notification plus an email.
     *
     * The author can still open their own pending content (see
     * TopicsController::show() and TopicComment::scopeVisibleModeration()),
     * so both the notification and the email link straight to it.
     *
     * @param  Topic|TopicComment  $content
     */
    public static function notifyAuthorPending($content, string $type, string $reason = ''): void
    {
        NotificationService::createContentModerationNotification(
            $content->user_id,
            'content_pending_review',
            $content,
            $reason
        );

        self::mailAuthor($content, $type, 'pending', $reason);
    }

    /**
     * Tell the author a human reviewer turned their content down.
     *
     * Only reachable from the admin reject flow - AI rejections delete the
     * content and report the reason inline instead.
     *
     * @param  Topic|TopicComment  $content
     */
    public static function notifyAuthorRejected($content, string $type, string $reason = ''): void
    {
        NotificationService::createContentModerationNotification(
            $content->user_id,
            'content_rejected',
            $content,
            $reason
        );

        self::mailAuthor($content, $type, 'rejected', $reason);
    }

    /**
     * In-app counterpart of sendApprovedEmail(), so an approval shows up in
     * the bell and not only in the author's inbox.
     *
     * @param  Topic|TopicComment  $content
     */
    public static function notifyAuthorApproved($content, string $type): void
    {
        NotificationService::createContentModerationNotification(
            $content->user_id,
            'content_approved',
            $content,
            ''
        );
    }

    /**
     * Email the author that their topic/comment was approved and is now public.
     * Used both by AI auto-approval here and by the human admin approve flow
     * (ModerationController::approve()).
     *
     * @param  Topic|TopicComment  $content
     */
    public static function sendApprovedEmail($content, string $type): void
    {
        self::mailAuthor($content, $type, 'approved');
    }

    /**
     * Queue one of the moderation-outcome emails to the content's author.
     *
     * Transactional, so unlike the social interaction emails it isn't gated
     * on the user's notification settings - it's about their own content's
     * status, which they have no other reliable way to learn.
     *
     * @param  Topic|TopicComment  $content
     * @param  string  $type     'topic' | 'comment'
     * @param  string  $outcome  'approved' | 'pending' | 'rejected'
     */
    private static function mailAuthor($content, string $type, string $outcome, string $reason = ''): void
    {
        // A story has no post title or page to put in an email: its author
        // is told in the app (notification + push) only.
        if ($type === 'story') {
            return;
        }

        $user = $content->user;
        // A comment's title comes from the post it lives on.
        $topic = $type === 'comment' ? $content->topic : $content;

        if (!$user || !$user->email || !$topic) {
            return;
        }

        $baseUrl = rtrim(config('app.ui_url', env('APP_UI_URL', 'http://localhost:3000')), '/');
        $url = $baseUrl . $topic->getUrl();

        $mailable = match ($outcome) {
            'approved' => new ContentApprovedMail($user, $type, $topic->title, $url),
            'pending' => new ContentPendingMail($user, $type, $topic->title, $url, $reason),
            // Rejected content stays hidden, so that mail carries no link.
            'rejected' => new ContentRejectedMail($user, $type, $topic->title, $reason),
        };

        try {
            Mail::to($user->email)->queue($mailable);
        } catch (\Throwable $e) {
            Log::error('Failed to send content moderation email', [
                'outcome' => $outcome,
                'content_type' => $type,
                'content_id' => $content->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function callApi(string $userContent): array
    {
        // Same key/config as AiChatService - CYO_AI_API via services.chat_api.key.
        $apiKey = config('services.chat_api.key');
        if (empty($apiKey)) {
            Log::error('ContentModerationService: CYO_AI_API key is not configured.');
            return $this->fallback($userContent);
        }

        try {
            $response = Http::timeout(10)
                ->withHeaders([
                    'Authorization' => 'Bearer ' . $apiKey,
                    'Content-Type' => 'application/json',
                ])
                ->post(self::API_URL, [
                    'model' => self::MODEL,
                    'messages' => [
                        ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                        ['role' => 'user', 'content' => $userContent],
                    ],
                    'max_tokens' => 150,
                    'temperature' => 0,
                ]);

            if (!$response->successful()) {
                Log::warning('ContentModerationService: API error', ['status' => $response->status()]);
                return $this->fallback($userContent);
            }

            $text = trim($response->json('choices.0.message.content') ?? '');
            $decoded = json_decode($text, true);

            if (!isset($decoded['verdict']) || !in_array($decoded['verdict'], ['approved', 'rejected', 'needs_review'])) {
                Log::warning('ContentModerationService: unexpected response', ['text' => $text]);
                return $this->fallback($userContent);
            }

            return [
                'verdict' => $decoded['verdict'],
                'reason' => $decoded['reason'] ?? '',
            ];
        } catch (\Throwable $e) {
            Log::error('ContentModerationService: exception', ['error' => $e->getMessage()]);
            return $this->fallback($userContent);
        }
    }

    /**
     * Blatant 18+/NSFW markers, checked only when the AI is unreachable.
     *
     * Deliberately short and unambiguous: this is a safety net for an outage,
     * not a general profanity filter (the model handles nuance when it's up).
     * Anything matched goes to a human rather than being rejected outright, so
     * a false positive costs one review instead of wrongly blocking a post.
     */
    private const NSFW_FALLBACK_TERMS = [
        'khiêu dâm', 'khoả thân', 'khỏa thân', 'ảnh nóng', 'lộ hàng', 'check hàng',
        'gạ tình', 'phim sex', 'clip sex', 'sex chat', 'porn', 'pornhub', 'xvideos',
        'onlyfans', 'hentai', 'nsfw', 'nude',
    ];

    /**
     * Used when the AI can't be reached. Still fails open so an outage never
     * blocks the forum - except for content carrying an unmistakable 18+
     * marker, which is held for review rather than auto-published. Without
     * this, every NSFW post would sail through during an AI outage.
     */
    private function fallback(string $userContent = ''): array
    {
        $haystack = mb_strtolower($userContent);

        foreach (self::NSFW_FALLBACK_TERMS as $term) {
            if (str_contains($haystack, $term)) {
                return [
                    'verdict' => 'needs_review',
                    'reason' => 'Nghi ngờ nội dung 18+ (AI kiểm duyệt tạm thời không khả dụng).',
                ];
            }
        }

        // "18+" on its own, but not inside a sum like "18+5" - this is a
        // school forum, maths posts shouldn't trip the filter.
        if (preg_match('/\b18\s*\+(?!\s*\d)/u', $haystack)) {
            return [
                'verdict' => 'needs_review',
                'reason' => 'Nghi ngờ nội dung 18+ (AI kiểm duyệt tạm thời không khả dụng).',
            ];
        }

        return ['verdict' => 'approved', 'reason' => ''];
    }
}
