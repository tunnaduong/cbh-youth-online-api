<?php

namespace App\Http\Controllers;

use App\Models\AuthAccount;
use App\Models\AuthEmailVerificationCode;
use App\Models\Follower;
use App\Models\TopicComment;
use App\Models\TopicVote;
use App\Models\UserContent;
use App\Models\UserSavedTopic;
use App\Services\MentionService;
use App\Services\NotificationService;
use App\Services\ProfileThemeService;
use App\Services\ImageVariantService;
use App\Notifications\VerifyEmail;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Intervention\Image\Facades\Image;

/**
 * Handles user-related actions such as retrieving profiles, avatars, and activity status.
 */
class UserController extends Controller
{
  /**
   * Get the avatar for a specific user.
   *
   * @param  string  $username
   * @return \Symfony\Component\HttpFoundation\BinaryFileResponse|\Illuminate\Http\JsonResponse|\Illuminate\Http\RedirectResponse
   */
  public function getAvatar(Request $request, $username, ImageVariantService $images)
  {
    try {
      // Retrieve user by username
      $user = AuthAccount::where('username', $username)->firstOrFail();

      // Retrieve the user's profile and get the profile_picture and oauth_profile_picture fields
      $userProfile = $user->profile;

      if ($userProfile) {
        // Check if profile_picture is set
        if ($userProfile->profile_picture) {
          // Retrieve the content using profile_picture (which holds the id in cyo_cdn_user_content)
          $userContent = UserContent::find($userProfile->profile_picture);

          if ($userContent) {
            // Get the full path to the image
            $imagePath = storage_path('app/public/' . $userContent->file_path);

            // Check if the file exists
            if (file_exists($imagePath)) {
              return $images->respond($userContent->file_path, (string) $request->query('size', 'full'), 14400, (string) $request->query('format', 'original'), (string) $request->header('Accept', '*/*'));
            }

            return response()->json(['message' => 'Ảnh không tồn tại.'], 404);
          }

          return response()->json(['message' => 'Không tìm thấy avatar nào cho người dùng này.'], 404);
        }

        // Check if oauth_profile_picture is set
        if ($userProfile->oauth_profile_picture) {
          return redirect($userProfile->oauth_profile_picture);  // Redirect to the external URL
        }
      }

      // Return the placeholder image if no avatar is found
      return $images->respond('avatars/placeholder-user.jpg', (string) $request->query('size', 'full'), 14400, (string) $request->query('format', 'original'), (string) $request->header('Accept', '*/*'));
    } catch (ModelNotFoundException $e) {
      return response()->json(['message' => 'Không tìm thấy người dùng.'], 404);
    }
  }

  /**
   * Get the cover photo for a specific user.
   */
  public function getCoverPhoto(Request $request, $username, ImageVariantService $images)
  {
    try {
      $user = AuthAccount::where('username', $username)->firstOrFail();
      $userProfile = $user->profile;

      if ($userProfile && $userProfile->cover_photo) {
        $userContent = UserContent::find($userProfile->cover_photo);

        if ($userContent) {
          $imagePath = storage_path('app/public/' . $userContent->file_path);

          if (file_exists($imagePath)) {
            return $images->respond($userContent->file_path, (string) $request->query('size', 'full'), 14400, (string) $request->query('format', 'original'), (string) $request->header('Accept', '*/*'));
          }

          return response()->json(['message' => 'Ảnh không tồn tại.'], 404);
        }
      }

      return response()->json(['message' => 'Người dùng chưa có ảnh bìa.'], 404);
    } catch (ModelNotFoundException $e) {
      return response()->json(['message' => 'Không tìm thấy người dùng.'], 404);
    }
  }

  /**
   * Update the cover photo for a specific user.
   */
  public function updateCoverPhoto(Request $request, $username)
  {
    $authenticatedUser = Auth::user();

    if ($authenticatedUser->username !== $username) {
      return response()->json(['message' => 'Bạn không có quyền thay đổi ảnh bìa của người khác.'], 403);
    }

    $request->validate([
      'cover_photo' => 'required|mimes:jpg,jpeg,png,bmp,gif,webp,heic,heif|max:10240',
    ]);

    $user = AuthAccount::where('username', $username)->firstOrFail();

    if ($request->hasFile('cover_photo')) {
      $file = $request->file('cover_photo');

      if (\App\Services\HeicImageConverter::isHeic($file)) {
        $converted = \App\Services\HeicImageConverter::convertAndStore($file, 'covers');
        if ($converted === null) {
          return response()->json(['message' => 'Không thể xử lý ảnh HEIC này, vui lòng thử ảnh khác.'], 422);
        }
        $fileName = $converted['file_name'];
        $filePath = $converted['path'];
        $fileType = $converted['mime'];
        $fileSize = $converted['size'];
      } else {
        $fileName = time() . '_cover_' . $file->getClientOriginalName();

        // Stored as-is, uncompressed — cover photos should keep their original quality.
        $filePath = $file->storeAs('covers', $fileName, 'public');
        $fileType = $file->getClientMimeType();
        $fileSize = Storage::disk('public')->size($filePath);
      }

      $userContent = UserContent::create([
        'user_id' => $user->id,
        'file_name' => $fileName,
        'file_path' => $filePath,
        'file_type' => $fileType,
        'file_size' => $fileSize,
      ]);

      $user->load('profile');

      if (!$user->profile) {
        return response()->json(['message' => 'Trang cá nhân người dùng không tồn tại.'], 404);
      }

      $user->profile->cover_photo = $userContent->id;
      $user->profile->save();

      return response()->json([
        'message' => 'Cập nhật ảnh bìa thành công.',
        'cover_photo_url' => $user->coverUrl(),
        'cover_photo_id' => $userContent->id,
      ], 200);
    }

    return response()->json(['message' => 'Không có file nào được upload.'], 400);
  }

  /**
   * Update the avatar for a specific user.
   *
   * @param  \Illuminate\Http\Request  $request
   * @param  string  $username
   * @return \Illuminate\Http\JsonResponse
   */
  public function updateAvatar(Request $request, $username)
  {
    // Get the authenticated user
    $authenticatedUser = Auth::user();

    // Check if the logged-in user's username matches the requested username
    if ($authenticatedUser->username !== $username) {
      return response()->json(['message' => 'Bạn không có quyền thay đổi avatar của người khác.'], 403);
    }

    // Validate the incoming request
    $request->validate([
      'avatar' => 'required|mimes:jpeg,png,jpg,gif,heic,heif|max:10240',  // Validate the file type and size
    ]);

    // Retrieve the user by username
    $user = AuthAccount::where('username', $username)->firstOrFail();

    // Handle the file upload
    if ($request->hasFile('avatar')) {
      // Get the uploaded file
      $file = $request->file('avatar');

      // Member tier perk (Discord's animated avatar): keep a GIF avatar
      // animated. GD can't resize an animated GIF without dropping its
      // frames, so the original is stored untouched instead - hence the
      // tighter size limit and the near-square requirement.
      if ($file->getMimeType() === 'image/gif' && ProfileThemeService::canUseAnimatedAvatar($user)) {
        $stored = $this->storeAnimatedAvatar($file);
        if ($stored instanceof \Illuminate\Http\JsonResponse) {
          return $stored;
        }
        [$filePath, $fileName, $fileType] = $stored;
      } else {
        // HEIC/HEIF can't be read by Intervention's GD/Imagick driver directly
        // on most setups, so convert to JPEG first and crop/resize that instead.
        if (\App\Services\HeicImageConverter::isHeic($file)) {
          $converted = \App\Services\HeicImageConverter::convertAndStore($file, 'avatars_tmp_heic');
          if ($converted === null) {
            return response()->json(['message' => 'Không thể xử lý ảnh HEIC này, vui lòng thử ảnh khác.'], 422);
          }
          $sourcePath = Storage::disk('public')->path($converted['path']);
          $fileName = $converted['file_name'];
        } else {
          $sourcePath = $file->getRealPath();
          // Generate a unique filename
          $fileName = time() . '_' . $file->getClientOriginalName();
        }

        // Avatars only ever render small (list rows, comments, headers) - the
        // uploaded original (which can be several MB, especially straight off
        // a phone camera) was being stored close to as-is (a 500x500 crop with
        // no explicit re-encode quality), so every avatar request/CDN copy paid
        // for that weight for no visible benefit. 156x156 covers every place
        // this app actually displays an avatar, and re-encoding to JPEG at a
        // sane quality (rather than preserving the original PNG/GIF/etc)
        // avoids also carrying over an uncompressed source format.
        // Always re-encoded to JPEG below regardless of the upload's original
        // extension, so normalize the stored filename/type to match - the
        // Content-Type getAvatar() serves has to agree with the actual bytes.
        $fileName = preg_replace('/\.\w+$/', '', $fileName) . '.jpg';
        $fileType = 'image/jpeg';

        // Use Intervention Image to crop and resize to a 1:1 ratio
        $image = Image::make($sourcePath);
        $size = min($image->width(), $image->height());  // Get the smallest dimension
        $image->crop($size, $size)->resize(156, 156);  // Crop and resize to 156x156 pixels - the only size avatars render at

        // Define the file path
        $filePath = 'avatars/' . $fileName;

        // Save the cropped image to the public disk, re-encoded as JPEG at
        // quality 82 - well above visible artifacting at this size, and a
        // fraction of the weight of the untouched original.
        Storage::disk('public')->put($filePath, (string) $image->encode('jpg', 82));

        // Clean up the temporary HEIC->JPEG intermediate file, if any.
        if (isset($converted)) {
          Storage::disk('public')->delete($converted['path']);
        }
      }

      // Update or create the user content record for the avatar
      $userContent = UserContent::create([
        'user_id' => $user->id,
        'file_name' => $fileName,
        'file_path' => $filePath,
        'file_type' => $fileType,
        'file_size' => Storage::disk('public')->size($filePath),
      ]);

      // Ensure the profile relationship is loaded
      $user->load('profile');

      // Check if the profile exists
      if ($user->profile) {
        $user->profile->profile_picture = $userContent->id;
        $user->profile->save();
      } else {
        // Handle the case where the profile does not exist
        return response()->json(['message' => 'Trang cá nhân người dùng không tồn tại.'], 404);
      }

      return response()->json([
        'message' => 'Cập nhật avatar thành công.',
        'avatar' => Storage::url($filePath),  // Return the file path or URL
        'user_id' => $user->id,
        'profile_picture_id' => $userContent->id,
        'profile_picture' => $user->profile->profile_picture,
      ], 200);
    }

    return response()->json(['message' => 'Không có file nào được upload.'], 400);
  }

  /**
   * Store an uploaded GIF avatar as-is so it stays animated.
   *
   * @return array{0: string, 1: string, 2: string}|\Illuminate\Http\JsonResponse
   *   [file path, file name, mime type], or a 422 response
   */
  private function storeAnimatedAvatar($file)
  {
    if ($file->getSize() > 5 * 1024 * 1024) {
      return response()->json(['message' => 'Ảnh GIF động tối đa 5MB.'], 422);
    }

    // Avatars render as circles everywhere, and without re-encoding there is
    // no crop - a wide or tall GIF would be squashed.
    $size = @getimagesize($file->getRealPath());
    if (!$size || $size[1] === 0 || abs($size[0] / $size[1] - 1) > 0.1) {
      return response()->json(['message' => 'Ảnh GIF động cần có dạng hình vuông.'], 422);
    }

    $fileName = time() . '_' . Str::random(8) . '.gif';
    Storage::disk('public')->putFileAs('avatars', $file, $fileName);

    return ['avatars/' . $fileName, $fileName, 'image/gif'];
  }

  /**
   * Resolve @mention tokens in a post's content to {username, user_id} pairs,
   * so the frontend can tell a real mention from plain "@text" that happens
   * to look like one (and only link/bold the real ones).
   *
   * @param  string|null  $text
   * @return array
   */
  private function resolvePostMentions(?string $text): array
  {
    if (!$text) {
      return [];
    }

    $usernames = NotificationService::parseMentions($text);
    if (empty($usernames)) {
      return [];
    }

    return AuthAccount::whereIn('username', $usernames)
      ->where('is_ai', false)
      ->select('id', 'username')
      ->get()
      ->map(fn($u) => ['username' => $u->username, 'user_id' => $u->id])
      ->all();
  }

  private function roundToNearestFive($count)
  {
    if ($count <= 5) {
      // If count is less than or equal to 5, format it with leading zero
      return str_pad($count, 2, '0', STR_PAD_LEFT);
    } else {
      // Round down to the nearest multiple of 5 and pad to 2 digits
      return str_pad(floor($count / 5) * 5, 2, '0', STR_PAD_LEFT);
    }
  }

  /**
   * Get the profile for a specific user.
   *
   * @param  string  $username
   * @return \Illuminate\Http\JsonResponse
   */
  public function getCurrentPoints(Request $request)
  {
    $user = $request->user();

    if (!$user) {
      return response()->json(['message' => 'Bạn chưa đăng nhập'], 401);
    }

    $userPoints = $user->getPoints();
    // Admins are left out of the ranking, so they have no place in it:
    // counting "members with more points" told an admin with the most
    // points that they were #1. null = not ranked (the clients then show
    // the points without a rank).
    $rank = $user->isStaff()
      ? null
      : AuthAccount::notStaff()
      ->where('points', '>', $userPoints)
      ->count() + 1;

    return response()->json([
      'id' => $user->id,
      'username' => $user->username,
      'profile_name' => $user->profile->profile_name ?? null,
      'current_points' => $userPoints,
      'total_points' => $userPoints,
      'rank' => $rank,
      'stats' => [
        'activity_points' => $userPoints,
      ],
    ]);
  }

  /**
   * Resolve a username to an account the current viewer is allowed to see.
   * A user blocked either way is reported as missing (404), exactly like a
   * username that doesn't exist, so the block can't be probed.
   */
  private function findVisibleUserOrFail(string $username): AuthAccount
  {
    $user = AuthAccount::where('username', $username)->first();

    if (!$user || $user->isBlockedWithViewer()) {
      abort(404, 'Không tìm thấy người dùng.');
    }

    return $user;
  }

  public function getProfile($username)
  {
    // Find the user by username
    $user = AuthAccount::where('username', $username)
      ->with(['profile', 'followers.follower', 'following.followed', 'posts.votes', 'posts.comments'])  // Eager load relationships
      ->withCount(['followers', 'following', 'posts'])  // Count followers, following, and posts
      ->first();

    // A blocked user (either direction) is indistinguishable from a
    // non-existent one: same 404, same message.
    if (!$user || $user->isBlockedWithViewer()) {
      return response()->json(['message' => 'Không tìm thấy người dùng.'], 404);
    }

    // Total likes = upvotes across the posts the viewer can actually see on
    // this profile - the same set getUserLikes() lists, so tapping the
    // "likes" stat shows exactly the posts that add up to this number.
    $totalLikesCount = TopicVote::whereIn(
      'topic_id',
      $this->likedPostsBaseQuery($user)->select('cyo_topics.id')
    )->where('vote_value', 1)->count();

    // Calculate activity points
    // Get activity points directly from database
    $activityPoints = $user->getPoints();

    // Anyone blocked either way relative to the viewer is dropped from the
    // follower/following lists (and the counts below) so they don't leak
    // through someone else's profile.
    $hiddenIds = \App\Support\UserBlocks::eitherWayIdsForViewer();

    // Transform followers
    $followers = $user->followers
      ->filter(fn($follower) => $follower->follower && !in_array((int) $follower->follower->id, $hiddenIds, true))
      ->values()
      ->map(function ($follower) {
        $response = [
          'id' => $follower->follower->id,
          'username' => $follower->follower->username,
          'profile_name' => $follower->follower->profile->profile_name ?? null,
          'profile_picture' => $follower->follower->avatarUrl(),
          'profile_theme' => ProfileThemeService::forAuthor($follower->follower),
          'verified' => ($follower->follower->profile->verified ?? null) == 1,
        ];

        if (auth()->check()) {
          // Check if the authenticated user is following this follower
          $response['isFollowed'] = Follower::where('follower_id', auth()->id())
            ->where('followed_id', $follower->follower->id)
            ->exists();

          // If the follower is the current user, then isFollowed is true
          if ($follower->follower->id == auth()->id()) {
            $response['isFollowed'] = true;
          }
        }

        return $response;
      });

    // Transform following
    $following = $user->following
      ->filter(fn($followed) => $followed->followed && !in_array((int) $followed->followed->id, $hiddenIds, true))
      ->values()
      ->map(function ($followed) {
        $response = [
          'id' => $followed->followed->id,
          'username' => $followed->followed->username,
          'profile_name' => $followed->followed->profile->profile_name ?? null,
          'profile_picture' => $followed->followed->avatarUrl(),
          'profile_theme' => ProfileThemeService::forAuthor($followed->followed),
          'verified' => ($followed->followed->profile->verified ?? null) == 1,
          'isFollowed' => false,  // Default to false
        ];

        if (auth()->check()) {
          // Check if the authenticated user is following this followed user
          $isFollowing = Follower::where('follower_id', auth()->id())
            ->where('followed_id', $followed->followed->id)
            ->exists();

          $response['isFollowed'] = $isFollowing;
        }

        return $response;
      });

    // Transform recent posts - only show anonymous posts to the owner
    $isOwnProfile = auth()->check() && auth()->id() === $user->id;

    $recentPostsQuery = $user->posts()
      ->visibleToCurrentUser()  // public / own / followers-only when the viewer follows the author
      ->latest()
      ->withCount(['comments', 'views', 'votes']);

    // Hide anonymous posts if not viewing own profile
    if (!$isOwnProfile) {
      $recentPostsQuery->where('anonymous', false);
    }

    // Only the 5 newest posts as a preview - the profile's "posts" tab/section
    // fetches the full, paginated list from getUserPosts() below instead.
    $recentPosts = $recentPostsQuery->take(5)->get()->map(fn($post) => $this->transformProfilePost($post));

    // Check if the user is online
    $isOnline = $user->last_activity > now()->subMinutes(5);

    // Respect the profile owner's own "hide email" choice AND require
    // authentication before returning email/birthday/gender PII so
    // unauthenticated scraping cannot harvest personal fields.
    $isAuthenticatedViewer = auth()->check();
    $visibleEmail = ($isOwnProfile || ($isAuthenticatedViewer && !($user->profile->hide_email ?? false)))
      ? $user->email
      : null;

    // Adjust posts_count if not viewing own profile - exclude anonymous and non-visible posts from count
    $displayedPostsCount = $user->posts_count;
    if (!$isOwnProfile) {
      $displayedPostsCount = $user->posts()
        ->visibleToCurrentUser()
        ->where('anonymous', false)
        ->count();
    }

    // Return the user data, including the profile data, stats, followers, and following
    return response()->json([
      'id' => $user->id,
      'username' => $user->username,
      'email' => $visibleEmail,
      'created_at' => $user->created_at,
      'updated_at' => $user->updated_at,
      'profile' => [
        'profile_name' => $user->profile->profile_name ?? null,
        'profile_picture' => $user->avatarUrl(),
        'cover_photo_url' => $user->profile->cover_photo ? $user->coverUrl() : null,
        'bio' => $user->profile->bio ?? null,
        'birthday' => $isAuthenticatedViewer && $user->profile->birthday ? Carbon::parse($user->profile->birthday)->locale('vi')->format('d \T\h\á\n\g m Y') : null,
        'birthday_raw' => $isAuthenticatedViewer ? ($user->profile->birthday ?? null) : null,
        'gender' => $isAuthenticatedViewer ? ($user->profile->gender ?? null) : null,
        'location' => $user->profile->location ?? null,
        'class_name' => $user->profile->class_name ?? null,
        'email' => $visibleEmail,
        'hide_email' => $isOwnProfile ? (bool) ($user->profile->hide_email ?? false) : null,
        'verified' => $user->profile->verified == 1 ? true : false,
        'role' => $user->role ?? null,
        // Yoyo AI's account: clients draw an [AI] badge after its name.
        'is_ai' => (bool) $user->is_ai,
        'last_username_change' => $user->profile->last_username_change ?? null,
        'joined_at' => $user->created_at->translatedFormat('\T\h\á\n\g m Y'),
        'theme' => ProfileThemeService::forDisplay($user),
        'theme_editor' => $isOwnProfile ? ProfileThemeService::editorState($user) : null,
      ],
      'stats' => [
        'followers' => $followers->count(),
        'following' => $following->count(),
        'posts' => $displayedPostsCount,
        'total_likes_count' => $totalLikesCount,
        'activity_points' => $activityPoints,
        'is_online' => $isOnline,
        'last_activity' => $user->last_activity,
      ],
      'member_tier' => $user->getMemberTier(),
      'points_milestones' => $this->getPointsMilestones($user),
      'followers' => $followers,
      'following' => $following,
      'recent_posts' => $recentPosts,
    ]);
  }

  /**
   * The date each member tier was first reached - see PointsService::milestonesFor().
   */
  private function getPointsMilestones(\App\Models\AuthAccount $user): array
  {
    return \App\Services\PointsService::milestonesFor($user);
  }

  /**
   * Shared transform used by both the "recent posts" preview on getProfile()
   * and the full paginated list in getUserPosts().
   */
  private function transformProfilePost($post)
  {
    return [
      'id' => $post->id,
      'title' => $post->title,
      'content' => $post->content_html,
      'image_urls' => $post->getImageUrls()->map(function ($content) {
        return ImageVariantService::urlForPath($content->file_path);
      })->all(),
      'video_urls' => $post->getVideos()->map(function ($content) {
        return config('app.url') . Storage::url($content->file_path);
      })->all(),
      'time' => $post->created_at->diffForHumans(),
      'is_edited' => $post->is_edited,
      'comments' => $this->roundToNearestFive($post->comments_count),
      'views' => $post->views_count ?? 0,
      'votes' => \App\Support\UserBlocks::withoutBlockedUsers($post->votes)->map(function ($vote) {
        return [
          'username' => $vote->user->username,
          'vote_value' => $vote->vote_value,
          'created_at' => $vote->created_at,
          'updated_at' => $vote->updated_at,
        ];
      }),
      'mentions' => $this->resolvePostMentions($post->content),
      'author' => $post->anonymous ? [
        'id' => null,
        'username' => 'Ẩn danh',
        'profile_name' => 'Người dùng ẩn danh',
        'verified' => false,
      ] : [
        'id' => $post->author->id,
        'username' => $post->author->username,
        'profile_name' => $post->author->profile->profile_name ?? null,
        'profile_theme' => ProfileThemeService::forAuthor($post->author),
        'verified' => $post->author->profile->verified == 1 ? true : false,
      ],
      'anonymous' => $post->anonymous,
      'is_ai_generated' => (bool) $post->is_ai_generated,
      // Only ever true for the author's own profile - getUserPosts() filters
      // archived posts out for everyone else.
      'archived' => (bool) $post->hidden,
      'saved' => auth()->check() ? UserSavedTopic::where('user_id', auth()->id())->where('topic_id', $post->id)->exists() : false,
    ];
  }

  /**
   * Get a user's posts, fully paginated (unlike getProfile()'s 5-post
   * "recent posts" preview) - powers the profile's "posts" tab/section.
   *
   * @param  string  $username
   * @return \Illuminate\Http\JsonResponse
   */
  public function getUserPosts(Request $request, $username)
  {
    $user = $this->findVisibleUserOrFail($username);
    $isOwnProfile = auth()->check() && auth()->id() === $user->id;

    $postsQuery = $user->posts()
      ->visibleToCurrentUser()
      ->latest()
      ->withCount(['comments', 'views', 'votes']);

    if (!$isOwnProfile) {
      $postsQuery->where('anonymous', false);
      // Archived posts (`hidden` = 1) stay on the author's own profile so they
      // can restore them from there, but nobody else sees them.
      $postsQuery->where('hidden', 0);
    }

    $perPage = min((int) $request->input('per_page', 10), 30);
    $posts = $postsQuery->paginate($perPage);

    return response()->json([
      'data' => $posts->getCollection()->map(fn($post) => $this->transformProfilePost($post))->values(),
      'current_page' => $posts->currentPage(),
      'last_page' => $posts->lastPage(),
      'has_more' => $posts->hasMorePages(),
      'total' => $posts->total(),
    ]);
  }

  /**
   * Posts on this profile that the viewer may see - the same visibility
   * rules as getUserPosts(): the author sees everything (anonymous and
   * archived included), everyone else only public-identity, non-archived
   * posts. Shared by getUserLikes() and the profile's total-likes stat.
   */
  private function likedPostsBaseQuery(AuthAccount $user)
  {
    $isOwnProfile = auth()->check() && auth()->id() === $user->id;

    $query = $user->posts()->visibleToCurrentUser();

    if (!$isOwnProfile) {
      $query->where('anonymous', false)->where('hidden', 0);
    }

    return $query;
  }

  /**
   * The posts that make up a profile's "likes" total - every post of theirs
   * with at least one upvote - paginated and sortable, for the tab that
   * opens when the "likes" stat on the profile is tapped.
   *
   * ?sort=newest (default) | oldest | most_liked | least_liked
   *
   * @param  \Illuminate\Http\Request  $request
   * @param  string  $username
   * @return \Illuminate\Http\JsonResponse
   */
  public function getUserLikes(Request $request, $username)
  {
    $user = $this->findVisibleUserOrFail($username);

    $sort = (string) $request->input('sort', 'newest');
    if (!in_array($sort, ['newest', 'oldest', 'most_liked', 'least_liked'], true)) {
      $sort = 'newest';
    }

    $postsQuery = $this->likedPostsBaseQuery($user)
      ->withCount([
        'comments',
        'views',
        'votes',
        'votes as likes_count' => fn($q) => $q->where('vote_value', 1),
      ])
      ->having('likes_count', '>', 0);

    switch ($sort) {
      case 'oldest':
        $postsQuery->orderBy('cyo_topics.created_at', 'asc');
        break;
      case 'most_liked':
        $postsQuery->orderByDesc('likes_count')->orderByDesc('cyo_topics.created_at');
        break;
      case 'least_liked':
        $postsQuery->orderBy('likes_count', 'asc')->orderByDesc('cyo_topics.created_at');
        break;
      default:
        $postsQuery->orderByDesc('cyo_topics.created_at');
    }

    $perPage = min((int) $request->input('per_page', 10), 30);
    $posts = $postsQuery->paginate($perPage);

    $totalLikes = TopicVote::whereIn(
      'topic_id',
      $this->likedPostsBaseQuery($user)->select('cyo_topics.id')
    )->where('vote_value', 1)->count();

    return response()->json([
      'data' => $posts->getCollection()->map(function ($post) {
        $data = $this->transformProfilePost($post);
        $data['likes_count'] = (int) $post->likes_count;
        return $data;
      })->values(),
      'sort' => $sort,
      'total_likes' => $totalLikes,
      'current_page' => $posts->currentPage(),
      'last_page' => $posts->lastPage(),
      'has_more' => $posts->hasMorePages(),
      'total' => $posts->total(),
    ]);
  }

  /**
   * Flat photo gallery for a profile: every image from that user's posts,
   * newest post first, in each post's own image order.
   *
   * Paginated over the flattened photo list rather than over posts, since one
   * post can hold several images - the candidate pool of posts is capped so a
   * very prolific account doesn't turn this into an unbounded query.
   *
   * @param  \Illuminate\Http\Request  $request
   * @param  string  $username
   * @return \Illuminate\Http\JsonResponse
   */
  public function getUserPhotos(Request $request, $username)
  {
    $user = $this->findVisibleUserOrFail($username);
    $isOwnProfile = auth()->check() && auth()->id() === $user->id;

    $type = $request->input('type', 'photo');
    $isVideo = $type === 'video';
    $field = $isVideo ? 'cdn_video_id' : 'cdn_image_id';

    $postsQuery = $user->posts()
      ->visibleToCurrentUser()
      ->whereNotNull($field)
      ->where($field, '!=', '')
      ->latest();

    if (!$isOwnProfile) {
      $postsQuery->where('anonymous', false)->where('hidden', 0);
    }

    $posts = $postsQuery->limit(200)->get(['id', 'title', 'anonymous', $field, 'created_at']);

    // Collect every media id first and resolve them in one query
    $idsByPost = [];
    $allIds = [];
    foreach ($posts as $post) {
      $ids = array_values(array_filter(explode(',', (string) $post->{$field})));
      $idsByPost[$post->id] = $ids;
      $allIds = array_merge($allIds, $ids);
    }

    $contents = empty($allIds)
      ? collect()
      : UserContent::whereIn('id', $allIds)->get()->keyBy('id');

    $items = [];
    foreach ($posts as $post) {
      foreach ($idsByPost[$post->id] as $mediaId) {
        $content = $contents->get($mediaId);
        if (!$content) {
          continue;
        }

        $items[] = [
          'id' => $content->id,
          'url' => ImageVariantService::urlForPath($content->file_path),
          'post_id' => $post->id,
          'post_title' => $post->title,
          'post_anonymous' => (bool) $post->anonymous,
          'created_at' => $post->created_at ? $post->created_at->toISOString() : null,
        ];
      }
    }

    $perPage = min(max((int) $request->input('per_page', 12), 1), 60);
    $page = max(1, (int) $request->input('page', 1));
    $total = count($items);

    return response()->json([
      'data' => array_slice($items, ($page - 1) * $perPage, $perPage),
      'total' => $total,
      'current_page' => $page,
      'per_page' => $perPage,
      'has_more' => ($page * $perPage) < $total,
    ]);
  }

  /**
   * Return every video uploaded across a user's visible posts.
   *
   * @param  \Illuminate\Http\Request  $request
   * @param  string  $username
   * @return \Illuminate\Http\JsonResponse
   */
  public function getUserVideos(Request $request, $username)
  {
    $user = $this->findVisibleUserOrFail($username);
    $isOwnProfile = auth()->check() && auth()->id() === $user->id;

    $postsQuery = $user->posts()
      ->visibleToCurrentUser()
      ->whereNotNull('cdn_video_id')
      ->where('cdn_video_id', '!=', '')
      ->latest();

    if (!$isOwnProfile) {
      $postsQuery->where('anonymous', false)->where('hidden', 0);
    }

    $posts = $postsQuery->limit(200)->get(['id', 'title', 'anonymous', 'cdn_video_id', 'created_at']);

    $idsByPost = [];
    $allIds = [];
    foreach ($posts as $post) {
      $ids = array_values(array_filter(explode(',', (string) $post->cdn_video_id)));
      $idsByPost[$post->id] = $ids;
      $allIds = array_merge($allIds, $ids);
    }

    $contents = empty($allIds)
      ? collect()
      : UserContent::whereIn('id', $allIds)->get()->keyBy('id');

    $videos = [];
    foreach ($posts as $post) {
      foreach ($idsByPost[$post->id] as $videoId) {
        $content = $contents->get($videoId);
        if (!$content) {
          continue;
        }

        $videos[] = [
          'id' => $content->id,
          'url' => config('app.url') . Storage::url($content->file_path),
          'post_id' => $post->id,
          'post_title' => $post->title,
          'post_anonymous' => (bool) $post->anonymous,
          'created_at' => $post->created_at ? $post->created_at->toISOString() : null,
        ];
      }
    }

    $perPage = min(max((int) $request->input('per_page', 12), 1), 60);
    $page = max(1, (int) $request->input('page', 1));
    $total = count($videos);

    return response()->json([
      'data' => array_slice($videos, ($page - 1) * $perPage, $perPage),
      'total' => $total,
      'current_page' => $page,
      'per_page' => $perPage,
      'has_more' => ($page * $perPage) < $total,
    ]);
  }

  /**
   * Update the profile for the authenticated user.
   *
   * @param  \Illuminate\Http\Request  $request
   * @param  string  $username
   * @return \Illuminate\Http\JsonResponse
   */
  public function updateProfile(Request $request, $username)
  {
    // Get the authenticated user
    $user = Auth::user();

    // Check if the logged-in user's username matches the requested username
    if ($user->username !== $username) {
      return response()->json(['message' => 'Truy cập trái phép.'], 403);
    }

    // Validate incoming profile data
    $validatedData = $request->validate([
      // Account fields (username and email)
      'username' => ['nullable', 'string', 'min:3', 'max:21', 'regex:/^[a-zA-Z0-9_.-]+$/', 'unique:cyo_auth_accounts,username,' . $user->id . ',id', 'not_in:all'],
      'email' => 'nullable|email|max:255|unique:cyo_auth_accounts,email,' . $user->id . ',id',
      // Profile fields
      'profile_name' => 'nullable|string|max:255',
      'profile_picture' => [
        'nullable',
        'integer',
        \Illuminate\Validation\Rule::exists('cyo_cdn_user_content', 'id')->where('user_id', $user->id),
      ],
      'bio' => 'nullable|string',
      'birthday' => 'nullable|date|after:1899-12-31|before:today',
      'gender' => 'nullable|string|in:Male,Female',
      'location' => 'nullable|string|max:255',
      'class_name' => ['nullable', 'string', \Illuminate\Validation\Rule::in(\App\Models\UserProfile::classNames())],
      'hide_email' => 'nullable|boolean',
      ...ProfileThemeService::rules(),
    ]);

    // A new display name with emoji or decorative Unicode needs the Pro
    // tier. Only checked when the name actually changes, so a name set
    // earlier (or while the user had the points) is never rejected.
    if (
      isset($validatedData['profile_name'])
      && $validatedData['profile_name'] !== ($user->profile->profile_name ?? null)
      && ($nameError = ProfileThemeService::nameError($user, $validatedData['profile_name']))
    ) {
      return response()->json([
        'message' => $nameError,
        'errors' => ['profile_name' => [$nameError]],
      ], 422);
    }

    // Profile appearance - resetting it (null) is always allowed, setting it
    // needs the `custom_profile` privilege plus whatever each option requires.
    if (isset($validatedData['profile_theme'])) {
      if (!ProfileThemeService::canCustomize($user)) {
        return response()->json([
          'message' => 'Bạn cần đạt hạng "Thành viên tập sự" để tùy chỉnh giao diện trang cá nhân.',
        ], 403);
      }

      $validatedData['profile_theme'] = ProfileThemeService::normalize($validatedData['profile_theme']);

      $lockedErrors = ProfileThemeService::lockedErrors($user, $validatedData['profile_theme']);
      if (!empty($lockedErrors)) {
        return response()->json([
          'message' => 'Bạn chưa mở khóa tùy chọn giao diện này.',
          'errors' => $lockedErrors,
        ], 422);
      }
    }

    // Track if username or email was changed (will need new token)
    $usernameChanged = false;
    $emailChanged = false;

    // Update username and email in AuthAccount if provided
    if (isset($validatedData['username']) && $validatedData['username'] !== $user->username) {
      $usernameChanged = true;

      // Check if user can change username (must be 30 days since last change)
      $profile = $user->profile;
      $lastUsernameChange = $profile->last_username_change;

      if ($lastUsernameChange) {
        $daysSinceLastChange = now()->diffInDays($lastUsernameChange);
        if ($daysSinceLastChange < 30) {
          $daysRemaining = 30 - $daysSinceLastChange;
          return response()->json([
            'message' => "Bạn chỉ có thể thay đổi tên đăng nhập mỗi 30 ngày một lần. Vui lòng thử lại sau {$daysRemaining} ngày nữa.",
            'errors' => [
              'username' => ["Bạn chỉ có thể thay đổi tên đăng nhập mỗi 30 ngày một lần. Vui lòng thử lại sau {$daysRemaining} ngày nữa."]
            ]
          ], 422);
        }
      }

      // Update username and set last_username_change timestamp
      $oldUsername = $user->username;
      $user->username = $validatedData['username'];
      $user->save();

      // Update profile_username and last_username_change in profile
      $profile->profile_username = $validatedData['username'];
      $profile->last_username_change = now();
      $profile->save();

      // Keep existing @mentions of this user valid across posts, comments, and messages
      MentionService::renameMentions($oldUsername, $validatedData['username']);

      // Remove from validatedData so we don't try to update it in profile
      unset($validatedData['username']);
    }

    if (isset($validatedData['email']) && $validatedData['email'] !== $user->email) {
      $emailChanged = true;

      // Update email
      $user->email = $validatedData['email'];

      // Reset email verification status when email is changed
      $user->email_verified_at = null;
      $user->save();

      // Delete old verification codes for this user
      AuthEmailVerificationCode::where('user_id', $user->id)->delete();

      // Create new verification code
      $verificationCode = Str::random(64);
      AuthEmailVerificationCode::create([
        'user_id' => $user->id,
        'verification_code' => $verificationCode,
        'expires_at' => now()->addHours(24),  // Expires after 24 hours
      ]);

      // Send verification email to the new email address
      $user->notify(new VerifyEmail);

      // Remove from validatedData so we don't try to update it in profile
      unset($validatedData['email']);
    }

    // Update user's profile with remaining fields
    if (!empty($validatedData)) {
      $user->profile->update($validatedData);
    }

    // Create new token if username or email changed (for security, old token should be invalidated)
    $newToken = null;
    if ($usernameChanged || $emailChanged) {
      // Revoke current token
      $request->user()->currentAccessToken()->delete();

      // Create new token
      $newToken = $user->createToken('api-token')->plainTextToken;
    }

    // Prepare response message
    $message = 'Cập nhật trang cá nhân thành công.';

    // If email was changed, add note about verification
    if ($emailChanged) {
      $message .= ' Email xác minh đã được gửi đến địa chỉ email mới. Vui lòng kiểm tra hộp thư và xác minh email để hoàn tất.';
    }

    // Build response
    $response = [
      'message' => $message,
      'user' => [
        'id' => $user->id,
        'username' => $user->username,
        'email' => $user->email,
        'email_verified_at' => $user->email_verified_at,
      ],
      'email_verification_sent' => $emailChanged ? true : false,
    ];

    // Include new token if username or email was changed
    if ($newToken) {
      $response['token'] = $newToken;
      $response['access_token'] = $newToken;  // Also include as access_token for compatibility
    }

    return response()->json($response);
  }

  /**
   * Get the online status of a specific user.
   *
   * @param  string  $username
   * @return \Illuminate\Http\JsonResponse
   */
  public function getOnlineStatus($username)
  {
    // Find the user by username
    $user = AuthAccount::where('username', $username)->first();

    if (!$user || $user->isBlockedWithViewer()) {
      return response()->json(['message' => 'Không tìm thấy người dùng.'], 404);
    }

    // Check if the user is online
    $isOnline = $user->last_activity > now()->subMinutes(5);

    return response()->json(['is_online' => $isOnline, 'last_activity' => $user->last_activity]);
  }

  /**
   * Get the top 8 most active users based on points.
   * Now uses cached points for better performance.
   *
   * @return \Illuminate\Http\JsonResponse
   */
  public function getTop8ActiveUsers()
  {
    try {
      $topUsers = AuthAccount::with(['profile'])
        ->notStaff()  // Exclude admins and teachers
        ->notBlockedWithViewer()
        ->orderByDesc('points')  // Use points for sorting
        ->limit(8)
        ->get()
        ->map(function ($user) {
          return [
            'uid' => $user->id,
            'username' => $user->username,
            'profile_name' => $user->profile->profile_name ?? $user->username,
            'profile_picture' => $user->profile->profile_picture ?? null,
            'oauth_profile_picture' => $user->profile->oauth_profile_picture ?? null,
            'profile_theme' => ProfileThemeService::forAuthor($user),
            'total_points' => $user->getPoints()  // Use points
          ];
        })
        ->values()
        ->toArray();

      return response()->json($topUsers);
    } catch (\Exception $e) {
      \Log::error('Error in getTop8ActiveUsers: ' . $e->getMessage());
      return response()->json(['error' => 'Failed to fetch top users: ' . $e->getMessage()], 500);
    }
  }

  /**
   * Update the last activity timestamp for the authenticated user.
   *
   * @return \Illuminate\Http\JsonResponse
   */
  public function updateLastActivity()
  {
    // Get the authenticated user
    $user = Auth::user();

    // Update the user's last activity
    $user->last_activity = now();
    $user->save();

    return response()->json(['message' => 'Cập nhật trạng thái hoạt động thành công.']);
  }

  /**
   * Delete the authenticated user's account.
   *
   * @param  \Illuminate\Http\Request  $request
   * @return \Illuminate\Http\JsonResponse
   */
  public function deleteAccount(Request $request)
  {
    // Get the authenticated user
    $user = Auth::user();

    // Validate the incoming request
    $validated = $request->validate([
      'password' => 'required|string',
      'confirm_text' => 'required|string|in:XÓA TÀI KHOẢN',
    ]);

    // Verify password
    if (!Hash::check($validated['password'], $user->password)) {
      return response()->json([
        'message' => 'Mật khẩu không chính xác.',
        'errors' => [
          'password' => ['Mật khẩu không chính xác.']
        ]
      ], 422);
    }

    // Revoke all tokens for the user
    $user->tokens()->delete();
    \App\Models\ExpoPushToken::deactivateForUser((int) $user->id);
    \App\Models\NotificationSubscription::removeForUser((int) $user->id);

    // Delete user and related data (cascade deletes should handle related records)
    $user->delete();

    return response()->json([
      'message' => 'Tài khoản đã được xóa thành công.'
    ], 200);
  }
}
