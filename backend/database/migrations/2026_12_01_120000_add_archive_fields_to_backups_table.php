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
        Schema::table('backups', function (Blueprint $table) {
            // the agent's id for the archive (bn-YYYYMMDD-HHMMSS-xxxxxx)
            $table->string('archive_id', 40)->nullable()->unique();
            $table->string('note', 200)->nullable();
            // passed | failed, from the last integrity check
            $table->string('integrity', 16)->nullable();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('backups', function (Blueprint $table) {
            $table->dropUnique(['archive_id']);
            $table->dropColumn(['archive_id', 'note', 'integrity']);
        });
    }
};
