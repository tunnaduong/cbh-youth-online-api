<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Inertia\Inertia;
use App\Models\Recording;

/**
 * Handles the display and management of audio recordings.
 */
class RecordingController extends Controller
{
  /**
   * Display a listing of recordings.
   */
  public function index()
  {
    $recordings = Recording::with([
      'author.profile',
      'cdnAudio',
      'cdnPreview',
    ])
      ->withCount('views')
      ->latest()
      ->get()
      ->map(function ($recording) {
        $recording->created_at_human = $recording->created_at->diffForHumans();
        return $recording;
      });

    return response()->json([
      'recordings' => $recordings
    ]);
  }

  /**
   * Display the specified recording.
   *
   * @param  \App\Models\Recording  $recording
   */
  public function show(Recording $recording)
  {
    return response()->json([
      'recording' => $recording
    ]);
  }

  /**
   * Store a newly created recording in storage.
   *
   * @param  \Illuminate\Http\Request  $request
   */
  public function store(Request $request)
  {
    $validated = $request->validate([
      'title' => 'required|string|max:255',
      'description' => 'required|string',
      'likes' => 'required|integer',
      'views' => 'required|integer',
      'duration' => 'required|string'
    ]);

    Recording::create($validated);

    return redirect()->route('recordings.index')
      ->with('success', 'Recording created successfully.');
  }

  /**
   * Remove the specified recording.
   *
   * @param  \App\Models\Recording  $recording
   */
  public function destroy(Recording $recording)
  {
    $user = auth()->user();
    if (!$user || ((int) ($recording->user_id ?? 0) !== (int) $user->id && !$user->isStaff())) {
      abort(403, 'Bạn không có quyền xóa bản ghi này.');
    }

    $recording->delete();

    return redirect()->route('recordings.index')
      ->with('success', 'Recording deleted successfully.');
  }

  /**
   * Show the form for creating a new recording.
   *
   */
  public function create()
  {
    return response()->json(['message' => 'Create recording form data']);
  }
}
