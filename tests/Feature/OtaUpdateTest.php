<?php

namespace Tests\Feature;

use App\Models\AuthAccount;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;
use ZipArchive;

class OtaUpdateTest extends TestCase
{
  protected string $testChannel = 'testing-channel';
  protected string $testRuntime = '7.4.10';
  protected string $deployToken = 'test-ota-secret-token-12345';

  protected function setUp(): void
  {
    parent::setUp();
    config(['services.ota.deploy_token' => $this->deployToken]);

    // Clean up test OTA storage directory before each test
    $otaDir = storage_path("app/ota/{$this->testChannel}");
    if (File::isDirectory($otaDir)) {
      File::deleteDirectory($otaDir);
    }
  }

  protected function tearDown(): void
  {
    $otaDir = storage_path("app/ota/{$this->testChannel}");
    if (File::isDirectory($otaDir)) {
      File::deleteDirectory($otaDir);
    }
    parent::tearDown();
  }

  public function test_manifest_returns_no_update_available_when_no_releases_exist(): void
  {
    $response = $this->withHeaders([
      'expo-platform' => 'android',
      'expo-runtime-version' => $this->testRuntime,
      'expo-channel-name' => $this->testChannel,
      'expo-protocol-version' => '1',
    ])->get('/v1.0/ota/manifest');

    $response->assertStatus(200);
    $this->assertStringContainsString('multipart/mixed', $response->headers->get('Content-Type'));
    $this->assertStringContainsString('noUpdateAvailable', $response->getContent());
  }

  public function test_manifest_returns_json_directive_when_client_does_not_request_protocol_v1(): void
  {
    $response = $this->withHeaders([
      'Accept' => 'application/json',
      'expo-platform' => 'android',
      'expo-runtime-version' => $this->testRuntime,
      'expo-channel-name' => $this->testChannel,
    ])->get('/v1.0/ota/manifest');

    $response->assertStatus(200);
    $response->assertJson([
      'directive' => [
        'type' => 'noUpdateAvailable',
      ],
    ]);
  }

  public function test_publish_requires_authorization(): void
  {
    $response = $this->postJson('/v1.0/admin/ota/publish', [
      'channel' => $this->testChannel,
      'runtime_version' => $this->testRuntime,
    ]);

    $response->assertStatus(401);
  }

  public function test_publish_accepts_valid_zip_archive_and_registers_update(): void
  {
    $zipFile = $this->createMockExportZip();

    $response = $this->withHeaders([
      'Authorization' => "Bearer {$this->deployToken}",
    ])->post('/v1.0/admin/ota/publish', [
      'channel' => $this->testChannel,
      'runtime_version' => $this->testRuntime,
      'message' => 'Test release v1',
      'archive' => $zipFile,
    ]);

    $response->assertStatus(200);
    $response->assertJsonPath('success', true);
    $response->assertJsonPath('channel', $this->testChannel);
    $response->assertJsonPath('runtime_version', $this->testRuntime);

    $updateId = $response->json('update_id');
    $this->assertNotEmpty($updateId);

    // Verify createdAt in response has ISO 8601 UTC with milliseconds and Z (required by RCTConvert NSDate:)
    $createdAt = $response->json('created_at');
    $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $createdAt);

    // Verify files on disk
    $otaDir = storage_path("app/ota/{$this->testChannel}/{$this->testRuntime}");
    $this->assertFileExists("{$otaDir}/current.json");
    $this->assertFileExists("{$otaDir}/{$updateId}/manifest_android.json");
    $this->assertFileExists("{$otaDir}/history.json");

    $current = json_decode((string) file_get_contents("{$otaDir}/current.json"), true);
    $this->assertSame($updateId, $current['update_id']);
  }

  public function test_manifest_serves_update_manifest_after_publishing(): void
  {
    $zipFile = $this->createMockExportZip();

    $publishResponse = $this->withHeaders([
      'Authorization' => "Bearer {$this->deployToken}",
    ])->post('/v1.0/admin/ota/publish', [
      'channel' => $this->testChannel,
      'runtime_version' => $this->testRuntime,
      'message' => 'Test release v1',
      'archive' => $zipFile,
    ]);

    $updateId = $publishResponse->json('update_id');

    // 1. Request manifest as expo-updates protocol v1
    $response = $this->withHeaders([
      'expo-platform' => 'android',
      'expo-runtime-version' => $this->testRuntime,
      'expo-channel-name' => $this->testChannel,
      'expo-protocol-version' => '1',
    ])->get('/v1.0/ota/manifest');

    $response->assertStatus(200);
    $this->assertStringContainsString('multipart/mixed', $response->headers->get('Content-Type'));
    $this->assertStringContainsString($updateId, $response->getContent());
    $this->assertStringContainsString("v1.0/ota/assets/{$this->testChannel}/{$this->testRuntime}/{$updateId}/", $response->getContent());

    // 2. Request manifest when client already has this update_id
    $upToDateResponse = $this->withHeaders([
      'expo-platform' => 'android',
      'expo-runtime-version' => $this->testRuntime,
      'expo-channel-name' => $this->testChannel,
      'expo-current-update-id' => $updateId,
      'expo-protocol-version' => '1',
    ])->get('/v1.0/ota/manifest');

    $upToDateResponse->assertStatus(200);
    $this->assertStringContainsString('noUpdateAvailable', $upToDateResponse->getContent());
  }

  public function test_rollback_returns_roll_back_to_embedded_directive(): void
  {
    $zipFile = $this->createMockExportZip();

    $this->withHeaders([
      'Authorization' => "Bearer {$this->deployToken}",
    ])->post('/v1.0/admin/ota/publish', [
      'channel' => $this->testChannel,
      'runtime_version' => $this->testRuntime,
      'archive' => $zipFile,
    ]);

    // Request rollback to embedded
    $rollbackResponse = $this->withHeaders([
      'Authorization' => "Bearer {$this->deployToken}",
    ])->post('/v1.0/admin/ota/rollback', [
      'channel' => $this->testChannel,
      'runtime_version' => $this->testRuntime,
      'target' => 'embedded',
    ]);

    $rollbackResponse->assertStatus(200);
    $rollbackResponse->assertJsonPath('success', true);

    // Now manifest check should return rollBackToEmbedded directive
    $response = $this->withHeaders([
      'expo-platform' => 'android',
      'expo-runtime-version' => $this->testRuntime,
      'expo-channel-name' => $this->testChannel,
      'expo-protocol-version' => '1',
    ])->get('/v1.0/ota/manifest');

    $response->assertStatus(200);
    $this->assertStringContainsString('rollBackToEmbedded', $response->getContent());
  }

  public function test_per_user_rollback_and_reupdate_via_expo_extra_params(): void
  {
    $zipFile = $this->createMockExportZip();

    $publishResponse = $this->withHeaders([
      'Authorization' => "Bearer {$this->deployToken}",
    ])->post('/v1.0/admin/ota/publish', [
      'channel' => $this->testChannel,
      'runtime_version' => $this->testRuntime,
      'archive' => $zipFile,
    ]);
    $publishResponse->assertStatus(200);
    $updateId = $publishResponse->json('update_id');

    // 1. Per-user rollback via Expo-Extra-Params without mutating expo-channel-name,
    //    ensuring commitTime is strictly greater than client's launched_ms even with clock skew.
    $futureLaunchedMs = (int) (now('UTC')->addMinutes(5)->getTimestampMs());
    $rollbackResponse = $this->withHeaders([
      'Accept' => 'application/json',
      'expo-platform' => 'android',
      'expo-runtime-version' => $this->testRuntime,
      'expo-channel-name' => $this->testChannel,
      'expo-extra-params' => "rollback=\"1\", launched_ms=\"{$futureLaunchedMs}\"",
    ])->get('/v1.0/ota/manifest');

    $rollbackResponse->assertStatus(200);
    $rollbackResponse->assertJsonPath('directive.type', 'rollBackToEmbedded');
    $commitTimeStr = $rollbackResponse->json('directive.parameters.commitTime');
    $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $commitTimeStr);
    $commitTimeMs = \Illuminate\Support\Carbon::parse($commitTimeStr)->utc()->getTimestampMs();
    $this->assertGreaterThan($futureLaunchedMs, $commitTimeMs);

    // 2. Per-user re-update via Expo-Extra-Params returns a fresh manifest id and bumped createdAt
    //    strictly greater than embedded_ms, while keeping real asset URLs pointing at $updateId.
    $reupdateResponse = $this->withHeaders([
      'Accept' => 'application/json',
      'expo-platform' => 'android',
      'expo-runtime-version' => $this->testRuntime,
      'expo-channel-name' => $this->testChannel,
      'expo-current-update-id' => $updateId,
      'expo-extra-params' => "reupdate=\"1\", embedded_ms=\"{$commitTimeMs}\"",
    ])->get('/v1.0/ota/manifest');

    $reupdateResponse->assertStatus(200);
    $reupdateId = $reupdateResponse->json('id');
    $this->assertNotEmpty($reupdateId);
    $this->assertNotEquals($updateId, $reupdateId);
    $reupdateCreatedAtMs = \Illuminate\Support\Carbon::parse($reupdateResponse->json('createdAt'))->utc()->getTimestampMs();
    $this->assertGreaterThan($commitTimeMs, $reupdateCreatedAtMs);
    $this->assertStringContainsString(
      "v1.0/ota/assets/{$this->testChannel}/{$this->testRuntime}/{$updateId}/",
      (string) $reupdateResponse->json('launchAsset.url')
    );
  }

  public function test_asset_streaming_and_path_traversal_prevention(): void
  {
    $zipFile = $this->createMockExportZip();

    $publishResponse = $this->withHeaders([
      'Authorization' => "Bearer {$this->deployToken}",
    ])->post('/v1.0/admin/ota/publish', [
      'channel' => $this->testChannel,
      'runtime_version' => $this->testRuntime,
      'archive' => $zipFile,
    ]);

    $updateId = $publishResponse->json('update_id');

    // 1. Valid asset request
    $assetResponse = $this->get("/v1.0/ota/assets/{$this->testChannel}/{$this->testRuntime}/{$updateId}/bundle.js");
    $assetResponse->assertStatus(200);
    $this->assertStringContainsString('immutable', $assetResponse->headers->get('Cache-Control'));
    $this->assertSame('console.log("hello world");', file_get_contents($assetResponse->getFile()->getPathname()));

    // 2. Directory traversal attempt
    $attackResponse = $this->get("/v1.0/ota/assets/{$this->testChannel}/{$this->testRuntime}/{$updateId}/../../../../etc/passwd");
    $attackResponse->assertStatus(404);
  }

  public function test_multiple_ota_channels_remain_isolated(): void
  {
    $channelProd = 'test-prod';
    $channelPrev = 'test-preview';

    $zipProd = $this->createMockExportZip();
    $zipPrev = $this->createMockExportZip();

    try {
      // 1. Publish to test-prod
      $resProd = $this->withHeaders([
        'Authorization' => "Bearer {$this->deployToken}",
      ])->post('/v1.0/admin/ota/publish', [
        'channel' => $channelProd,
        'runtime_version' => $this->testRuntime,
        'message' => 'Prod release',
        'archive' => $zipProd,
      ]);
      $resProd->assertStatus(200);
      $prodUpdateId = $resProd->json('update_id');

      // 2. Publish to test-preview
      $resPrev = $this->withHeaders([
        'Authorization' => "Bearer {$this->deployToken}",
      ])->post('/v1.0/admin/ota/publish', [
        'channel' => $channelPrev,
        'runtime_version' => $this->testRuntime,
        'message' => 'Preview release',
        'archive' => $zipPrev,
      ]);
      $resPrev->assertStatus(200);
      $prevUpdateId = $resPrev->json('update_id');

      $this->assertNotEquals($prodUpdateId, $prevUpdateId);

      // 3. Query manifest for test-prod
      $manifestProd = $this->withHeaders([
        'expo-platform' => 'android',
        'expo-runtime-version' => $this->testRuntime,
        'expo-channel-name' => $channelProd,
        'expo-protocol-version' => '1',
      ])->get('/v1.0/ota/manifest');
      $manifestProd->assertStatus(200);
      $this->assertStringContainsString($prodUpdateId, $manifestProd->getContent());
      $this->assertStringNotContainsString($prevUpdateId, $manifestProd->getContent());

      // 4. Query manifest for test-preview
      $manifestPrev = $this->withHeaders([
        'expo-platform' => 'android',
        'expo-runtime-version' => $this->testRuntime,
        'expo-channel-name' => $channelPrev,
        'expo-protocol-version' => '1',
      ])->get('/v1.0/ota/manifest');
      $manifestPrev->assertStatus(200);
      $this->assertStringContainsString($prevUpdateId, $manifestPrev->getContent());
      $this->assertStringNotContainsString($prodUpdateId, $manifestPrev->getContent());

      // 5. Query manifest for an unpublished channel
      $manifestOther = $this->withHeaders([
        'expo-platform' => 'android',
        'expo-runtime-version' => $this->testRuntime,
        'expo-channel-name' => 'test-other',
        'expo-protocol-version' => '1',
      ])->get('/v1.0/ota/manifest');
      $manifestOther->assertStatus(200);
      $this->assertStringContainsString('noUpdateAvailable', $manifestOther->getContent());
    } finally {
      if (File::isDirectory(storage_path("app/ota/{$channelProd}"))) {
        File::deleteDirectory(storage_path("app/ota/{$channelProd}"));
      }
      if (File::isDirectory(storage_path("app/ota/{$channelPrev}"))) {
        File::deleteDirectory(storage_path("app/ota/{$channelPrev}"));
      }
    }
  }

  /**
   * Helper to build a mock exported Expo dist zip archive.
   */
  protected function createMockExportZip(): UploadedFile
  {
    $tempZipPath = tempnam(sys_get_temp_dir(), 'ota_zip_') . '.zip';
    $zip = new ZipArchive();
    $zip->open($tempZipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);

    $metadata = [
      'version' => 0,
      'bundler' => 'metro',
      'fileMetadata' => [
        'android' => [
          'bundle' => 'bundle.js',
          'assets' => [
            [
              'path' => 'assets/icon.png',
              'ext' => 'png',
            ],
          ],
        ],
      ],
    ];

    $zip->addFromString('metadata.json', json_encode($metadata));
    $zip->addFromString('bundle.js', 'console.log("hello world");');
    $zip->addFromString('assets/icon.png', 'fake-image-bytes');
    $zip->close();

    return new UploadedFile($tempZipPath, 'dist.zip', 'application/zip', null, true);
  }
}
