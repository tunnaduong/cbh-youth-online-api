<?php

namespace App\Http\Controllers;

use App\Jobs\ProcessImageCompression;
use App\Jobs\ProcessVideoCompression;
use App\Models\UserContent;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * Handles the uploading, showing, and deleting of user-generated content.
 */
class FileUploadController extends Controller
{
  /**
   * Display the specified resource.
   *
   * @param  int  $id
   * @return \Illuminate\Http\JsonResponse
   */
  public function show($id)
  {
    $content = UserContent::find($id);

    if (!$content) {
      return response()->json(['error' => 'Content not found'], 404);
    }

    return response()->json($content, 200);
  }

  /**
   * Handle the upload of a file.
   *
   * @param  \Illuminate\Http\Request  $request
   * @return \Illuminate\Http\JsonResponse
   */
  public function upload(Request $request)
  {
    $user = $request->user();
    if (!$user) {
      return response()->json(['error' => 'User not authenticated'], 401);
    }

    $request->validate([
      'file' => 'required|file|max:51200|mimes:jpg,jpeg,png,gif,webp,bmp,heic,heif,mp4,mov,avi,mkv,webm,mp3,wav,ogg,m4a,txt,doc,docx,xls,xlsx,ppt,pptx,pdf',
      'uid' => 'nullable|integer',
    ], [
      'file.max' => 'Tệp quá lớn. Kích thước tối đa là 50MB.',
      'file.mimes' => 'Định dạng tệp không được phép tải lên.',
    ]);

    $file = $request->file('file');
    $extension = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?: '');
    $folder = 'others';

    switch ($extension) {
      case 'jpg':
      case 'jpeg':
      case 'png':
      case 'gif':
      case 'webp':
      case 'bmp':
      case 'heic':
      case 'heif':
        $folder = 'images';
        break;

      case 'mp4':
      case 'avi':
      case 'mov':
      case 'mkv':
      case 'webm':
        $folder = 'videos';
        break;

      case 'mp3':
      case 'wav':
      case 'ogg':
      case 'm4a':
        $folder = 'sounds';
        break;

      case 'txt':
      case 'doc':
      case 'docx':
      case 'xls':
      case 'xlsx':
      case 'ppt':
      case 'pptx':
      case 'pdf':
        $folder = 'documents';
        break;

      default:
        return response()->json(['message' => 'Định dạng tệp không được phép tải lên.'], 422);
    }

    $originalName = pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME);
    $fileName = time() . '_' . Str::random(6) . '_' . (Str::slug($originalName) ?: 'file') . '.' . $extension;

    $path = $file->storeAs($folder, $fileName, 'public');

    // Always bind uploaded content to the authenticated user rather than trusting client-supplied uid.
    $userId = $user->id;

    $isVideo = $folder === 'videos';
    $isImage = $folder === 'images';

    $data = [
      'user_id'      => $userId,
      'file_name'    => $fileName,
      'file_path'    => $path,
      'file_type'    => $file->getMimeType(),
      'file_size'    => $file->getSize(),
      // Videos arrive already compressed by the client (720p H.264), so
      // there is no server-side processing left to wait for.
      'video_status' => $isVideo ? 'completed' : null,
    ];

    $userContent = UserContent::create($data);

    if ($isVideo) {
      // Server-side compression is obsolete: the web and mobile clients now
      // compress photos and videos before uploading. Kept (not deleted) in
      // case it is ever needed again - re-enable together with the
      // 'pending' status above.
      // ProcessVideoCompression::dispatch($path, $userContent->id);
      //
      // // Refresh to get updated size/status after job runs (sync queue runs inline)
      // $userContent->refresh();

      return response()->json([
        'message'      => $userContent->video_status === 'completed'
          ? 'Upload video thành công!'
          : 'Upload video thành công! Video đang được xử lý.',
        'id'           => $userContent->id,
        'path'         => Storage::url($userContent->file_path),
        'video_status' => $userContent->video_status,
      ], 201);
    }

    if ($isImage) {
      // Obsolete: photos are compressed by the client before upload (see the
      // note on videos above).
      // ProcessImageCompression::dispatch($path, $userContent->id);
      //
      // $userContent->refresh();
    }

    return response()->json([
      'message' => 'Upload ảnh thành công!',
      'id'      => $userContent->id,
      'path'    => Storage::url($userContent->file_path),
    ], 201);
  }

  /**
   * Remove the specified resource from storage.
   *
   * @param  int  $id
   * @return \Illuminate\Http\JsonResponse
   */
  public function destroy($id)
  {
    $content = UserContent::findOrFail($id);
    $user = Auth::user();
    if (!$user || ((int) $content->user_id !== (int) $user->id && !$user->isStaff())) {
      return response()->json(['message' => 'Bạn không có quyền xóa tệp này.'], 403);
    }

    $content->delete();

    return response()->json(['message' => 'Content deleted successfully.'], Response::HTTP_OK);
  }
}
