<?php

namespace App\Http\Controllers;

use App\Mail\ConfessionReceivedMail;
use App\Models\AuditLog;
use App\Models\AuthAccount;
use App\Models\Confession;
use App\Services\ClientTelemetryService;
use App\Services\ConfessionSettingsService;
use App\Services\FacebookPageService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Anonymous confession submissions for the CBH Youth Online Facebook page.
 * Public submit needs no login (and stores no user_id); admins review,
 * assign sequential #CBHCFS numbers, and either publish automatically to the
 * Facebook Page (immediately or on a schedule) or copy formatted text manually.
 */
class ConfessionController extends Controller
{
  private const ADMIN_RELATIONS = [
    'user:id,username,email',
    'user.profile:id,auth_account_id,profile_name',
    'reviewer:id,username',
  ];

  public function __construct(
    private FacebookPageService $facebook,
    private ConfessionSettingsService $settings
  ) {
  }

  /**
   * POST /v1.0/confessions - public anonymous submission (supports multipart
   * with optional images[] up to 4 files).
   */
  public function store(Request $request)
  {
    $user = $request->user() ?: auth('sanctum')->user();

    $validated = $request->validate([
      'agreed_rules' => 'required|accepted',
      'category' => ['nullable', Rule::in(Confession::CATEGORIES)],
      'content' => 'required|string|min:15|max:5000',
      'author_alias' => 'nullable|string|max:120',
      'platform' => ['nullable', Rule::in(Confession::PLATFORMS)],
      'device_info' => 'nullable|string|max:500',
      'client_meta' => 'nullable',
      'images' => 'nullable|array|max:4',
      'images.*' => 'image|mimes:jpeg,jpg,png,webp,gif|max:10240',
    ], [
      'agreed_rules.required' => 'Bạn cần đồng ý với quy định trước khi gửi confession.',
      'agreed_rules.accepted' => 'Bạn cần đồng ý với quy định trước khi gửi confession.',
      'content.required' => 'Vui lòng nhập nội dung confession.',
      'content.min' => 'Nội dung confession cần ít nhất 15 ký tự.',
      'content.max' => 'Nội dung confession tối đa 5000 ký tự.',
      'author_alias.max' => 'Bút danh / thông tin liên hệ tối đa 120 ký tự.',
      'images.max' => 'Chỉ được đính kèm tối đa 4 ảnh.',
      'images.*.image' => 'Tệp đính kèm phải là hình ảnh hợp lệ.',
      'images.*.mimes' => 'Chỉ hỗ trợ ảnh định dạng JPG, PNG, WebP hoặc GIF.',
      'images.*.max' => 'Mỗi ảnh tối đa 10MB.',
    ]);

    $imageUrls = [];
    if ($request->hasFile('images')) {
      $folder = 'confessions/' . now()->format('Y-m');
      foreach ($request->file('images') as $file) {
        if (!$file || !$file->isValid()) {
          continue;
        }
        $ext = strtolower($file->getClientOriginalExtension() ?: $file->extension() ?: 'jpg');
        $fileName = time() . '_' . Str::random(10) . '.' . $ext;
        $storedPath = $file->storeAs($folder, $fileName, 'public');
        $imageUrls[] = Storage::url($storedPath);
      }
    }

    $alias = isset($validated['author_alias']) ? trim($validated['author_alias']) : '';

    $telemetry = ClientTelemetryService::capture(
      $request,
      $user instanceof AuthAccount ? $user : null,
      $request->input('client_meta'),
      $validated['device_info'] ?? null,
      $validated['platform'] ?? null
    );
    $ipAddress = $telemetry['ip_address'];

    // Hash the IP with the app key for anti-spam indexing alongside raw admin logging.
    $ipHash = $ipAddress
      ? hash_hmac('sha256', $ipAddress, (string) config('app.key'))
      : null;

    $trimmedContent = trim($validated['content']);

    $attributes = [
      'user_id' => $user?->id,
      'category' => $validated['category'] ?? 'confession',
      'content' => $trimmedContent,
      'image_urls' => $imageUrls ?: null,
      'author_alias' => $alias !== '' ? $alias : null,
      'agreed_rules' => true,
      'status' => 'pending',
      'platform' => $telemetry['platform'] ?? 'web',
      'ip_hash' => $ipHash,
      'ip_address' => $ipAddress,
      'user_agent' => $telemetry['user_agent'],
      'device_info' => $telemetry['device_info'],
      'client_meta' => $telemetry['client_meta'],
    ];

    if (Confession::hasOriginalContentColumn()) {
      $attributes['original_content'] = $trimmedContent;
    }

    $confession = Confession::create($attributes);

    $this->notifyAdmins($confession);

    return response()->json([
      'message' => 'Đã gửi confession thành công! Bài của bạn đang chờ quản trị viên duyệt trước khi đăng lên fanpage.',
      'confession' => [
        'id' => $confession->id,
        'category' => $confession->category,
        'created_at' => $confession->created_at,
      ],
    ], 201);
  }

  /**
   * Email every admin/staff member about the new confession. A mail failure
   * must never fail the user's submission - it is already saved in /admin/confessions.
   */
  private function notifyAdmins(Confession $confession): void
  {
    $emails = AuthAccount::staff()
      ->whereNotNull('email')
      ->pluck('email')
      ->filter()
      ->unique();

    foreach ($emails as $email) {
      try {
        Mail::to($email)->queue(new ConfessionReceivedMail($confession));
      } catch (\Throwable $e) {
        Log::error('Failed to email admin about new confession', [
          'confession_id' => $confession->id,
          'error' => $e->getMessage(),
        ]);
      }
    }
  }

  // --- Admin ---

  /**
   * GET /v1.0/admin/confessions?status=&category=&search=
   */
  public function adminIndex(Request $request)
  {
    $query = Confession::with(self::ADMIN_RELATIONS);

    if ($request->input('status') === 'scheduled') {
      $query->orderBy('scheduled_at')->orderBy('id');
    } else {
      $query->latest();
    }

    foreach (['status', 'category'] as $filter) {
      if ($request->filled($filter)) {
        $query->where($filter, $request->input($filter));
      }
    }

    if ($request->filled('search')) {
      $raw = trim((string) $request->input('search'));
      $term = '%' . $raw . '%';
      $digits = preg_replace('/\D+/', '', $raw);

      $query->where(function ($q) use ($term, $digits) {
        $q->where('content', 'like', $term)
          ->orWhere('author_alias', 'like', $term)
          ->orWhere('admin_notes', 'like', $term)
          ->orWhere('ip_address', 'like', $term)
          ->orWhere('device_info', 'like', $term)
          ->orWhere('user_agent', 'like', $term)
          ->orWhere('client_meta', 'like', $term)
          ->orWhereHas('user', function ($u) use ($term) {
            $u->where('username', 'like', $term)
              ->orWhere('email', 'like', $term)
              ->orWhereHas('profile', fn($p) => $p->where('profile_name', 'like', $term));
          });

        if (Confession::hasOriginalContentColumn()) {
          $q->orWhere('original_content', 'like', $term);
        }

        if ($digits !== '') {
          $num = (int) $digits;
          $q->orWhere('cfs_number', $num)
            ->orWhere('id', $num)
            ->orWhere('user_id', $num);
        }
      });
    }

    return response()->json(
      $query->paginate(min(max((int) $request->input('per_page', 20), 1), 100))
    );
  }

  /**
   * GET /v1.0/admin/confessions/stats
   */
  public function adminStats()
  {
    $byStatus = Confession::selectRaw('status, COUNT(*) as total')
      ->groupBy('status')
      ->pluck('total', 'status');

    $byCategory = Confession::selectRaw('category, COUNT(*) as total')
      ->groupBy('category')
      ->pluck('total', 'category');

    $maxNumber = (int) Confession::max('cfs_number');

    return response()->json([
      'total' => (int) $byStatus->sum(),
      'next_cfs_number' => $maxNumber + 1,
      'facebook_configured' => $this->facebook->isConfigured(),
      'auto_publish_on_approve' => $this->facebook->autoPublishOnApprove(),
      'facebook_footer_settings' => $this->settings->getFacebookFooterSettings(),
      'by_status' => collect(Confession::STATUSES)->mapWithKeys(fn($s) => [$s => (int) ($byStatus[$s] ?? 0)]),
      'by_category' => collect(Confession::CATEGORIES)->mapWithKeys(fn($c) => [$c => (int) ($byCategory[$c] ?? 0)]),
    ]);
  }

  /**
   * GET /v1.0/admin/confessions/settings
   */
  public function adminGetSettings()
  {
    return response()->json($this->settings->getSettingsWithMeta());
  }

  /**
   * PUT /v1.0/admin/confessions/settings
   */
  public function adminUpdateSettings(Request $request)
  {
    $validated = $request->validate([
      'footer_enabled' => 'sometimes|boolean',
      'footer_divider' => 'nullable|string|max:100',
      'footer_caption' => 'nullable|string|max:1000',
      'footer_link' => 'nullable|string|max:500',
      'footer_extra_text' => 'nullable|string|max:1500',
      'footer_hashtags' => 'nullable|string|max:500',
      'footer_include_category_hashtag' => 'sometimes|boolean',
      'batch_separator' => 'nullable|string|max:100',
    ], [
      'footer_divider.max' => 'Đường kẻ footer tối đa 100 ký tự.',
      'footer_caption.max' => 'Chữ caption footer tối đa 1000 ký tự.',
      'footer_link.max' => 'Liên kết footer tối đa 500 ký tự.',
      'footer_extra_text.max' => 'Nội dung bổ sung tối đa 1500 ký tự.',
      'footer_hashtags.max' => 'Hashtag mặc định tối đa 500 ký tự.',
      'batch_separator.max' => 'Đường ngăn cách bài gộp tối đa 100 ký tự.',
    ]);

    $res = $this->settings->updateFacebookFooterSettings($validated, $request->user()?->id);

    AuditLog::record('ADMIN_UPDATE_CONFESSION_SETTINGS', $request->user()?->id, [
      'actor_id' => $request->user()?->id,
      'target_type' => 'system_config',
      'old' => $res['previous'],
      'new' => $res['current'],
      'status' => AuditLog::STATUS_RESOLVED,
      'request' => $request,
    ]);

    return response()->json([
      'message' => 'Đã lưu cài đặt footer bài đăng Facebook cho Confession.',
      ...$res['meta'],
    ]);
  }

  /**
   * POST /v1.0/admin/confessions/settings/reset
   */
  public function adminResetSettings(Request $request)
  {
    $res = $this->settings->resetFacebookFooterSettings($request->user()?->id);

    AuditLog::record('ADMIN_RESET_CONFESSION_SETTINGS', $request->user()?->id, [
      'actor_id' => $request->user()?->id,
      'target_type' => 'system_config',
      'old' => $res['previous'],
      'new' => $res['current'],
      'status' => AuditLog::STATUS_RESOLVED,
      'request' => $request,
    ]);

    return response()->json([
      'message' => 'Đã khôi phục cài đặt footer về mặc định.',
      ...$res['meta'],
    ]);
  }

  /**
   * PATCH /v1.0/admin/confessions/{id}
   */
  public function adminUpdate(Request $request, $id)
  {
    $confession = Confession::findOrFail($id);

    $validated = $request->validate([
      'status' => ['sometimes', 'required', Rule::in(Confession::STATUSES)],
      'category' => ['sometimes', 'required', Rule::in(Confession::CATEGORIES)],
      'content' => 'sometimes|required|string|min:1|max:5000',
      'author_alias' => 'nullable|string|max:120',
      'cfs_number' => [
        'nullable',
        'integer',
        'min:1',
        Rule::unique('cyo_confessions', 'cfs_number')->ignore($confession->id),
      ],
      'scheduled_at' => 'nullable|date',
      'admin_notes' => 'nullable|string|max:2000',
      'facebook_post_url' => 'nullable|url|starts_with:https://,http://|max:500',
    ], [
      'cfs_number.unique' => 'Số confession này đã được sử dụng cho bài khác.',
      'cfs_number.min' => 'Số confession phải lớn hơn 0.',
      'scheduled_at.date' => 'Thời gian lên lịch không hợp lệ.',
      'facebook_post_url.url' => 'Liên kết bài đăng Facebook không hợp lệ.',
    ]);

    if (($validated['status'] ?? null) === 'scheduled') {
      $sched = $validated['scheduled_at'] ?? $confession->scheduled_at;
      if (!$sched) {
        return response()->json([
          'message' => 'Vui lòng chọn thời gian lên lịch đăng bài.',
        ], 422);
      }
      if (Carbon::parse($sched)->isPast()) {
        return response()->json([
          'message' => 'Thời gian lên lịch phải ở tương lai.',
        ], 422);
      }
    }

    $updated = DB::transaction(function () use ($confession, $validated, $request) {
      $locked = Confession::lockForUpdate()->findOrFail($confession->id);

      $newStatus = $validated['status'] ?? $locked->status;
      $data = [];

      foreach (['status', 'category', 'content', 'admin_notes', 'facebook_post_url'] as $field) {
        if (array_key_exists($field, $validated)) {
          $data[$field] = $validated[$field];
        }
      }

      if (
        Confession::hasOriginalContentColumn() &&
        array_key_exists('content', $validated) &&
        $locked->original_content === null
      ) {
        $data['original_content'] = $locked->content;
      }

      if (array_key_exists('author_alias', $validated)) {
        $alias = trim((string) ($validated['author_alias'] ?? ''));
        $data['author_alias'] = $alias !== '' ? $alias : null;
      }

      // Assign or override #CBHCFS number: auto-assign the next sequential
      // number when moving into approved/scheduled/posted without one yet.
      if (array_key_exists('cfs_number', $validated)) {
        $data['cfs_number'] = $validated['cfs_number'];
      } elseif (in_array($newStatus, ['approved', 'scheduled', 'posted'], true) && !$locked->cfs_number) {
        $data['cfs_number'] = Confession::nextCfsNumber();
      }

      if (array_key_exists('scheduled_at', $validated)) {
        $data['scheduled_at'] = $validated['scheduled_at'] ? Carbon::parse($validated['scheduled_at']) : null;
      }

      if ($newStatus === 'scheduled') {
        $data['publish_error'] = null;
        $data['publish_attempts'] = 0;
        $data['posted_at'] = null;
      } elseif ($newStatus === 'posted') {
        if (!$locked->posted_at) {
          $data['posted_at'] = now();
        }
        $data['scheduled_at'] = null;
        $data['publish_error'] = null;
      } elseif (array_key_exists('status', $validated)) {
        $data['posted_at'] = null;
        if ($newStatus !== 'scheduled') {
          $data['scheduled_at'] = null;
        }
      }

      $data['reviewed_by'] = $request->user()->id;
      $data['reviewed_at'] = now();

      $locked->update($data);

      return $locked->fresh(self::ADMIN_RELATIONS);
    });

    return response()->json([
      'message' => 'Đã cập nhật confession.',
      'confession' => $updated,
    ]);
  }

  /**
   * POST /v1.0/admin/confessions/{id}/approve
   *
   * Supports three modes:
   * - `publish_mode = "now"` (default when FB is configured & auto-publish enabled):
   *   approves, assigns #CBHCFS number, and immediately posts to the Facebook Page.
   * - `publish_mode = "schedule"`: approves, assigns #CBHCFS number, and schedules
   *   auto-posting at `scheduled_at`.
   * - `publish_mode = "manual"`: approves & assigns #CBHCFS number only (manual copy).
   */
  public function adminApprove(Request $request, $id)
  {
    $defaultMode = $this->facebook->autoPublishOnApprove() ? 'now' : 'manual';

    $validated = $request->validate([
      'publish_mode' => ['nullable', Rule::in(['now', 'schedule', 'manual'])],
      'scheduled_at' => 'nullable|date|after:now',
      'include_alias' => 'nullable|boolean',
    ], [
      'scheduled_at.date' => 'Thời gian lên lịch không hợp lệ.',
      'scheduled_at.after' => 'Thời gian lên lịch phải ở tương lai.',
    ]);

    $mode = $validated['publish_mode'] ?? $defaultMode;
    $includeAlias = array_key_exists('include_alias', $validated)
      ? (bool) $validated['include_alias']
      : true;

    if ($mode === 'schedule' && empty($validated['scheduled_at'])) {
      return response()->json([
        'message' => 'Vui lòng chọn thời gian lên lịch đăng lên Facebook.',
      ], 422);
    }

    // Step 1: Atomically approve & guarantee a sequential #CBHCFS number.
    $confession = DB::transaction(function () use ($id, $mode, $validated, $request) {
      $locked = Confession::lockForUpdate()->findOrFail($id);
      $cfsNumber = $locked->cfs_number ?: Confession::nextCfsNumber();

      $locked->update([
        'cfs_number' => $cfsNumber,
        'status' => $mode === 'schedule' ? 'scheduled' : 'approved',
        'scheduled_at' => $mode === 'schedule' ? Carbon::parse($validated['scheduled_at']) : null,
        'publish_error' => null,
        'publish_attempts' => 0,
        'reviewed_by' => $request->user()->id,
        'reviewed_at' => now(),
      ]);

      return $locked->fresh(self::ADMIN_RELATIONS);
    });

    if ($mode === 'schedule') {
      $when = $confession->scheduled_at->timezone('Asia/Ho_Chi_Minh')->format('H:i d/m/Y');
      return response()->json([
        'message' => "Đã duyệt #CBHCFS{$confession->cfs_number} và lên lịch đăng Facebook lúc {$when}.",
        'published' => false,
        'scheduled' => true,
        'confession' => $confession,
      ]);
    }

    if ($mode === 'manual') {
      return response()->json([
        'message' => "Đã duyệt và cấp mã #CBHCFS{$confession->cfs_number}.",
        'published' => false,
        'confession' => $confession,
      ]);
    }

    // Step 2 (mode === 'now'): Publish immediately to Facebook Page.
    return $this->executeFacebookPublish($confession, $includeAlias, $request->user()->id);
  }

  /**
   * POST /v1.0/admin/confessions/{id}/schedule - schedule or reschedule an existing confession.
   */
  public function adminSchedule(Request $request, $id)
  {
    $request->merge(['publish_mode' => 'schedule']);
    return $this->adminApprove($request, $id);
  }

  /**
   * POST /v1.0/admin/confessions/{id}/publish-facebook - publish immediately to Facebook Page.
   */
  public function adminPublishToFacebook(Request $request, $id)
  {
    $validated = $request->validate([
      'include_alias' => 'nullable|boolean',
    ]);
    $includeAlias = array_key_exists('include_alias', $validated)
      ? (bool) $validated['include_alias']
      : true;

    $confession = DB::transaction(function () use ($id, $request) {
      $locked = Confession::lockForUpdate()->findOrFail($id);
      if (!$locked->cfs_number) {
        $locked->cfs_number = Confession::nextCfsNumber();
      }
      if ($locked->status === 'pending' || $locked->status === 'rejected') {
        $locked->status = 'approved';
      }
      $locked->reviewed_by = $request->user()->id;
      $locked->reviewed_at = now();
      $locked->save();
      return $locked->fresh(self::ADMIN_RELATIONS);
    });

    return $this->executeFacebookPublish($confession, $includeAlias, $request->user()->id);
  }

  /**
   * POST /v1.0/admin/confessions/publish-batch - publish multiple confessions as
   * one combined Facebook Page post (useful for Sunday batches).
   */
  public function adminPublishBatchToFacebook(Request $request)
  {
    $validated = $request->validate([
      'ids' => 'required|array|min:1|max:20',
      'ids.*' => 'integer|exists:cyo_confessions,id',
      'include_alias' => 'nullable|boolean',
    ], [
      'ids.required' => 'Vui lòng chọn ít nhất một confession.',
    ]);

    if (!$this->facebook->isConfigured()) {
      return response()->json([
        'message' => 'Chưa cấu hình FACEBOOK_PAGE_ID hoặc FACEBOOK_PAGE_ACCESS_TOKEN trên máy chủ.',
      ], 422);
    }

    $includeAlias = array_key_exists('include_alias', $validated)
      ? (bool) $validated['include_alias']
      : true;

    // Assign sequential #CBHCFS numbers to any unnumbered items first.
    $confessions = DB::transaction(function () use ($validated, $request) {
      $rows = Confession::whereIn('id', $validated['ids'])
        ->lockForUpdate()
        ->orderByRaw('cfs_number IS NULL, cfs_number ASC, id ASC')
        ->get();

      foreach ($rows as $row) {
        if (!$row->cfs_number) {
          $row->cfs_number = Confession::nextCfsNumber();
          $row->reviewed_by = $request->user()->id;
          $row->reviewed_at = now();
          $row->save();
        }
      }

      return $rows->sortBy('cfs_number')->values();
    });

    try {
      $result = $this->facebook->publishBatch($confessions, $includeAlias);
    } catch (\Throwable $e) {
      return response()->json([
        'message' => 'Đăng bài tổng hợp lên Facebook thất bại: ' . $e->getMessage(),
      ], 422);
    }

    $now = now();
    Confession::whereIn('id', $confessions->pluck('id'))->update([
      'status' => 'posted',
      'facebook_post_id' => $result['post_id'],
      'facebook_post_url' => $result['post_url'],
      'posted_at' => $now,
      'scheduled_at' => null,
      'publish_error' => null,
      'reviewed_by' => $request->user()->id,
      'reviewed_at' => $now,
    ]);

    return response()->json([
      'message' => "Đã đăng gộp {$confessions->count()} confession lên fanpage Facebook!",
      'facebook_post_id' => $result['post_id'],
      'facebook_post_url' => $result['post_url'],
      'count' => $confessions->count(),
    ]);
  }

  /**
   * POST /v1.0/admin/confessions/{id}/mark-posted - mark as published manually to Facebook.
   */
  public function adminMarkPosted(Request $request, $id)
  {
    $request->merge(['status' => 'posted']);
    return $this->adminUpdate($request, $id);
  }

  /**
   * DELETE /v1.0/admin/confessions/{id}
   */
  public function adminDestroy($id)
  {
    $confession = Confession::findOrFail($id);

    foreach ($confession->image_urls ?? [] as $url) {
      $relative = ltrim(preg_replace('#^https?://[^/]+#', '', (string) $url), '/');
      if (str_starts_with($relative, 'storage/')) {
        $relative = substr($relative, strlen('storage/'));
      }
      if ($relative !== '' && str_starts_with($relative, 'confessions/')) {
        Storage::disk('public')->delete($relative);
      }
    }

    $confession->delete();

    return response()->json(['message' => 'Đã xóa confession.']);
  }

  /**
   * Shared publish executor: keeps the confession approved even if Facebook fails
   * so admins never lose the #CBHCFS number and can retry cleanly.
   */
  private function executeFacebookPublish(Confession $confession, bool $includeAlias, int $reviewerId)
  {
    try {
      $result = $this->facebook->publishConfession($confession, $includeAlias);

      $confession->update([
        'status' => 'posted',
        'facebook_post_id' => $result['post_id'],
        'facebook_post_url' => $result['post_url'],
        'posted_at' => now(),
        'scheduled_at' => null,
        'publish_error' => null,
        'reviewed_by' => $reviewerId,
        'reviewed_at' => now(),
      ]);

      return response()->json([
        'message' => "Đã đăng #CBHCFS{$confession->cfs_number} lên fanpage Facebook!",
        'published' => true,
        'confession' => $confession->fresh(self::ADMIN_RELATIONS),
      ]);
    } catch (\Throwable $e) {
      $errorMsg = mb_substr($e->getMessage(), 0, 2000);
      $confession->update([
        'publish_attempts' => ($confession->publish_attempts ?? 0) + 1,
        'publish_error' => $errorMsg,
      ]);

      return response()->json([
        'message' => "Đã duyệt #CBHCFS{$confession->cfs_number}, nhưng đăng Facebook thất bại: {$errorMsg}",
        'published' => false,
        'publish_error' => $errorMsg,
        'confession' => $confession->fresh(self::ADMIN_RELATIONS),
      ], 200);
    }
  }
}
