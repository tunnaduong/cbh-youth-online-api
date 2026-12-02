<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cyo_user_profiles', function (Blueprint $table) {
            $table->string('class_name', 20)->nullable()->after('location');
        });
    }

    public function down(): void
    {
        Schema::table('cyo_user_profiles', function (Blueprint $table) {
            $table->dropColumn('class_name');
        });
    }
};
