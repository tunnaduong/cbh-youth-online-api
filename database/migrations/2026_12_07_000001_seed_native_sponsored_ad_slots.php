<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Moves the two web native-ad boxes that were hard-coded in the Next.js app
 * into /admin/ads: "Nội dung được tài trợ" (post-sponsored) and the
 * "Gợi ý dành cho bạn" box under related posts (related-posts-native).
 * Each is seeded with the Adsterra Native Banner script it showed before.
 */
return new class extends Migration {
  private const NATIVE_BANNER = '<div id="container-d75e1be3578406d08612b5cc3623fa29"></div>' . "\n"
    . '<script async="async" data-cfasync="false" src="https://pl32171519.profitableratecpmnetwork.com/d75e1be3578406d08612b5cc3623fa29/invoke.js"></script>';

  private const SLOTS = [
    'post-sponsored' => 'Adsterra Native Banner - Nội dung được tài trợ',
    'related-posts-native' => 'Adsterra Native Banner - Gợi ý dành cho bạn',
  ];

  public function up(): void
  {
    foreach (self::SLOTS as $placement => $name) {
      if (DB::table('cyo_ad_slots')->where('placement', $placement)->exists()) {
        continue;
      }
      DB::table('cyo_ad_slots')->insert([
        'name' => $name,
        'placement' => $placement,
        'image_url' => null,
        'link_url' => null,
        'alt_text' => 'Adsterra Native Banner',
        'html_code' => self::NATIVE_BANNER,
        'is_active' => true,
        'priority' => 10,
        'created_at' => now(),
        'updated_at' => now(),
      ]);
    }
  }

  public function down(): void
  {
    foreach (self::SLOTS as $placement => $name) {
      DB::table('cyo_ad_slots')->where('placement', $placement)->where('name', $name)->delete();
    }
  }
};
