<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// Yoyo AI shows the verified tick next to its name (it was created before
// SeedAiChatAccount set it on existing profiles).
return new class extends Migration {
  public function up(): void
  {
    $aiIds = DB::table('cyo_auth_accounts')->where('is_ai', true)->pluck('id');
    if ($aiIds->isNotEmpty()) {
      DB::table('cyo_user_profiles')->whereIn('auth_account_id', $aiIds)->update(['verified' => '1']);
    }
  }

  public function down(): void
  {
    // Left verified: there is no record of the previous value.
  }
};
