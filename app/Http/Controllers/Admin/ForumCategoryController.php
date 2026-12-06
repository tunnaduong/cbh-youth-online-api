<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ForumCategory;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Handles the administration of forum categories.
 */
class ForumCategoryController extends Controller
{
  /**
   * Display a listing of the forum categories with their subforums.
   */
  public function index(Request $request)
  {
    $search = trim((string) $request->query('search', ''));

    $query = ForumCategory::with([
      'subforums' => function ($q) {
        $q->withCount('topics')->orderBy('arrange')->orderBy('id');
      }
    ])->withCount('subforums');

    if ($search !== '') {
      $query->where(function ($q) use ($search) {
        $q->where('name', 'like', "%{$search}%")
          ->orWhere('description', 'like', "%{$search}%")
          ->orWhere('slug', 'like', "%{$search}%");
      });
    }

    $categories = $query->orderBy('arrange')->orderBy('id')->get();

    return response()->json([
      'categories' => $categories,
    ]);
  }

  /**
   * Store a newly created forum category in storage.
   */
  public function store(Request $request)
  {
    $validated = $request->validate([
      'name' => 'required|string|max:255',
      'slug' => 'nullable|string|max:255|unique:cyo_forum_main_categories,slug',
      'description' => 'nullable|string',
      'seo_description' => 'nullable|string|max:500',
      'arrange' => 'nullable|integer|min:0',
      'role_restriction' => 'nullable|string|max:100',
      'background_image' => 'nullable|string|max:500',
    ]);

    if (empty($validated['slug'])) {
      $validated['slug'] = Str::slug($validated['name']);
    }
    if (!isset($validated['arrange'])) {
      $validated['arrange'] = (int) ForumCategory::max('arrange') + 1;
    }

    $category = ForumCategory::create($validated);

    return response()->json([
      'message' => 'Danh mục đã được tạo thành công.',
      'category' => $category->loadCount('subforums'),
    ], 201);
  }

  /**
   * Update the specified forum category in storage.
   */
  public function update(Request $request, ForumCategory $category)
  {
    $validated = $request->validate([
      'name' => 'required|string|max:255',
      'slug' => 'nullable|string|max:255|unique:cyo_forum_main_categories,slug,' . $category->id,
      'description' => 'nullable|string',
      'seo_description' => 'nullable|string|max:500',
      'arrange' => 'nullable|integer|min:0',
      'role_restriction' => 'nullable|string|max:100',
      'background_image' => 'nullable|string|max:500',
    ]);

    if (empty($validated['slug'])) {
      $validated['slug'] = Str::slug($validated['name']);
    }

    $category->update($validated);

    return response()->json([
      'message' => 'Danh mục đã được cập nhật thành công.',
      'category' => $category->fresh()->loadCount('subforums'),
    ]);
  }

  /**
   * Remove the specified forum category from storage.
   */
  public function destroy(ForumCategory $category)
  {
    if ($category->subforums()->exists()) {
      return response()->json([
        'message' => 'Không thể xóa danh mục đang có diễn đàn con. Hãy xóa hoặc di chuyển các diễn đàn con trước.',
      ], 422);
    }

    $category->delete();

    return response()->json([
      'message' => 'Danh mục đã được xóa thành công.',
    ]);
  }
}
