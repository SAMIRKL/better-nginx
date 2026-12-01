<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('proxy_locations', function (Blueprint $table) {
            // /api/users -> backend gets /users
            $table->boolean('strip_prefix')->default(false)->after('target');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('proxy_locations', function (Blueprint $table) {
            $table->dropColumn('strip_prefix');
        });
    }
};
