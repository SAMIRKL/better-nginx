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
        Schema::create('discovery_runs', function (Blueprint $table) {
            $table->id();
            $table->string('status')->default('running')->index();
            $table->boolean('nginx_found')->default(false);
            // build info from nginx -V (version, edition, paths, modules)
            $table->json('nginx')->nullable();
            $table->integer('dump_exit_code')->nullable();
            $table->text('dump_stderr')->nullable();
            $table->json('summary')->nullable();
            $table->json('warnings')->nullable();
            $table->text('error')->nullable();
            $table->uuid('operation_id')->nullable()->index();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });

        Schema::create('system_services', function (Blueprint $table) {
            $table->id();
            $table->string('unit')->unique();
            $table->string('kind')->index(); // nginx | php-fpm
            $table->string('label')->nullable();
            $table->string('active_state')->nullable();
            $table->string('sub_state')->nullable();
            $table->string('unit_file_state')->nullable();
            $table->unsignedInteger('main_pid')->nullable();
            $table->text('exec_start')->nullable();
            $table->string('fragment_path')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('discovered_services', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('discovery_run_id')->index();
            $table->string('unit');
            $table->string('kind');
            $table->string('active_state')->nullable();
            $table->string('sub_state')->nullable();
            $table->string('unit_file_state')->nullable();
            $table->unsignedInteger('main_pid')->nullable();
            $table->text('exec_start')->nullable();
            $table->string('fragment_path')->nullable();
            $table->timestamps();

            $table->foreign('discovery_run_id')->references(columns: 'id')->on(table: 'discovery_runs')->cascadeOnDelete();
        });

        Schema::create('configuration_files', function (Blueprint $table) {
            $table->id();
            $table->string('path')->unique();
            // sites-enabled/x is usually a symlink, edits have to go to the real file
            $table->string('real_path')->nullable();
            $table->boolean('is_symlink')->default(false);
            $table->string('ownership')->default('discovered')->index(); // managed | discovered | external
            $table->string('role')->default('other')->index(); // main | site | snippet | upstream | hook | php_pool | auth | other
            $table->string('sha256', 64)->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->timestamp('mtime')->nullable();
            $table->longText('content')->nullable();
            $table->string('parse_status')->nullable(); // full | partial | failed
            $table->json('parse_errors')->nullable();
            $table->boolean('is_enabled')->default(true);
            $table->boolean('exists_on_disk')->default(true);
            $table->timestamp('adopted_at')->nullable();
            $table->timestamp('external_detected_at')->nullable();
            $table->string('disk_sha256', 64)->nullable(); // what drift check saw when it went external
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();
        });

        Schema::create('discovered_configurations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('discovery_run_id')->index();
            $table->unsignedBigInteger('configuration_file_id')->nullable()->index();
            $table->string('path');
            $table->string('sha256', 64)->nullable();
            $table->timestamp('mtime')->nullable();
            $table->unsignedInteger('server_blocks')->default(0);
            $table->json('domains')->nullable();
            $table->json('listen')->nullable();
            $table->json('roots')->nullable();
            $table->json('ssl')->nullable();
            $table->json('upstream_refs')->nullable();
            $table->json('php_fpm_refs')->nullable();
            $table->json('includes')->nullable();
            $table->json('log_paths')->nullable();
            $table->string('confidence')->default('full'); // full | partial | failed
            // discovered | imported | managed | external | unknown | invalid
            $table->string('status')->default('discovered')->index();
            $table->json('warnings')->nullable();
            $table->timestamps();

            $table->foreign('discovery_run_id')->references(columns: 'id')->on(table: 'discovery_runs')->cascadeOnDelete();
            $table->foreign('configuration_file_id')->references(columns: 'id')->on(table: 'configuration_files')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('discovered_configurations');
        Schema::dropIfExists('configuration_files');
        Schema::dropIfExists('discovered_services');
        Schema::dropIfExists('system_services');
        Schema::dropIfExists('discovery_runs');
    }
};
