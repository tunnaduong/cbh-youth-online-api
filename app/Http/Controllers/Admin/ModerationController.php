<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ModerationQueue;
use App\Models\Story;
use App\Models\Topic;
use App\Models\TopicComment;
use App\Services\ContentModerationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class ModerationController extends Controller
{
    /**
     * List moderation queue items.
     * GET /api/admin/moderation?status=pending&type=topic&sort=newest&page=1
     */
    public function index(Request $request)
    {
        $query = ModerationQueue::with(['user:id,username']);

        if ($request->status) {
            $query->where('status', $request->status);
        }

        if ($request->type) {
            $query->where('content_type', $request->type);
        }

        $direction = $request->input('sort') === 'oldest' ? 'asc' : 'desc';
        $query->orderBy('created_at', $direction)->orderBy('id', $direction);

        $items = $query->paginate(min(max((int) $request->input('per_page', 20), 1), 100));

        $this->attachContentContext($items->getCollection());

        return response()->json($items);
    }

    /**
     * Decorate queue rows with what a reviewer needs but the snapshot doesn't
     * carry: a link to the live content, and whether it has attachments the
     * AI couldn't read (which is often the very reason it was queued).
     *
     * Rows whose content was hard-deleted - the auto-rejected ones - simply
     * get a null link; the snapshot text is all that's left of them.
     *
     * @param  \Illuminate\Support\Collection<int, ModerationQueue>  $rows
     */
    private function attachContentContext($rows): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        $commentIds = $rows->where('content_type', 'comment')->pluck('content_id')->unique();
        $comments = $commentIds->isEmpty()
            ? collect()
            : TopicComment::whereIn('id', $commentIds)->get(['id', 'topic_id', 'image_urls'])->keyBy('id');

        // Topics to resolve: the queued ones, plus the ones the queued
        // comments live on (so a comment can link back to its post).
        $topicIds = $rows->where('content_type', 'topic')->pluck('content_id')
            ->merge($comments->pluck('topic_id'))
            ->filter()
            ->unique();

        $topics = $topicIds->isEmpty()
            ? collect()
            : Topic::with('author:id,username')
                ->whereIn('id', $topicIds)
                ->get(['id', 'title', 'user_id', 'anonymous', 'cdn_image_id', 'cdn_document_id', 'cdn_video_id'])
                ->keyBy('id');

        // Stories: the reviewer has to see the photo / video itself, which is
        // what the queue is holding them for.
        $storyIds = $rows->where('content_type', 'story')->pluck('content_id')->unique();
        $stories = $storyIds->isEmpty()
            ? collect()
            : Story::whereIn('id', $storyIds)
                ->get(['id', 'user_id', 'content', 'media_type', 'media_url', 'video_first_frame_url', 'background_color', 'overlays', 'expires_at', 'created_at'])
                ->keyBy('id');

        foreach ($rows as $row) {
            if ($row->content_type === 'story') {
                $story = $stories->get($row->content_id);
                $row->setAttribute('topic', null);
                $row->setAttribute('has_attachments', (bool) ($story && $story->media_url));
                // Null when the story is gone (auto-rejected or deleted by
                // its author): the snapshot is then all that is left.
                $row->setAttribute('story', $story ? [
                    'id' => $story->id,
                    'text' => ContentModerationService::storyText($story),
                    'media_type' => $story->media_type,
                    'media_url' => $story->media_url,
                    'video_first_frame_url' => $story->video_first_frame_url,
                    'background_color' => $story->background_color,
                    'expires_at' => $story->expires_at,
                ] : null);

                continue;
            }

            $comment = $row->content_type === 'comment' ? $comments->get($row->content_id) : null;
            $topicId = $row->content_type === 'topic' ? $row->content_id : $comment?->topic_id;
            $topic = $topicId ? $topics->get($topicId) : null;

            $row->setAttribute('topic', $topic ? [
                'id' => $topic->id,
                'title' => $topic->title,
                // Anonymous posts live under the literal /anonymous/ path.
                'username' => $topic->anonymous ? 'anonymous' : $topic->author?->username,
            ] : null);

            $row->setAttribute('has_attachments', $comment
                ? !empty($comment->image_urls)
                : (bool) ($topic && $topic->hasAttachments()));
        }
    }

    /**
     * Approve a queued item (make it visible).
     * POST /api/admin/moderation/{id}/approve
     */
    public function approve(Request $request, int $id)
    {
        $entry = ModerationQueue::findOrFail($id);

        if ($entry->content_type === 'topic') {
            // Restore the author's own visibility choice rather than forcing
            // the post public - holding it for review is what set hidden=true.
            $snapshot = json_decode($entry->content_snapshot, true);
            $originalHidden = (bool) ($snapshot['original_hidden'] ?? false);

            Topic::where('id', $entry->content_id)->update([
                'moderation_status' => 'approved',
                'hidden' => $originalHidden,
            ]);

            if ($topic = Topic::find($entry->content_id)) {
                ContentModerationService::sendApprovedEmail($topic, 'topic');
                ContentModerationService::notifyAuthorApproved($topic, 'topic');
                \App\Jobs\GeneratePostPraiseComment::dispatchFor($topic);
            }
        } elseif ($entry->content_type === 'comment') {
            TopicComment::where('id', $entry->content_id)->update([
                'moderation_status' => 'approved',
            ]);

            if ($comment = TopicComment::find($entry->content_id)) {
                ContentModerationService::sendApprovedEmail($comment, 'comment');
                ContentModerationService::notifyAuthorApproved($comment, 'comment');
                \App\Jobs\GenerateCommentAiReply::dispatchFor($comment);
            }
        } elseif ($entry->content_type === 'story') {
            if ($story = Story::find($entry->content_id)) {
                // The 24 hours start when people can see it, not while it
                // sat in the queue.
                $lifetime = $story->expires_at && $story->created_at
                    ? max(3600, $story->created_at->diffInSeconds($story->expires_at))
                    : 86400;

                $story->update([
                    'moderation_status' => 'approved',
                    'expires_at' => $story->expires_at ? now()->addSeconds($lifetime) : null,
                ]);

                ContentModerationService::notifyAuthorApproved($story, 'story');

                try {
                    // People tagged on it were not told while it was held.
                    app(\App\Http\Controllers\StoryController::class)->notifyStoryMentions($story);
                } catch (\Throwable $e) {
                    report($e);
                }
            }
        }

        $entry->update([
            'status' => 'approved',
            'reviewed_by' => Auth::id(),
            'reviewer_note' => $request->note,
            'reviewed_at' => now(),
        ]);

        return response()->json(['message' => 'Đã duyệt nội dung.']);
    }

    /**
     * Reject a queued item (keep hidden/deleted).
     * POST /api/admin/moderation/{id}/reject
     */
    public function reject(Request $request, int $id)
    {
        $entry = ModerationQueue::findOrFail($id);

        // The reviewer's own note is what the author is told; the AI's
        // internal reason isn't written for them to read.
        $reason = trim((string) $request->note);

        if ($entry->content_type === 'topic') {
            Topic::where('id', $entry->content_id)->update([
                'moderation_status' => 'rejected',
                'hidden' => true,
            ]);

            if ($topic = Topic::find($entry->content_id)) {
                ContentModerationService::notifyAuthorRejected($topic, 'topic', $reason);
            }
        } elseif ($entry->content_type === 'comment') {
            TopicComment::where('id', $entry->content_id)->update([
                'moderation_status' => 'rejected',
            ]);

            if ($comment = TopicComment::find($entry->content_id)) {
                ContentModerationService::notifyAuthorRejected($comment, 'comment', $reason);
            }
        } elseif ($entry->content_type === 'story') {
            if ($story = Story::find($entry->content_id)) {
                $story->update(['moderation_status' => 'rejected']);
                ContentModerationService::notifyAuthorRejected($story, 'story', $reason);
            }
        }

        $entry->update([
            'status' => 'rejected',
            'reviewed_by' => Auth::id(),
            'reviewer_note' => $request->note,
            'reviewed_at' => now(),
        ]);

        return response()->json(['message' => 'Đã từ chối nội dung.']);
    }

    /**
     * Delete a queue row.
     *
     * Only the review record goes away - the post or comment it points at is
     * untouched, and is managed from the Posts/Comments screens.
     * DELETE /api/admin/moderation/{id}
     */
    public function destroy(int $id)
    {
        ModerationQueue::findOrFail($id)->delete();

        return response()->json(['message' => 'Đã xóa mục kiểm duyệt.']);
    }

    /**
     * Queue stats summary.
     * GET /api/admin/moderation/stats
     */
    public function stats()
    {
        return response()->json([
            'pending' => ModerationQueue::where('status', 'pending')->count(),
            'approved_today' => ModerationQueue::where('status', 'approved')
                ->whereDate('reviewed_at', today())->count(),
            'rejected_today' => ModerationQueue::where('status', 'rejected')
                ->whereDate('reviewed_at', today())->count(),
            'auto_rejected' => ModerationQueue::where('status', 'rejected')
                ->whereNull('reviewed_by')->count(),
        ]);
    }
}
