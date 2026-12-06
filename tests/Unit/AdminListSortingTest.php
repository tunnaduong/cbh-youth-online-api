<?php

namespace Tests\Unit;

use App\Http\Controllers\Admin\AdminPanelController;
use App\Http\Controllers\Admin\ModerationController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AdminListSortingTest extends TestCase
{
  protected function setUp(): void
  {
    parent::setUp();

    Config::set('database.default', 'sqlite');
    Config::set('database.connections.sqlite.database', ':memory:');
    DB::purge('sqlite');
    DB::reconnect('sqlite');

    Schema::create('cyo_auth_accounts', function (Blueprint $table) {
      $table->bigIncrements('id');
      $table->string('username')->nullable();
      $table->timestamps();
    });

    Schema::create('cyo_forum_subforums', function (Blueprint $table) {
      $table->bigIncrements('id');
      $table->string('name')->nullable();
      $table->timestamps();
    });

    Schema::create('cyo_topics', function (Blueprint $table) {
      $table->bigIncrements('id');
      $table->unsignedBigInteger('subforum_id')->nullable();
      $table->unsignedBigInteger('user_id');
      $table->string('title')->nullable();
      $table->text('description')->nullable();
      $table->boolean('pinned')->default(false);
      $table->boolean('hidden')->default(false);
      $table->string('privacy')->default('public');
      $table->boolean('anonymous')->default(false);
      $table->unsignedBigInteger('cdn_image_id')->nullable();
      $table->unsignedBigInteger('cdn_document_id')->nullable();
      $table->unsignedBigInteger('cdn_video_id')->nullable();
      $table->timestamps();
    });

    Schema::create('cyo_topic_comments', function (Blueprint $table) {
      $table->bigIncrements('id');
      $table->unsignedBigInteger('topic_id');
      $table->unsignedBigInteger('user_id');
      $table->text('comment')->nullable();
      $table->timestamps();
    });

    Schema::create('cyo_moderation_queue', function (Blueprint $table) {
      $table->bigIncrements('id');
      $table->string('content_type');
      $table->unsignedBigInteger('content_id');
      $table->unsignedBigInteger('user_id');
      $table->text('content_snapshot');
      $table->string('status')->default('pending');
      $table->string('ai_verdict')->nullable();
      $table->text('ai_reason')->nullable();
      $table->unsignedBigInteger('reviewed_by')->nullable();
      $table->text('reviewer_note')->nullable();
      $table->timestamp('reviewed_at')->nullable();
      $table->timestamps();
    });

    DB::table('cyo_auth_accounts')->insert([
      'id' => 1,
      'username' => 'tester',
      'created_at' => '2026-12-01 00:00:00',
      'updated_at' => '2026-12-01 00:00:00',
    ]);
  }

  public function test_moderation_queue_orders_newest_first_by_default_and_supports_oldest(): void
  {
    DB::table('cyo_topics')->insert([
      [
        'id' => 1,
        'user_id' => 1,
        'title' => 'First',
        'description' => 'a',
        'created_at' => '2026-12-01 10:00:00',
        'updated_at' => '2026-12-01 10:00:00',
      ],
      [
        'id' => 2,
        'user_id' => 1,
        'title' => 'Second',
        'description' => 'b',
        'created_at' => '2026-12-02 10:00:00',
        'updated_at' => '2026-12-02 10:00:00',
      ],
      [
        'id' => 3,
        'user_id' => 1,
        'title' => 'Third',
        'description' => 'c',
        'created_at' => '2026-12-03 10:00:00',
        'updated_at' => '2026-12-03 10:00:00',
      ],
    ]);

    DB::table('cyo_moderation_queue')->insert([
      [
        'id' => 10,
        'content_type' => 'topic',
        'content_id' => 2,
        'user_id' => 1,
        'content_snapshot' => json_encode(['body' => 'middle']),
        'status' => 'pending',
        'created_at' => '2026-12-02 10:00:00',
        'updated_at' => '2026-12-02 10:00:00',
      ],
      [
        'id' => 11,
        'content_type' => 'topic',
        'content_id' => 1,
        'user_id' => 1,
        'content_snapshot' => json_encode(['body' => 'oldest']),
        'status' => 'pending',
        'created_at' => '2026-12-01 10:00:00',
        'updated_at' => '2026-12-01 10:00:00',
      ],
      [
        'id' => 12,
        'content_type' => 'topic',
        'content_id' => 3,
        'user_id' => 1,
        'content_snapshot' => json_encode(['body' => 'newest']),
        'status' => 'pending',
        'created_at' => '2026-12-03 10:00:00',
        'updated_at' => '2026-12-03 10:00:00',
      ],
    ]);

    $controller = new ModerationController();

    $defaultRes = $controller->index(Request::create('/v1.0/admin/moderation', 'GET', ['status' => 'pending']));
    $newestRes = $controller->index(Request::create('/v1.0/admin/moderation', 'GET', ['status' => 'pending', 'sort' => 'newest']));
    $oldestRes = $controller->index(Request::create('/v1.0/admin/moderation', 'GET', ['status' => 'pending', 'sort' => 'oldest']));

    $this->assertSame([12, 10, 11], array_column($defaultRes->getData(true)['data'], 'id'));
    $this->assertSame([12, 10, 11], array_column($newestRes->getData(true)['data'], 'id'));
    $this->assertSame([11, 10, 12], array_column($oldestRes->getData(true)['data'], 'id'));
  }

  public function test_admin_topics_orders_by_created_at_newest_and_supports_oldest(): void
  {
    DB::table('cyo_topics')->insert([
      [
        'id' => 100,
        'user_id' => 1,
        'title' => 'Imported older timestamp with higher id',
        'description' => 'old',
        'created_at' => '2026-12-01 08:00:00',
        'updated_at' => '2026-12-01 08:00:00',
      ],
      [
        'id' => 50,
        'user_id' => 1,
        'title' => 'Newest timestamp',
        'description' => 'new',
        'created_at' => '2026-12-03 08:00:00',
        'updated_at' => '2026-12-03 08:00:00',
      ],
      [
        'id' => 75,
        'user_id' => 1,
        'title' => 'Middle timestamp',
        'description' => 'mid',
        'created_at' => '2026-12-02 08:00:00',
        'updated_at' => '2026-12-02 08:00:00',
      ],
    ]);

    $controller = new AdminPanelController();

    $defaultRes = $controller->topics(Request::create('/v1.0/admin/topics', 'GET'));
    $newestRes = $controller->topics(Request::create('/v1.0/admin/topics', 'GET', ['sort' => 'newest']));
    $oldestRes = $controller->topics(Request::create('/v1.0/admin/topics', 'GET', ['sort' => 'oldest']));

    $this->assertSame([50, 75, 100], array_column($defaultRes->getData(true)['data'], 'id'));
    $this->assertSame([50, 75, 100], array_column($newestRes->getData(true)['data'], 'id'));
    $this->assertSame([100, 75, 50], array_column($oldestRes->getData(true)['data'], 'id'));
  }
}
