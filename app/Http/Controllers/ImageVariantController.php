<?php

namespace App\Http\Controllers;

use App\Services\ImageVariantService;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ImageVariantController extends Controller
{
  public function show(Request $request, string $path, ImageVariantService $images)
  {
    $padding = (4 - strlen($path) % 4) % 4;
    $decodedPath = base64_decode(strtr($path, '-_', '+/') . str_repeat('=', $padding), true);

    if ($decodedPath === false || $decodedPath === '') {
      throw new NotFoundHttpException('Không tìm thấy ảnh.');
    }

    return $images->respond(
      $decodedPath,
      (string) $request->query('size', 'full'),
      31536000,
      (string) $request->query('format', 'original'),
      (string) $request->header('Accept', '*/*')
    );
  }
}
