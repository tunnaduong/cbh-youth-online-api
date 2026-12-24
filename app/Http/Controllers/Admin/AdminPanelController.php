<?php

namespace App\Http\Controllers\Admin;

use App\Events\MessageDeleted;
use App\Http\Controllers\Controller;
use App\Jobs\SendAdminBroadcast;
use App\Models\AdminBroadcast;
use App\Models\AdminMessageAccessLog;
use App\Models\AuditLog;
use App\Models\Confession;
use App\Models\Feedback;
use App\Models\ModerationQueue;
use App\Models\StudentVerification;
use App\Models\ViolationReport;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\AuthAccount;
use App\Models\ExpoPushToken;
use App\Models\Notification;
use App\Models\NotificationSubscription;
use App\Models\PendingDeposit;
use App\Models\ShopCategory;
use App\Models\ShopOrder;
use App\Models\ShopProduct;
use App\Models\ShopProductVariant;
use App\Models\StudyMaterial;
use App\Models\Topic;
use App\Models\TopicComment;
use App\Models\UserContent;
use App\Models\UserProfile;
use App\Models\UserReport;
use App\Models\WithdrawalRequest;
use App\Mail\ShopOrderCompletedMail;
use App\Services\HeicImageConverter;
use App\Services\PointsService;
use App\Services\TwoFactorService;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Facades\Image;

/**
 * JSON endpoints backing the Next.js admin panel (/admin).
 * All routes are behind auth:sanctum + role:admin.
 */
class AdminPanelController extends Controller
{
  private function perPage(Request $request): int
  {
    return min(max((int) $request->input('per_page', 20), 1), 100);
  }

  /**
   * Apply a "search" filter over the given columns plus the owner's username.
   */
  private function applySearch($query, Request $request, array $columns, bool $withUser = true)
  {
    $search = trim((string) $request->input('search', ''));
    if ($search === '') {
      return $query;
    }

    return $query->where(function ($q) use ($search, $columns, $withUser) {
      foreach ($columns as $col) {
        $q->orWhere($col, 'like', "%{$search}%");
      }
      if (ctype_digit($search)) {
        $q->orWhere($q->getModel()->getTable() . '.id', (int) $search);
      }
      if ($withUser) {
        $q->orWhereHas('user', fn($u) => $u->where('username', 'like', "%{$search}%"));
      }
    });
  }

  // ---------------------------------------------------------------- Overview

  public function overview()
  {
    return response()->json([
      'users' => AuthAccount::count(),
      'banned_users' => AuthAccount::whereNotNull('banned_at')->count(),
      'topics' => Topic::count(),
      'hidden_topics' => Topic::where('hidden', 1)->count(),
      'comments' => TopicComment::count(),
      'pending_reports' => UserReport::where('status', 'pending')->count(),
      'pending_deposits' => PendingDeposit::where('status', 'pending')->count(),
      'pending_withdrawals' => WithdrawalRequest::where('status', 'pending')->count(),
      'pending_orders' => ShopOrder::where('status', 'pending')->count(),
      'study_materials' => StudyMaterial::count(),
      // One number per sidebar section, so the dashboard can show every
      // area of the panel with its own "needs attention" count.
      'pending_moderation' => ModerationQueue::where('status', 'pending')->count(),
      'pending_violations' => ViolationReport::where('status', 'pending')->count(),
      'new_feedback' => Feedback::where('status', 'new')->count(),
      'pending_confessions' => Confession::where('status', 'pending')->count(),
      'pending_student_verifications' => StudentVerification::where('status', 'pending')->count(),
      'conversations' => Conversation::count(),
      'messages_today' => Message::whereDate('created_at', today())->count(),
      'broadcasts' => AdminBroadcast::count(),
      'shop_products' => ShopProduct::count(),
      'shop_categories' => ShopCategory::count(),
      'audit_logs_today' => AuditLog::whereDate('created_at', today())->count(),
      'daily' => $this->dailySeries(14),
    ]);
  }

  /**
   * New users / topics / comments per day for the last $days days (oldest first).
   */
  private function dailySeries(int $days): array
  {
    $from = now()->subDays($days - 1)->startOfDay();
    $count = fn($model) => $model::where('created_at', '>=', $from)
      ->selectRaw('DATE(created_at) as d, COUNT(*) as c')
      ->groupBy('d')
      ->pluck('c', 'd');

    $users = $count(AuthAccount::class);
    $topics = $count(Topic::class);
    $comments = $count(TopicComment::class);

    $series = [];
    for ($i = 0; $i < $days; $i++) {
      $d = $from->copy()->addDays($i)->toDateString();
      $series[] = [
        'date' => $d,
        'users' => (int) ($users[$d] ?? 0),
        'topics' => (int) ($topics[$d] ?? 0),
        'comments' => (int) ($comments[$d] ?? 0),
      ];
    }
    return $series;
  }

  // ---------------------------------------------------------------- Topics

  public function topics(Request $request)
  {
    $query = Topic::query()
      ->select(['id', 'subforum_id', 'user_id', 'title', 'description', 'pinned', 'hidden', 'privacy', 'anonymous', 'is_ai_generated', 'created_at'])
      ->with(['user:id,username', 'subforum:id,name'])
      ->withCount('comments');

    $this->applySearch($query, $request, ['title', 'description']);

    if ($request->filled('visibility')) {
      $query->where('hidden', $request->visibility === 'hidden' ? 1 : 0);
    }
    if ($request->filled('pinned')) {
      $query->where('pinned', $request->boolean('pinned'));
    }
    if ($request->filled('privacy')) {
      $query->where('privacy', $request->privacy);
    }
    if ($request->filled('is_ai_generated')) {
      $query->where('is_ai_generated', $request->boolean('is_ai_generated'));
    }
    if ($request->filled('subforum_id')) {
      $query->where('subforum_id', $request->subforum_id);
    }
    if ($request->filled('from_date')) {
      $query->whereDate('created_at', '>=', $request->from_date);
    }
    if ($request->filled('to_date')) {
      $query->whereDate('created_at', '<=', $request->to_date);
    }

    $direction = $request->input('sort') === 'oldest' ? 'asc' : 'desc';
    $topics = $query
      ->orderBy('created_at', $direction)
      ->orderBy('id', $direction)
      ->paginate($this->perPage($request));
    // Keep list payload light: the model appends content/document/video accessors.
    $topics->getCollection()->each->setAppends([]);

    return response()->json($topics);
  }

  public function updateTopic(Request $request, $id)
  {
    $data = $request->validate([
      'hidden' => 'sometimes|boolean',
      'pinned' => 'sometimes|boolean',
      'is_ai_generated' => 'sometimes|boolean',
    ]);

    $topic = Topic::findOrFail($id);
    $topic->fill([
      'hidden' => array_key_exists('hidden', $data) ? (int) $data['hidden'] : $topic->hidden,
      'pinned' => $data['pinned'] ?? $topic->pinned,
      'is_ai_generated' => $data['is_ai_generated'] ?? $topic->is_ai_generated,
    ])->save();

    return response()->json(['message' => 'Đã cập nhật bài viết.', 'topic' => $topic->only(['id', 'hidden', 'pinned', 'is_ai_generated'])]);
  }

  public function deleteTopic($id)
  {
    Topic::findOrFail($id)->delete();
    return response()->json(['message' => 'Đã xóa bài viết.']);
  }

  // ---------------------------------------------------------------- Comments

  public function comments(Request $request)
  {
    $query = TopicComment::query()
      ->select(['id', 'topic_id', 'user_id', 'replying_to', 'comment', 'is_anonymous', 'created_at'])
      // topic.user_id/anonymous + author feed the admin table's link back to
      // the post each comment sits on (anonymous posts live under /anonymous).
      ->with(['user:id,username', 'topic:id,title,user_id,anonymous', 'topic.author:id,username']);

    $this->applySearch($query, $request, ['comment']);

    if ($request->filled('topic_id')) {
      $query->where('topic_id', $request->topic_id);
    }

    return response()->json($query->orderByDesc('id')->paginate($this->perPage($request)));
  }

  public function deleteComment($id)
  {
    TopicComment::findOrFail($id)->delete();
    return response()->json(['message' => 'Đã xóa bình luận.']);
  }

  // ---------------------------------------------------------------- Users

  public function users(Request $request)
  {
    $query = AuthAccount::query()
      // two_factor_confirmed_at: set while any two-factor method is on
      ->select(['id', 'username', 'email', 'role', 'points', 'email_verified_at', 'last_activity', 'banned_at', 'banned_until', 'ban_reason', 'created_at', 'two_factor_confirmed_at'])
      ->with('profile:id,auth_account_id,profile_name')
      ->withCount('posts');

    $search = trim((string) $request->input('search', ''));
    if ($search !== '') {
      $query->where(function ($q) use ($search) {
        $q->where('username', 'like', "%{$search}%")
          ->orWhere('email', 'like', "%{$search}%")
          ->orWhereHas('profile', fn($p) => $p->where('profile_name', 'like', "%{$search}%"));
        if (ctype_digit($search)) {
          $q->orWhere('id', (int) $search);
        }
      });
    }

    if ($request->filled('role')) {
      $query->where('role', $request->role);
    }
    if ($request->filled('banned')) {
      $request->boolean('banned')
        ? $query->whereNotNull('banned_at')->where(fn($q) => $q->whereNull('banned_until')->orWhere('banned_until', '>', now()))
        : $query->where(fn($q) => $q->whereNull('banned_at')->orWhere('banned_until', '<=', now()));
    }

    return response()->json($query->orderByDesc('id')->paginate($this->perPage($request)));
  }

  public function updateUser(Request $request, $id)
  {
    $data = $request->validate([
      'role' => 'sometimes|string|in:user,student,teacher,volunteer,admin',
      'points' => 'sometimes|integer|min:0',
      'reason' => 'nullable|string|max:255',
    ]);

    $user = AuthAccount::findOrFail($id);
    if (isset($data['role']) && $user->id === Auth::id() && !AuthAccount::isStaffRole($data['role'])) {
      return response()->json(['message' => 'Không thể tự hạ quyền của chính bạn.'], 403);
    }

    if (isset($data['role'])) {
      $user->role = $data['role'];
      $user->save();
    }

    // Points go through the ledger so the wallet history and the tier
    // milestones see the change, rather than being written straight to
    // the column.
    if (array_key_exists('points', $data)) {
      \App\Services\PointsService::setPointsByAdmin($user->id, (int) $data['points'], Auth::id(), $data['reason'] ?? null);
      $user->refresh();
    }

    return response()->json(['message' => 'Đã cập nhật người dùng.', 'user' => $user->only(['id', 'role', 'points'])]);
  }

  /**
   * Give a user who can't get into their account a temporary password. It is
   * returned once for the admin to pass on, and every device is logged out
   * (including remembered two-factor devices) so only the new password works.
   */
  public function resetUserPassword($id)
  {
    $user = AuthAccount::findOrFail($id);

    if ($user->id === Auth::id()) {
      return response()->json(['message' => 'Hãy đổi mật khẩu của chính bạn trong phần Cài đặt.'], 403);
    }
    if ($user->isStaff()) {
      return response()->json(['message' => 'Không thể đặt lại mật khẩu của quản trị viên khác.'], 403);
    }

    $password = Str::password(12, true, true, false);

    $user->password = Hash::make($password);
    $user->save();
    $user->tokens()->delete();
    \App\Models\ExpoPushToken::deactivateForUser((int) $user->id);
    \App\Models\NotificationSubscription::removeForUser((int) $user->id);
    TwoFactorService::forgetTrustedDevices($user->id);
    // A passkey logs in without the password, so whoever had access could
    // have left one behind.
    \App\Models\Passkey::where('user_id', $user->id)->delete();

    \App\Models\AuditLog::record('ADMIN_RESET_PASSWORD', $user->id, [
      'target_type' => 'account',
      'target_id' => $user->id,
    ]);

    return response()->json([
      'message' => "Đã đặt lại mật khẩu cho @{$user->username}. Hãy gửi mật khẩu tạm này cho người dùng và nhắc họ đổi lại ngay.",
      'password' => $password,
    ]);
  }

  /**
   * Turn two-factor off for a user who lost their authenticator, email
   * access and recovery codes. Their password is untouched.
   */
  public function resetUserTwoFactor($id)
  {
    $user = AuthAccount::findOrFail($id);

    // Same rule as resetUserPassword: one admin can't weaken another's login.
    if ($user->isStaff() && $user->id !== Auth::id()) {
      return response()->json(['message' => 'Không thể tắt xác thực hai lớp của quản trị viên khác.'], 403);
    }

    if (!$user->hasTwoFactorEnabled()) {
      return response()->json(['message' => 'Tài khoản này chưa bật xác thực hai lớp.'], 422);
    }

    TwoFactorService::disable($user);

    \App\Models\AuditLog::record('ADMIN_RESET_TWO_FACTOR', $user->id, [
      'target_type' => 'account',
      'target_id' => $user->id,
    ]);

    return response()->json(['message' => "Đã tắt xác thực hai lớp của @{$user->username}."]);
  }

  /**
   * Issue a short-lived token for an ordinary account, so the admin can sign
   * in as it with one click (the web switches to it in the account switcher,
   * so the admin can switch back). Same limits as resetting a password: never
   * staff, and never a banned account, which would sidestep the ban.
   */
  public function impersonateUser($id)
  {
    $user = AuthAccount::with('profile')->findOrFail($id);

    if ($user->id === Auth::id()) {
      return response()->json(['message' => 'Bạn đang đăng nhập bằng tài khoản này rồi.'], 403);
    }
    if ($user->isStaff()) {
      return response()->json(['message' => 'Không thể đăng nhập vào tài khoản quản trị viên khác.'], 403);
    }
    if ($user->isCurrentlyBanned()) {
      return response()->json(['message' => 'Tài khoản này đang bị khóa. Hãy mở khóa trước.'], 403);
    }

    // Named after the admin so the device list shows whose access it is.
    $token = $user->createToken('admin-impersonation:' . Auth::id(), ['*'], now()->addHours(12));

    \App\Models\AuditLog::record('ADMIN_IMPERSONATE', $user->id, [
      'target_type' => 'account',
      'target_id' => $user->id,
    ]);

    // Same shape as the login response, so the web can store it as the
    // signed-in user and the account switcher can show it.
    return response()->json([
      'message' => "Đang đăng nhập bằng @{$user->username}.",
      'token' => $token->plainTextToken,
      'user' => [
        'id' => $user->id,
        'username' => $user->username,
        'email' => $user->email,
        'profile_name' => $user->profile->profile_name ?? null,
        'created_at' => $user->created_at,
        'updated_at' => $user->updated_at,
        'email_verified_at' => $user->email_verified_at,
        'verified' => ($user->profile->verified ?? null) == 1,
        'role' => $user->role ?? null,
        'profile_theme' => \App\Services\ProfileThemeService::forAuthor($user),
        'avatar_url' => $user->avatarUrl(),
      ],
    ]);
  }

  /**
   * Permanently delete an account. Everything hanging off it (posts, comments,
   * messages, wallet history, ...) goes with it through the schema's cascades,
   * so this is not reversible - banning is the recoverable option.
   */
  public function deleteUser($id)
  {
    $user = AuthAccount::findOrFail($id);

    if ($user->id === Auth::id()) {
      return response()->json(['message' => 'Không thể tự xóa tài khoản của chính bạn.'], 403);
    }
    if ($user->isStaff()) {
      return response()->json(['message' => 'Không thể xóa tài khoản quản trị viên. Hãy hạ quyền trước khi xóa.'], 403);
    }

    $username = $user->username;
    $user->tokens()->delete();
    \App\Models\ExpoPushToken::deactivateForUser((int) $user->id);
    \App\Models\NotificationSubscription::removeForUser((int) $user->id);
    $user->delete();

    return response()->json(['message' => "Đã xóa tài khoản @{$username} và toàn bộ dữ liệu liên quan."]);
  }

  /**
   * Create an account by hand, for example a seeded member that posts for the
   * forum. The email is always <username>@tunnaduong.com and is marked verified
   * (nobody reads that inbox, so no verification mail is sent). Without a
   * password a random one is generated and returned once.
   */
  public function createUser(Request $request)
  {
    $data = $request->validate([
      // Same rules as AuthController::register, so a manual account can't
      // break a username the public sign-up would refuse.
      'username' => [
        'required',
        'string',
        'min:3',
        'max:21',
        'regex:/^[a-zA-Z0-9_.-]+$/',
        'unique:cyo_auth_accounts,username',
        'not_in:all',
        function ($attribute, $value, $fail) {
          $reserved = AuthAccount::where('is_ai', true)->pluck('username');
          if ($reserved->contains(fn($u) => strcasecmp($u, $value) === 0)) {
            $fail('Tên người dùng này đã được sử dụng.');
          }
        },
      ],
      'name' => 'required|string|max:255',
      'password' => 'nullable|string|min:6|max:255',
      'avatar' => 'nullable|file|mimes:jpeg,png,jpg,gif,heic,heif|max:10240',
    ]);

    $email = $data['username'] . '@tunnaduong.com';
    if (AuthAccount::where('email', $email)->exists()) {
      return response()->json(['errors' => ['username' => ['Email ' . $email . ' đã được sử dụng.']]], 422);
    }

    $avatar = null;
    if ($request->hasFile('avatar')) {
      $avatar = $this->storeSeedAvatar($request->file('avatar'));
      if ($avatar === null) {
        return response()->json(['errors' => ['avatar' => ['Không đọc được ảnh này, hãy thử ảnh khác.']]], 422);
      }
    }

    $generated = empty($data['password']);
    $password = $generated ? Str::password(12, true, true, false) : $data['password'];

    $account = DB::transaction(function () use ($data, $email, $password, $avatar) {
      $account = AuthAccount::create([
        'username' => $data['username'],
        'password' => Hash::make($password),
        'email' => $email,
        'email_verified_at' => now(),
      ]);

      $profile = UserProfile::create([
        'auth_account_id' => $account->id,
        'profile_username' => $account->username,
        'profile_name' => $data['name'],
      ]);

      if ($avatar !== null) {
        $content = UserContent::create([
          'user_id' => $account->id,
          'file_name' => $avatar['file_name'],
          'file_path' => $avatar['file_path'],
          'file_type' => 'image/jpeg',
          'file_size' => Storage::disk('public')->size($avatar['file_path']),
        ]);
        $profile->profile_picture = $content->id;
        $profile->save();
      }

      return $account;
    });

    \App\Models\AuditLog::record('ADMIN_CREATE_USER', $account->id, [
      'target_type' => 'account',
      'target_id' => $account->id,
    ]);

    return response()->json([
      'message' => "Đã tạo tài khoản @{$account->username}.",
      'user' => [
        'id' => $account->id,
        'username' => $account->username,
        'email' => $account->email,
        'profile_name' => $data['name'],
      ],
      // Only sent back when generated here: a typed password is already known.
      'password' => $generated ? $password : null,
    ], 201);
  }

  /**
   * Crop an uploaded picture to a square and store it as the avatar, the same
   * way UserController::updateAvatar does. Null when the file can't be read.
   *
   * @return array{file_name: string, file_path: string}|null
   */
  private function storeSeedAvatar(UploadedFile $file): ?array
  {
    $sourcePath = $file->getRealPath();
    $tmpHeic = null;

    if (HeicImageConverter::isHeic($file)) {
      $converted = HeicImageConverter::convertAndStore($file, 'avatars_tmp_heic');
      if ($converted === null) {
        return null;
      }
      $tmpHeic = $converted['path'];
      $sourcePath = Storage::disk('public')->path($tmpHeic);
    }

    try {
      $image = Image::make($sourcePath);
      $size = min($image->width(), $image->height());
      $image->crop($size, $size)->resize(156, 156);

      $fileName = time() . '_' . Str::random(8) . '.jpg';
      $filePath = 'avatars/' . $fileName;
      Storage::disk('public')->put($filePath, (string) $image->encode('jpg', 82));

      return ['file_name' => $fileName, 'file_path' => $filePath];
    } catch (\Throwable $e) {
      return null;
    } finally {
      if ($tmpHeic !== null) {
        Storage::disk('public')->delete($tmpHeic);
      }
    }
  }

  // ---------------------------------------------------------------- Pending deposits

  public function pendingDeposits(Request $request)
  {
    $query = PendingDeposit::query()->with('user:id,username');
    $this->applySearch($query, $request, ['deposit_code']);

    if ($request->filled('status')) {
      $query->where('status', $request->status);
    }

    return response()->json($query->orderByDesc('id')->paginate($this->perPage($request)));
  }

  /**
   * Manually confirm a deposit (e.g. the bank transfer arrived but the SePay webhook missed it).
   */
  public function approveDeposit($id)
  {
    $alreadyProcessed = DB::transaction(function () use ($id) {
      $deposit = PendingDeposit::where('id', $id)->lockForUpdate()->firstOrFail();
      if ($deposit->status === 'completed') {
        return true;
      }

      $added = PointsService::addPoints(
        $deposit->user_id,
        $deposit->expected_points,
        'deposit',
        'Nạp tiền (duyệt thủ công bởi admin): ' . number_format($deposit->amount_vnd) . " VND - {$deposit->deposit_code}",
        $deposit->id
      );
      if (!$added) {
        throw new \Exception('Failed to credit deposit points');
      }
      $deposit->update(['status' => 'completed']);
      return false;
    });

    if ($alreadyProcessed) {
      return response()->json(['message' => 'Giao dịch này đã được xử lý.'], 400);
    }

    return response()->json(['message' => 'Đã xác nhận nạp tiền và cộng điểm.']);
  }

  public function expireDeposit($id)
  {
    $alreadyProcessed = DB::transaction(function () use ($id) {
      $deposit = PendingDeposit::where('id', $id)->lockForUpdate()->firstOrFail();
      if ($deposit->status !== 'pending') {
        return true;
      }
      $deposit->update(['status' => 'expired']);
      return false;
    });

    if ($alreadyProcessed) {
      return response()->json(['message' => 'Giao dịch này đã được xử lý.'], 400);
    }
    return response()->json(['message' => 'Đã hủy yêu cầu nạp tiền.']);
  }

  /**
   * Remove a deposit request from the list. Completed ones are kept: the points
   * they credited live on in the wallet history that references this row.
   */
  public function deleteDeposit($id)
  {
    $deposit = PendingDeposit::findOrFail($id);
    if ($deposit->status === 'completed') {
      return response()->json(['message' => 'Giao dịch đã cộng điểm nên phải giữ lại để đối chiếu.'], 400);
    }
    $deposit->delete();
    return response()->json(['message' => 'Đã xóa yêu cầu nạp tiền.']);
  }

  // ---------------------------------------------------------------- Withdrawals

  public function withdrawals(Request $request)
  {
    $query = WithdrawalRequest::query()->with(['user:id,username', 'admin:id,username']);
    $this->applySearch($query, $request, ['bank_account', 'bank_name', 'account_holder']);

    if ($request->filled('status')) {
      $query->where('status', $request->status);
    }

    return response()->json($query->orderByDesc('id')->paginate($this->perPage($request)));
  }

  /**
   * Remove a withdrawal request. Pending ones are still holding the user's
   * points, so they have to be approved or rejected first.
   */
  public function deleteWithdrawal($id)
  {
    $withdrawal = WithdrawalRequest::findOrFail($id);
    if ($withdrawal->status === 'pending') {
      return response()->json(['message' => 'Yêu cầu đang chờ xử lý: hãy duyệt hoặc từ chối trước khi xóa.'], 400);
    }
    $withdrawal->delete();
    return response()->json(['message' => 'Đã xóa yêu cầu rút tiền.']);
  }

  // ---------------------------------------------------------------- Shop categories

  public function shopCategories(Request $request)
  {
    $query = ShopCategory::query()->withCount('products');
    $this->applySearch($query, $request, ['name', 'slug'], false);
    return response()->json($query->orderBy('id')->paginate($this->perPage($request)));
  }

  public function saveShopCategory(Request $request, $id = null)
  {
    $data = $request->validate([
      'name' => 'required|string|max:255',
      'slug' => 'nullable|string|max:255|unique:cyo_shop_categories,slug' . ($id ? ",{$id}" : ''),
      'description' => 'nullable|string',
    ]);
    $data['slug'] = $data['slug'] ?: Str::slug($data['name']);

    $category = $id ? ShopCategory::findOrFail($id) : new ShopCategory();
    $category->fill($data)->save();

    return response()->json(['message' => 'Đã lưu danh mục.', 'category' => $category]);
  }

  public function deleteShopCategory($id)
  {
    $category = ShopCategory::withCount('products')->findOrFail($id);
    if ($category->products_count > 0) {
      return response()->json(['message' => 'Danh mục còn sản phẩm, không thể xóa.'], 400);
    }
    $category->delete();
    return response()->json(['message' => 'Đã xóa danh mục.']);
  }

  // ---------------------------------------------------------------- Shop products

  public function shopProducts(Request $request)
  {
    $query = ShopProduct::query()->with(['category:id,name', 'variants']);
    $this->applySearch($query, $request, ['name', 'slug', 'sku'], false);

    if ($request->filled('category_id')) {
      $query->where('category_id', $request->category_id);
    }
    if ($request->filled('is_active')) {
      $query->where('is_active', $request->boolean('is_active'));
    }

    return response()->json($query->orderByDesc('id')->paginate($this->perPage($request)));
  }

  public function saveShopProduct(Request $request, $id = null)
  {
    $data = $request->validate([
      'name' => 'required|string|max:255',
      'slug' => 'nullable|string|max:255|unique:cyo_shop_products,slug' . ($id ? ",{$id}" : ''),
      'sku' => 'nullable|string|max:64|unique:cyo_shop_products,sku' . ($id ? ",{$id}" : ''),
      'description' => 'nullable|string',
      'price' => 'required|integer|min:0',
      'stock' => 'required|integer|min:0',
      'image_url' => 'nullable|string|max:500',
      'image_urls' => 'nullable|array|max:50',
      'image_urls.*' => 'required|string|max:500',
      'category_id' => 'required|exists:cyo_shop_categories,id',
      'is_active' => 'boolean',
      'options' => 'nullable|array|max:3',
      'options.*.name' => 'required|string|max:50|distinct',
      'options.*.values' => 'required|array|min:1|max:30',
      'options.*.values.*' => 'required|string|max:50|distinct',
      'variants' => 'nullable|array|max:200',
      'variants.*.id' => 'nullable|integer',
      'variants.*.options' => 'required|array',
      'variants.*.sku' => 'nullable|string|max:64|distinct',
      'variants.*.price' => 'required|integer|min:0',
      'variants.*.stock' => 'required|integer|min:0',
      'variants.*.image_url' => 'nullable|string|max:500',
    ]);
    $data['slug'] = $data['slug'] ?: Str::slug($data['name']) . '-' . Str::lower(Str::random(4));

    if (array_key_exists('image_urls', $data)) {
      $imageUrls = array_values(array_filter($data['image_urls'] ?? [], fn($u) => !empty($u) && is_string($u)));
      $data['image_urls'] = $imageUrls;
      $data['image_url'] = $imageUrls[0] ?? null;
    } elseif (!empty($data['image_url'])) {
      $data['image_urls'] = [$data['image_url']];
    }

    $options = array_values($data['options'] ?? []);
    $variants = $options ? ($data['variants'] ?? []) : [];
    unset($data['variants']);
    $data['options'] = $options ?: null;

    if ($options && !$variants) {
      return response()->json(['message' => 'Sản phẩm có phân loại cần ít nhất một biến thể.'], 422);
    }
    if ($variants) {
      // Listing shows the cheapest variant; stock is the sum of all variants.
      $data['price'] = min(array_column($variants, 'price'));
      $data['stock'] = array_sum(array_column($variants, 'stock'));
    }

    $product = $id ? ShopProduct::findOrFail($id) : new ShopProduct();

    try {
      DB::transaction(function () use ($product, $data, $variants) {
        $product->fill($data)->save();

        $keep = [];
        foreach ($variants as $v) {
          $variant = !empty($v['id'])
            ? $product->variants()->find($v['id']) ?? new ShopProductVariant()
            : new ShopProductVariant();
          $variant->fill([
            'product_id' => $product->id,
            'options' => $v['options'],
            'sku' => $v['sku'] ?: null,
            'price' => $v['price'],
            'stock' => $v['stock'],
            'image_url' => $v['image_url'] ?? null,
          ])->save();
          $keep[] = $variant->id;
        }
        $product->variants()->whereNotIn('id', $keep)->delete();
      });
    } catch (\Illuminate\Database\UniqueConstraintViolationException $e) {
      return response()->json(['message' => 'Mã biến thể (SKU) bị trùng.'], 422);
    }

    return response()->json(['message' => 'Đã lưu sản phẩm.', 'product' => $product->load('variants')]);
  }

  public function deleteShopProduct($id)
  {
    ShopProduct::findOrFail($id)->delete();
    return response()->json(['message' => 'Đã xóa sản phẩm.']);
  }

  // ---------------------------------------------------------------- Shop orders

  public function shopOrders(Request $request)
  {
    $query = ShopOrder::query()->with(['user:id,username', 'items.product:id,name']);
    $this->applySearch($query, $request, ['phone', 'shipping_address']);

    if ($request->filled('status')) {
      $query->where('status', $request->status);
    }

    return response()->json($query->orderByDesc('id')->paginate($this->perPage($request)));
  }

  public function updateShopOrder(Request $request, $id)
  {
    $data = $request->validate([
      'status' => 'required|string|in:pending,processing,shipped,completed,cancelled',
    ]);

    $order = ShopOrder::with(['items.product', 'user'])->findOrFail($id);
    if ($order->status === 'cancelled') {
      return response()->json(['message' => 'Đơn hàng đã hủy, không thể thay đổi.'], 400);
    }

    $previousStatus = $order->status;

    DB::transaction(function () use ($order, $data) {
      // Return stock when an order is cancelled.
      if ($data['status'] === 'cancelled') {
        foreach ($order->items as $item) {
          $item->restock();
        }
      }
      $order->update(['status' => $data['status']]);
    });

    if ($data['status'] === 'completed' && $previousStatus !== 'completed') {
      $email = $order->user?->email;
      if ($email) {
        Mail::to($email)->queue(new ShopOrderCompletedMail($order));
      }
    }

    return response()->json(['message' => 'Đã cập nhật đơn hàng.']);
  }

  /**
   * Delete an order and its items. Stock goes back the same way cancelling an
   * order returns it - unless the order was already cancelled, which returned it.
   */
  public function deleteShopOrder($id)
  {
    $order = ShopOrder::with('items')->findOrFail($id);

    DB::transaction(function () use ($order) {
      if ($order->status !== 'cancelled') {
        foreach ($order->items as $item) {
          $item->restock();
        }
      }
      $order->delete();
    });

    return response()->json(['message' => 'Đã xóa đơn hàng.']);
  }

  // ---------------------------------------------------------------- Study materials

  public function studyMaterials(Request $request)
  {
    $query = StudyMaterial::query()->with(['user:id,username', 'category:id,name']);
    $this->applySearch($query, $request, ['title', 'description']);

    if ($request->filled('status')) {
      $query->where('status', $request->status);
    }
    if ($request->filled('category_id')) {
      $query->where('category_id', $request->category_id);
    }
    if ($request->filled('is_free')) {
      $query->where('is_free', $request->boolean('is_free'));
    }

    return response()->json($query->orderByDesc('id')->paginate($this->perPage($request)));
  }

  public function updateStudyMaterial(Request $request, $id)
  {
    $data = $request->validate([
      'status' => 'required|string|in:draft,published',
    ]);
    StudyMaterial::findOrFail($id)->update($data);
    return response()->json(['message' => 'Đã cập nhật tài liệu.']);
  }

  public function deleteStudyMaterial($id)
  {
    StudyMaterial::findOrFail($id)->delete();
    return response()->json(['message' => 'Đã xóa tài liệu.']);
  }

  // ---------------------------------------------------------------- Push broadcasts

  private function audienceRules(): array
  {
    return [
      'audience' => 'required|in:all,role,users',
      'role' => 'required_if:audience,role|nullable|in:user,student,teacher,volunteer,admin',
      'user_ids' => 'required_if:audience,users|nullable|array|max:1000',
      'user_ids.*' => 'integer',
    ];
  }

  private function audienceValue(array $data)
  {
    return match ($data['audience']) {
      'role' => $data['role'],
      'users' => array_values(array_unique(array_map('intval', $data['user_ids'] ?? []))),
      default => null,
    };
  }

  /**
   * How many users / devices a broadcast would reach.
   */
  public function broadcastAudience(Request $request)
  {
    $data = $request->validate($this->audienceRules());
    $ids = AdminBroadcast::recipientsQuery($data['audience'], $this->audienceValue($data));

    return response()->json([
      'users' => (clone $ids)->count(),
      'web_devices' => NotificationSubscription::whereIn('user_id', clone $ids)
        ->where(fn($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
        ->count(),
      'mobile_devices' => ExpoPushToken::whereIn('user_id', clone $ids)->where('is_active', true)->count(),
    ]);
  }

  public function broadcasts(Request $request)
  {
    return response()->json(
      AdminBroadcast::with('admin:id,username')->orderByDesc('id')->paginate($this->perPage($request))
    );
  }

  public function sendBroadcast(Request $request)
  {
    $data = $request->validate($this->audienceRules() + [
      'title' => 'required|string|max:120',
      'body' => 'required|string|max:500',
      'url' => ['nullable', 'string', 'max:255', 'regex:#^(/|https://)#'],
      'topic_id' => 'nullable|integer|exists:cyo_topics,id',
      'channels' => 'required|array|min:1',
      'channels.*' => 'in:web,mobile',
      'save_to_inbox' => 'boolean',
    ]);

    $broadcast = AdminBroadcast::create([
      'admin_id' => Auth::id(),
      'title' => $data['title'],
      'body' => $data['body'],
      'url' => $data['url'] ?? null,
      'topic_id' => $data['topic_id'] ?? null,
      'audience' => $data['audience'],
      'audience_value' => $this->audienceValue($data),
      'channels' => array_values(array_unique($data['channels'])),
      'save_to_inbox' => $data['save_to_inbox'] ?? true,
      'status' => 'queued',
    ]);

    // Runs inline when QUEUE_CONNECTION=sync, otherwise on the queue worker.
    SendAdminBroadcast::dispatch($broadcast->id);

    return response()->json([
      'message' => 'Đã gửi thông báo.',
      'broadcast' => $broadcast->fresh(),
    ], 201);
  }

  /**
   * Delete a broadcast, together with the inbox rows it created (they carry its
   * id in data->broadcast_id). Push notifications already on a device can't be
   * taken back - only the in-app list is cleaned up.
   */
  public function deleteBroadcast($id)
  {
    $broadcast = AdminBroadcast::findOrFail($id);
    if ($broadcast->status === 'sending') {
      return response()->json(['message' => 'Thông báo đang được gửi, hãy thử lại sau khi gửi xong.'], 400);
    }

    DB::transaction(function () use ($broadcast) {
      Notification::where('type', 'system_message')
        ->where('data->broadcast_id', $broadcast->id)
        ->delete();
      $broadcast->delete();
    });

    return response()->json(['message' => 'Đã xóa thông báo.']);
  }

  // ---------------------------------------------------------------- Messages (audited)

  private function logMessageAccess(Request $request, string $action, ?int $conversationId = null, ?string $query = null): void
  {
    AdminMessageAccessLog::create([
      'admin_id' => Auth::id(),
      'conversation_id' => $conversationId,
      'action' => $action,
      'query' => $query ? Str::limit($query, 250, '') : null,
      'ip' => $request->ip(),
    ]);
  }

  /**
   * Conversations list. Does not expose message content, so it is not logged.
   */
  public function conversations(Request $request)
  {
    $query = Conversation::query()
      ->select(['id', 'type', 'name', 'is_public', 'created_by', 'created_at', 'updated_at'])
      ->with('participants:id,username')
      ->withCount('messages')
      ->withMax('messages', 'created_at');

    $search = trim((string) $request->input('search', ''));
    if ($search !== '') {
      $query->where(function ($q) use ($search) {
        $q->where('name', 'like', "%{$search}%")
          ->orWhereHas('participants', fn($p) => $p->where('username', 'like', "%{$search}%"));
        if (ctype_digit($search)) {
          $q->orWhere('cyo_conversations.id', (int) $search);
        }
      });
    }
    if ($request->filled('user_id')) {
      $query->whereHas('participants', fn($p) => $p->where('cyo_auth_accounts.id', $request->user_id));
    }
    if ($request->filled('type')) {
      $query->where('type', $request->type);
    }

    return response()->json(
      $query->orderByDesc('messages_max_created_at')->paginate($this->perPage($request))
    );
  }

  /**
   * Messages of one conversation, newest page first (use before_id to page back).
   * Includes deleted/recalled messages, flagged, so moderators see the full record.
   */
  public function conversationMessages(Request $request, $id)
  {
    $conversation = Conversation::with('participants:id,username')->findOrFail($id);

    // Log once per conversation open, not on every "load older" page.
    if (!$request->filled('before_id')) {
      $this->logMessageAccess($request, 'view_conversation', $conversation->id);
    }

    $messages = Message::withTrashed()
      ->where('conversation_id', $conversation->id)
      ->when($request->filled('before_id'), fn($q) => $q->where('id', '<', (int) $request->before_id))
      ->with('user:id,username')
      ->orderByDesc('id')
      ->limit(50)
      ->get(['id', 'conversation_id', 'user_id', 'guest_name', 'content', 'type', 'file_url', 'file_urls',
        'is_edited', 'is_recalled', 'reply_to_message_id', 'is_forwarded', 'created_at', 'deleted_at']);

    return response()->json([
      'conversation' => $conversation,
      'messages' => $messages->reverse()->values(),
      'has_more' => $messages->count() === 50,
    ]);
  }

  /**
   * Full-text-ish search across all messages (logged).
   */
  public function searchMessages(Request $request)
  {
    $data = $request->validate([
      'search' => 'nullable|string|min:2|max:250',
      'user_id' => 'nullable|integer',
    ]);
    if (empty($data['search']) && empty($data['user_id'])) {
      return response()->json(['message' => 'Nhập từ khóa hoặc chọn người dùng.'], 422);
    }

    $this->logMessageAccess($request, 'search_messages', null,
      trim(($data['search'] ?? '') . (isset($data['user_id']) ? " user:{$data['user_id']}" : '')));

    $query = Message::withTrashed()
      ->with(['user:id,username', 'conversation:id,type,name'])
      ->when($data['search'] ?? null, fn($q, $s) => $q->where('content', 'like', "%{$s}%"))
      ->when($data['user_id'] ?? null, fn($q, $u) => $q->where('user_id', $u));

    return response()->json($query->orderByDesc('id')->paginate($this->perPage($request)));
  }

  /**
   * Remove a message on a user's behalf (moderation).
   *
   * The default is a soft delete: it disappears from the chat for everyone but
   * stays visible here, flagged, so the moderation record survives. Pass
   * purge=1 to wipe it from the database for good.
   */
  public function deleteMessage(Request $request, $id)
  {
    $message = Message::withTrashed()->findOrFail($id);
    $purge = $request->boolean('purge');

    $this->logMessageAccess(
      $request,
      $purge ? 'purge_message' : 'delete_message',
      $message->conversation_id,
      "message:{$message->id}"
    );

    if ($purge) {
      DB::transaction(function () use ($message) {
        // Bell items quoting this message would otherwise outlive it.
        Notification::where('notifiable_type', Message::class)
          ->where('notifiable_id', $message->id)
          ->delete();
        $message->forceDelete();
      });
    } elseif (!$message->trashed()) {
      $message->delete();
    }

    // Participants with the chat open get it removed live. Not ->toOthers():
    // the admin isn't one of them, so nobody should be skipped.
    broadcast(new MessageDeleted($message->conversation_id, $message->id));

    return response()->json(['message' => $purge ? 'Đã xóa vĩnh viễn tin nhắn.' : 'Đã xóa tin nhắn.']);
  }

  /**
   * Delete a whole conversation: messages, reactions and participants go with
   * it through the schema's cascades. Not reversible.
   */
  public function deleteConversation(Request $request, $id)
  {
    $conversation = Conversation::findOrFail($id);

    if ($conversation->is_public) {
      return response()->json(['message' => 'Đây là phòng chat chung của cả trường, không thể xóa.'], 400);
    }

    $this->logMessageAccess($request, 'delete_conversation', $conversation->id, $conversation->name);

    DB::transaction(function () use ($conversation) {
      $messageIds = Message::withTrashed()
        ->where('conversation_id', $conversation->id)
        ->pluck('id');

      Notification::where('notifiable_type', Message::class)
        ->whereIn('notifiable_id', $messageIds)
        ->delete();

      $conversation->delete();
    });

    return response()->json(['message' => 'Đã xóa cuộc trò chuyện.']);
  }

  public function messageAccessLogs(Request $request)
  {
    return response()->json(
      AdminMessageAccessLog::with(['admin:id,username', 'conversation:id,type,name'])
        ->orderByDesc('id')
        ->paginate($this->perPage($request))
    );
  }
}
