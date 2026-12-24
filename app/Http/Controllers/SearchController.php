<?php

namespace App\Http\Controllers;

use App\Models\Story;
use App\Models\Topic;
use App\Models\Follower;
use App\Models\AuthAccount;
use App\Models\Hashtag;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use App\Services\ImageVariantService;
use App\Services\ProfileThemeService;

/**
 * Handles search functionality across different content types like users and posts.
 */
class SearchController extends Controller
{
  /**
   * Search across all content types based on a query.
   *
   * @param  \Illuminate\Http\Request  $request
   * @return \Illuminate\Http\JsonResponse
   */
  public function search(Request $request)
  {
    $query = $request->input('query');
    $type = $request->input('type', 'all'); // all, users, posts, stories
    $limit = $request->input('limit', 10);

    if (empty($query)) {
      return response()->json([
        'status' => 'error',
        'message' => 'Search query is required'
      ], 422);
    }

    $results = [];

    switch ($type) {
      case 'users':
        $results = $this->searchUsers($query, $limit);
        break;
      case 'posts':
        $results = $this->searchPosts($query, $limit);
        break;
      case 'hashtag':
        $results = $this->searchByHashtag($query, $limit);
        break;
      default:
        // Search all content types
        $results = [
          'users' => $this->searchUsers($query, $limit),
          'posts' => $this->searchPosts($query, $limit),
        ];
    }

    return response()->json([
      'status' => 'success',
      'data' => $results
    ]);
  }

  /**
   * Get trending / suggested search topics and hashtags from server.
   *
   * @param  \Illuminate\Http\Request  $request
   * @return \Illuminate\Http\JsonResponse
   */
  public function suggestions(Request $request)
  {
    $q = trim((string)$request->query('q', ''));
    $cleanQ = ltrim($q, '#');

    // Fetch top hashtags sorted by topic count
    $query = Hashtag::withCount('topics')
      ->having('topics_count', '>', 0)
      ->orderByDesc('topics_count');

    if ($cleanQ !== '') {
      $query->where('tag', 'like', "%{$cleanQ}%");
    }

    $trendingHashtags = $query->limit(8)->get(['id', 'tag']);

    $tags = [];
    foreach ($trendingHashtags as $ht) {
      $tags[] = [
        'label' => $ht->tag,
        'icon' => 'pricetag-outline',
        'type' => 'hashtag',
      ];
    }

    // Default curated suggestions if database has few hashtags
    $fallbackTags = [
      ['label' => 'thptchuyenbienhoa', 'icon' => 'sparkles-outline', 'type' => 'hashtag'],
      ['label' => 'hoatdongdoan', 'icon' => 'megaphone-outline', 'type' => 'hashtag'],
      ['label' => 'hoctap', 'icon' => 'book-outline', 'type' => 'hashtag'],
      ['label' => 'caulacbo', 'icon' => 'people-outline', 'type' => 'hashtag'],
      ['label' => 'thptqg', 'icon' => 'school-outline', 'type' => 'hashtag'],
      ['label' => 'tamchuyen', 'icon' => 'chatbubbles-outline', 'type' => 'hashtag'],
    ];

    if ($cleanQ !== '') {
      $fallbackTags = array_values(array_filter($fallbackTags, function ($fb) use ($cleanQ) {
        return stripos($fb['label'], $cleanQ) !== false;
      }));
    }

    $existingLabels = array_column($tags, 'label');
    foreach ($fallbackTags as $fb) {
      if (!in_array($fb['label'], $existingLabels, true) && count($tags) < 8) {
        $tags[] = $fb;
      }
    }

    return response()->json([
      'status' => 'success',
      'data' => [
        'topics' => $tags,
      ]
    ]);
  }

  /**
   * Search for users by username, profile name, or bio.
   *
   * @param  string  $query
   * @param  int  $limit
   * @return \Illuminate\Support\Collection
   */
  private function searchUsers($query, $limit)
  {
    return AuthAccount::where('is_ai', false)
      ->notBlockedWithViewer()
      ->where(function ($q) use ($query) {
        $q->where('username', 'LIKE', "%{$query}%")
          ->orWhereHas('profile', function ($q) use ($query) {
            $q->where('profile_name', 'LIKE', "%{$query}%")
              ->orWhere('bio', 'LIKE', "%{$query}%");
          });
      })
      ->with(['profile'])
      ->limit($limit)
      ->get()
      ->map(function ($user) {
        return [
          'id' => $user->id,
          'username' => $user->username,
          'profile_name' => $user->profile->profile_name ?? $user->username,
          'profile_theme' => ProfileThemeService::forAuthor($user),
          'verified' => ($user->profile->verified ?? null) == 1,
          'bio' => $user->profile->bio ?? null,
        ];
      });
  }

  /**
   * Search for posts by title or description.
   *
   * @param  string  $query
   * @param  int  $limit
   * @return \Illuminate\Support\Collection
   */
  private function searchPosts($query, $limit)
  {
    return Topic::where(function ($q) use ($query) {
      $q->where('title', 'LIKE', "%{$query}%")
        ->orWhere('description', 'LIKE', "%{$query}%");
    })
      ->visibleToCurrentUser()
      ->notFromBlockedUsers()
      ->where('hidden', 0)
      ->with(['user.profile', 'cdnUserContent'])
      ->orderBy('created_at', 'desc')
      ->limit($limit)
      ->get()
      ->map(fn ($post) => $this->formatPostForSearch($post));
  }

  /**
   * Search for posts tagged with a specific hashtag.
   *
   * @param  string  $query
   * @param  int  $limit
   * @return array{posts: \Illuminate\Support\Collection, hashtag: string}
   */
  private function searchByHashtag($query, $limit)
  {
    $normalizedTag = mb_strtolower(ltrim(trim($query), '#'));

    $hashtag = Hashtag::where('tag', $normalizedTag)->first();

    $posts = $hashtag
      ? Topic::whereHas('hashtags', function ($q) use ($hashtag) {
        $q->where('cyo_hashtags.id', $hashtag->id);
      })
        ->visibleToCurrentUser()
        ->notFromBlockedUsers()
        ->where('hidden', 0)
        ->with(['user.profile', 'cdnUserContent'])
        ->orderBy('created_at', 'desc')
        ->limit($limit)
        ->get()
        ->map(fn ($post) => $this->formatPostForSearch($post))
      : collect();

    return [
      'posts' => $posts,
      'hashtag' => $normalizedTag,
    ];
  }

  /**
   * Format a topic into the shape used by all search result lists.
   *
   * @param  \App\Models\Topic  $post
   * @return array
   */
  private function formatPostForSearch($post)
  {
    return [
      'id' => $post->id,
      'title' => $post->title,
      'content_preview' => Str::limit(strip_tags($post->content), 150),
      'image_urls' => $post->getImageUrls()->map(function ($content) {
        return ImageVariantService::urlForPath($content->file_path);
      })->all(),
      'created_at' => $post->created_at->diffForHumans(),
      'is_edited' => $post->is_edited,
      'is_ai_generated' => (bool) $post->is_ai_generated,
      // An anonymous post names nobody here either (same shape the feed uses).
      'author' => $post->anonymous ? [
        'id' => null,
        'username' => 'Ẩn danh',
        'profile_name' => 'Người dùng ẩn danh',
        'profile_theme' => null,
        'verified' => false,
      ] : [
        'id' => $post->user->id,
        'username' => $post->user->username,
        'profile_name' => $post->user->profile->profile_name ?? $post->user->username,
        'profile_theme' => ProfileThemeService::forAuthor($post->user),
        'verified' => ($post->user->profile->verified ?? null) == 1,
      ],
      'anonymous' => (bool) $post->anonymous,
      'stats' => [
        'views' => $post->views_count,
        'comments' => $post->comments_count,
        'likes' => $post->likes_count
      ]
    ];
  }
}
