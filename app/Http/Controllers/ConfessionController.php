<?php

namespace App\Http\Controllers;

use App\Mail\ConfessionReceivedMail;
use App\Models\AuthAccount;
use App\Models\Confession;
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
 * assign sequential #CBHCFS numbers, copy formatted text and track posted state.
 */
class ConfessionController extends Controller
{
  /**
   * POST /v1.0/confessions - public anonymous submission (supports multipart
   * with optional images[] up to 4 files).
   */
  public function store(Request $request)
  {
    $validated = $request->validate([
      'agreed_rules' => 'required|accepted',
      'category' => ['nullable', Rule::in(Confession::CATEGORIES)],
      'content' => 'required|string|min:15|max:5000',
      'author_alias' => 'nullable|string|max:120',
      'platform' => ['nullable', Rule::in(Confession::PLATFORMS)],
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

    // Hash the IP with the app key so admins/logs never retain raw sender IPs
    // while still supporting abuse investigation if ever needed.
    $ipHash = $request->ip()
      ? hash_hmac('sha256', $request->ip(), (string) config('app.key'))
      : null;

    $confession = Confession::create([
      'category' => $validated['category'] ?? 'confession',
      'content' => trim($validated['content']),
      'image_urls' => $imageUrls ?: null,
      'author_alias' => $alias !== '' ? $alias : null,
      'agreed_rules' => true,
      'status' => 'pending',
      'platform' => $validated['platform'] ?? 'web',
      'ip_hash' => $ipHash,
    ]);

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
    $query = Confession::with(['reviewer:id,username'])->latest();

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
          ->orWhere('admin_notes', 'like', $term);

        if ($digits !== '') {
          $num = (int) $digits;
          $q->orWhere('cfs_number', $num)->orWhere('id', $num);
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
      'by_status' => collect(Confession::STATUSES)->mapWithKeys(fn($s) => [$s => (int) ($byStatus[$s] ?? 0)]),
      'by_category' => collect(Confession::CATEGORIES)->mapWithKeys(fn($c) => [$c => (int) ($byCategory[$c] ?? 0)]),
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
      'admin_notes' => 'nullable|string|max:2000',
      'facebook_post_url' => 'nullable|url|starts_with:https://,http://|max:500',
    ], [
      'cfs_number.unique' => 'Số confession này đã được sử dụng cho bài khác.',
      'cfs_number.min' => 'Số confession phải lớn hơn 0.',
      'facebook_post_url.url' => 'Liên kết bài đăng Facebook không hợp lệ.',
    ]);

    $updated = DB::transaction(function () use ($confession, $validated, $request) {
      $locked = Confession::lockForUpdate()->findOrFail($confession->id);

      $newStatus = $validated['status'] ?? $locked->status;
      $data = [];

      foreach (['status', 'category', 'content', 'admin_notes', 'facebook_post_url'] as $field) {
        if (array_key_exists($field, $validated)) {
          $data[$field] = $validated[$field];
        }
      }

      if (array_key_exists('author_alias', $validated)) {
        $alias = trim((string) ($validated['author_alias'] ?? ''));
        $data['author_alias'] = $alias !== '' ? $alias : null;
      }

      // Assign or override #CBHCFS number: auto-assign the next sequential
      // number when moving into approved/posted without one yet.
      if (array_key_exists('cfs_number', $validated)) {
        $data['cfs_number'] = $validated['cfs_number'];
      } elseif (in_array($newStatus, ['approved', 'posted'], true) && !$locked->cfs_number) {
        $data['cfs_number'] = Confession::nextCfsNumber();
      }

      if ($newStatus === 'posted' && !$locked->posted_at) {
        $data['posted_at'] = now();
      } elseif ($newStatus !== 'posted' && array_key_exists('status', $validated)) {
        $data['posted_at'] = null;
      }

      $data['reviewed_by'] = $request->user()->id;
      $data['reviewed_at'] = now();

      $locked->update($data);

      return $locked->fresh(['reviewer:id,username']);
    });

    return response()->json([
      'message' => 'Đã cập nhật confession.',
      'confession' => $updated,
    ]);
  }

  /**
   * POST /v1.0/admin/confessions/{id}/approve - quick approve & assign #CBHCFS number.
   */
  public function adminApprove(Request $request, $id)
  {
    $request->merge(['status' => 'approved']);
    return $this->adminUpdate($request, $id);
  }

  /**
   * POST /v1.0/admin/confessions/{id}/mark-posted - mark as published to Facebook.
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
}
