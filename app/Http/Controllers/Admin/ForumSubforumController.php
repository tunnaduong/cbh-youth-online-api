<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ForumSubforum;
use App\Models\ForumCategory;
use Illuminate\Http\Request;

/**
 * Handles the administration of forum subforums.
 */
class ForumSubforumController extends Controller
{
  /**
   * Display a listing of the forum subforums.
   */
  public function index(Request $request)
  {
    $categoryId = $request->query('main_category_id');
    $search = trim((string) $request->query('search', ''));

    $query = ForumSubforum::with(['mainCategory'])
      ->withCount('topics');

    if ($categoryId) {
      $query->where('main_category_id', $categoryId);
    }

    if ($search !== '') {
      $query->where(function ($q) use ($search) {
        $q->where('name', 'like', "%{$search}%")
          ->orWhere('description', 'like', "%{$search}%");
      });
    }

    $subforums = $query->orderBy('arrange')->orderBy('id')->get();
    $categories = ForumCategory::orderBy('arrange')->orderBy('id')->get();

    return response()->json([
      'subforums' => $subforums,
      'categories' => $categories,
    ]);
  }

  /**
   * Store a newly created forum subforum in storage.
   */
  public function store(Request $request)
  {
    $validated = $request->validate([
      'name' => 'required|string|max:255',
      'description' => 'nullable|string',
      'seo_description' => 'nullable|string|max:500',
      'main_category_id' => 'required|exists:cyo_forum_main_categories,id',
      'arrange' => 'nullable|integer|min:0',
      'role_restriction' => 'nullable|string|max:100',
      'background_image' => 'nullable|string|max:500',
      'active' => 'boolean',
      'pinned' => 'boolean',
    ]);

    if (!isset($validated['arrange'])) {
      $validated['arrange'] = (int) ForumSubforum::where('main_category_id', $validated['main_category_id'])->max('arrange') + 1;
    }

    $subforum = ForumSubforum::create($validated);

    return response()->json([
      'message' => 'Diễn đàn con đã được tạo thành công.',
      'subforum' => $subforum->load('mainCategory')->loadCount('topics'),
    ], 201);
  }

  /**
   * Update the specified forum subforum in storage.
   */
  public function update(Request $request, ForumSubforum $subforum)
  {
    $validated = $request->validate([
      'name' => 'required|string|max:255',
      'description' => 'nullable|string',
      'seo_description' => 'nullable|string|max:500',
      'main_category_id' => 'required|exists:cyo_forum_main_categories,id',
      'arrange' => 'nullable|integer|min:0',
      'role_restriction' => 'nullable|string|max:100',
      'background_image' => 'nullable|string|max:500',
      'active' => 'boolean',
      'pinned' => 'boolean',
    ]);

    $subforum->update($validated);

    return response()->json([
      'message' => 'Diễn đàn con đã được cập nhật thành công.',
      'subforum' => $subforum->fresh()->load('mainCategory')->loadCount('topics'),
    ]);
  }

  /**
   * Remove the specified forum subforum from storage.
   */
  public function destroy(ForumSubforum $subforum)
  {
    if ($subforum->topics()->exists()) {
      return response()->json([
        'message' => 'Không thể xóa diễn đàn con đang có bài viết. Hãy xóa hoặc di chuyển các bài viết trước.',
      ], 422);
    }

    $subforum->delete();

    return response()->json([
      'message' => 'Diễn đàn con đã được xóa thành công.',
    ]);
  }
}
