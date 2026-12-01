<?php

use App\Services\GameProxyService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // GameProxyService::ensureTable() may have made it already on first use.
        if (Schema::hasTable('cyo_game_player_states')) {
            return;
        }

        Schema::create('cyo_game_player_states', function (Blueprint $table) {
            GameProxyService::defineTable($table);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cyo_game_player_states');
    }
};
