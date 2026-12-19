<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;
use Intervention\Image\Facades\Image;
use Symfony\Component\Process\Process;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Serves immutable, cached WebP variants of public raster images.
 * Animated GIFs are resized with ImageMagick so animation is preserved.
 */
class ImageVariantService
{
  public const MAX_DIMENSION = 2400;
  private const WEBP_QUALITY = 82;

  public static function urlForPath(string $path, string $size = 'full', string $format = 'original', bool $absolute = true): string
  {
    $token = rtrim(strtr(base64_encode(ltrim($path, '/')), '+/', '-_'), '=');
    $url = '/v1.0/images/' . $token . '?size=' . rawurlencode($size) . '&format=' . rawurlencode($format);
    return $absolute ? rtrim((string) config('app.url'), '/') . $url : $url;
  }

  public function respond(
    string $path,
    string $size = 'full',
    int $cacheSeconds = 31536000,
    string $format = 'original',
    string $accept = '*/*'
  ): BinaryFileResponse
  {
    [$width, $height] = $this->parseSize($size);
    if (!in_array($format, ['original', 'auto', 'webp'], true)) {
      throw new UnprocessableEntityHttpException('format chỉ hỗ trợ original, auto hoặc webp.');
    }

    if (str_contains($path, '..') || str_starts_with($path, '/') || !preg_match('/^[A-Za-z0-9._\/-]+$/', $path)) {
      throw new NotFoundHttpException('Không tìm thấy ảnh.');
    }

    $disk = Storage::disk('public');
    if (!$disk->exists($path)) {
      throw new NotFoundHttpException('Không tìm thấy ảnh.');
    }

    $sourcePath = $disk->path($path);
    $mime = strtolower((string) (mime_content_type($sourcePath) ?: ''));
    if (!str_starts_with($mime, 'image/')) {
      throw new NotFoundHttpException('Không tìm thấy ảnh.');
    }

    // GD / Intervention Image v2 only processes the first GIF frame. Keep GIF
    // output animated, and use ImageMagick for dimensioned variants.
    if ($mime === 'image/gif') {
      if ($width === null || $height === null) {
        return $this->fileResponse($sourcePath, $mime, $cacheSeconds);
      }

      return $this->gifVariantResponse($path, $sourcePath, $width, $height, $cacheSeconds);
    }

    // These formats are passed through unchanged because this service does
    // not have safe animated/vector decoders for them.
    if (in_array($mime, ['image/svg+xml', 'image/avif'], true)) {
      return $this->fileResponse($sourcePath, $mime, $cacheSeconds);
    }

    $dimensions = @getimagesize($sourcePath);
    if (!$dimensions || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/bmp', 'image/x-ms-bmp'], true)) {
      throw new NotFoundHttpException('Định dạng ảnh không được hỗ trợ.');
    }

    $useWebp = $format === 'webp' || ($format === 'auto' && str_contains(strtolower($accept), 'image/webp'));
    if (!$useWebp && $format === 'original' && $width === null && $height === null) {
      return $this->fileResponse($sourcePath, $mime, $cacheSeconds);
    }

    $outputFormat = $useWebp
      ? 'webp'
      : match ($mime) {
        'image/png' => 'png',
        'image/webp' => 'webp',
        default => 'jpg',
      };
    $outputMime = match ($outputFormat) {
      'webp' => 'image/webp',
      'png' => 'image/png',
      default => 'image/jpeg',
    };

    $targetWidth = $width ?? (int) $dimensions[0];
    $targetHeight = $height ?? (int) $dimensions[1];
    $cacheKey = hash('sha256', implode('|', [
      $path,
      filesize($sourcePath),
      filemtime($sourcePath),
      $targetWidth,
      $targetHeight,
      $outputFormat,
      self::WEBP_QUALITY,
    ]));
    $variantPath = 'image-variants/' . $cacheKey . '.' . $outputFormat;

    if (!$disk->exists($variantPath)) {
      try {
        $image = Image::make($sourcePath);
        if ($width !== null && $height !== null) {
          $image->fit($targetWidth, $targetHeight);
        } elseif ($width !== null) {
          $image->resize($targetWidth, null, function ($constraint) {
            $constraint->aspectRatio();
            $constraint->upsize();
          });
        } elseif ($height !== null) {
          $image->resize(null, $targetHeight, function ($constraint) {
            $constraint->aspectRatio();
            $constraint->upsize();
          });
        }

        $disk->put($variantPath, (string) $image->encode($outputFormat, self::WEBP_QUALITY));
      } catch (\Throwable $exception) {
        report($exception);
        throw new UnprocessableEntityHttpException('Không thể chuyển đổi ảnh sang WebP.');
      }
    }

    return $this->fileResponse($disk->path($variantPath), $outputMime, $cacheSeconds);
  }

  private function parseSize(string $size): array
  {
    if ($size === '' || $size === 'full') {
      return [null, null];
    }

    if (!preg_match('/^(\d{1,4})x(\d{1,4})$/', $size, $matches)) {
      throw new UnprocessableEntityHttpException('size phải là full hoặc dạng WIDTHxHEIGHT, ví dụ 300x300.');
    }

    $width = (int) $matches[1];
    $height = (int) $matches[2];
    if ($width < 1 || $height < 1 || $width > self::MAX_DIMENSION || $height > self::MAX_DIMENSION) {
      throw new UnprocessableEntityHttpException('Kích thước ảnh phải nằm trong khoảng 1 đến ' . self::MAX_DIMENSION . ' pixel.');
    }

    return [$width, $height];
  }

  private function gifVariantResponse(string $path, string $sourcePath, int $width, int $height, int $cacheSeconds): BinaryFileResponse
  {
    $disk = Storage::disk('public');
    $cacheKey = hash('sha256', implode('|', [
      $path,
      filesize($sourcePath),
      filemtime($sourcePath),
      $width,
      $height,
      'gif',
    ]));
    $variantPath = 'image-variants/' . $cacheKey . '.gif';

    if (!$disk->exists($variantPath)) {
      $disk->makeDirectory('image-variants');
      $outputPath = $disk->path($variantPath);

      try {
        $process = new Process([
          env('IMAGEMAGICK_CONVERT_BINARY', 'convert'),
          $sourcePath,
          '-coalesce',
          '-resize',
          $width . 'x' . $height . '^',
          '-gravity',
          'center',
          '-extent',
          $width . 'x' . $height,
          '-layers',
          'Optimize',
          $outputPath,
        ]);
        $process->setTimeout(30);
        $process->run();

        if ($process->isSuccessful() && is_file($outputPath)) {
          return $this->fileResponse($outputPath, 'image/gif', $cacheSeconds);
        }

        Log::warning('Unable to resize animated GIF; serving original', [
          'image_path' => $path,
          'error' => trim($process->getErrorOutput()),
        ]);
      } catch (\Throwable $exception) {
        Log::warning('Error resizing animated GIF; serving original', [
          'image_path' => $path,
          'error' => $exception->getMessage(),
        ]);
      }
    }

    return $this->fileResponse($sourcePath, 'image/gif', $cacheSeconds);
  }

  private function fileResponse(string $filePath, string $mime, int $cacheSeconds): BinaryFileResponse
  {
    $response = response()->file($filePath, [
      'Content-Type' => $mime,
      'Cache-Control' => 'public, max-age=' . max(0, $cacheSeconds) . ($cacheSeconds >= 31536000 ? ', immutable' : ''),
      'ETag' => '"' . hash_file('sha256', $filePath) . '"',
      'Vary' => 'Accept',
    ]);
    $response->setLastModified(\Illuminate\Support\Carbon::createFromTimestamp(filemtime($filePath)));

    return $response;
  }
}
