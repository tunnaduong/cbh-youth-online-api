<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
  public function up(): void
  {
    if (!DB::table('cyo_ad_slots')->where('placement', 'instant-message')->exists()) {
      DB::table('cyo_ad_slots')->insert([
        'name' => 'Adsterra Instant Message (Social Bar)',
        'placement' => 'instant-message',
        'image_url' => null,
        'link_url' => null,
        'alt_text' => 'Adsterra Instant Message',
        'html_code' => '<script src="https://bicea.org/14/7340e87d9ddbe42b3695cd5cd119ca77" data-cfasync="false" async></script>',
        'is_active' => true,
        'priority' => 10,
        'created_at' => now(),
        'updated_at' => now(),
      ]);
    }
  }

  public function down(): void
  {
    DB::table('cyo_ad_slots')
      ->where('placement', 'instant-message')
      ->where('name', 'Adsterra Instant Message (Social Bar)')
      ->delete();
  }
};
