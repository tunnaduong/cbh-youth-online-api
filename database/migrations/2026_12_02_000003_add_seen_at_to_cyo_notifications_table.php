<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * `seen_at`: the user opened the notifications tab while this notification
 * was there. Separate from `read_at` (the user opened that notification), so
 * the bell badge can clear without marking everything read.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cyo_notifications', function (Blueprint $table) {
            $table->timestamp('seen_at')->nullable()->after('read_at');
        });
    }

    public function down(): void
    {
        Schema::table('cyo_notifications', function (Blueprint $table) {
            $table->dropColumn('seen_at');
        });
    }
};
