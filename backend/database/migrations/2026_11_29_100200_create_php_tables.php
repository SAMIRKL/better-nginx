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
        Schema::create('php_versions', function (Blueprint $table) {
            $table->id();
            // fpm binary path, or cli binary path when there's no fpm. keeps two 8.3 builds apart
            $table->string('key')->unique();
            $table->string('branch', 10)->index(); // 8.3
            $table->string('version')->nullable(); // 8.3.6 (fpm)
            $table->string('cli_version')->nullable(); // can differ from fpm!
            $table->string('fpm_binary')->nullable();
            $table->string('cli_binary')->nullable();
            $table->string('fpm_service')->nullable();
            $table->string('fpm_status')->nullable(); // active | inactive | failed | unknown
            $table->string('fpm_config_file')->nullable();
            $table->string('ini_path')->nullable();
            $table->string('cli_ini_path')->nullable();
            $table->string('conf_dir')->nullable();
            $table->json('pool_dirs')->nullable();
            $table->json('extensions')->nullable();
            $table->boolean('fpm_available')->default(false);
            $table->boolean('present')->default(true); // false if it vanished on a later discovery
            $table->timestamp('discovered_at')->nullable();
            $table->timestamps();
        });

        Schema::create('php_pools', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('php_version_id')->index();
            $table->unsignedBigInteger('configuration_file_id')->nullable()->index();
            $table->string('name');
            $table->string('ownership')->default('discovered'); // managed | discovered | external
            $table->string('config_file')->nullable();
            $table->string('user')->nullable();
            $table->string('group')->nullable();
            $table->string('listen')->nullable();
            $table->string('listen_type')->nullable(); // unix | tcp
            $table->string('listen_owner')->nullable();
            $table->string('listen_group')->nullable();
            $table->string('listen_mode')->nullable();
            $table->boolean('listener_ok')->nullable(); // socket exists / port listening
            $table->json('socket_stat')->nullable();
            $table->string('pm')->nullable();
            $table->unsignedInteger('pm_max_children')->nullable();
            $table->unsignedInteger('pm_start_servers')->nullable();
            $table->unsignedInteger('pm_min_spare_servers')->nullable();
            $table->unsignedInteger('pm_max_spare_servers')->nullable();
            $table->unsignedInteger('pm_max_requests')->nullable();
            $table->string('pm_process_idle_timeout')->nullable();
            $table->json('php_settings')->nullable(); // php_admin_value / php_value / env
            $table->json('raw')->nullable(); // everything -tt printed for this pool
            $table->timestamps();

            $table->unique(['php_version_id', 'name']);
            $table->foreign('php_version_id')->references(columns: 'id')->on(table: 'php_versions')->cascadeOnDelete();
            $table->foreign('configuration_file_id')->references(columns: 'id')->on(table: 'configuration_files')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('php_pools');
        Schema::dropIfExists('php_versions');
    }
};
