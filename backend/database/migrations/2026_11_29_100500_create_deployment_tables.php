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
        Schema::create('deployment_history', function (Blueprint $table) {
            $table->id();
            // pending | running | succeeded | tested | failed_validation | failed_test | failed_reload | failed_write | conflict | failed
            $table->string('status')->default('pending')->index();
            $table->string('target')->default('nginx'); // nginx | php
            $table->string('php_binary')->nullable();
            $table->string('php_unit')->nullable();
            $table->string('trigger')->default('system'); // website | pool | editor | rollback | adopt | security | system
            $table->string('summary')->nullable();
            $table->nullableMorphs('subject');
            $table->boolean('test_only')->default(false);
            $table->boolean('reload')->default(true);
            $table->text('test_output')->nullable();
            $table->text('reload_output')->nullable();
            $table->string('restore_status')->nullable(); // not_needed | restored | restored_but_invalid | restore_failed
            $table->json('diagnostics')->nullable();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->uuid('operation_id')->nullable()->index();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->foreign('user_id')->references(columns: 'id')->on(table: 'users')->nullOnDelete();
        });

        // one row per file touched by a deployment
        Schema::create('config_operations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('deployment_id')->index();
            $table->string('path');
            $table->string('action'); // write | delete | rename
            $table->string('rename_to')->nullable();
            $table->string('before_sha256', 64)->nullable();
            $table->string('after_sha256', 64)->nullable();
            $table->string('status')->default('pending');
            $table->timestamps();

            $table->foreign('deployment_id')->references(columns: 'id')->on(table: 'deployment_history')->cascadeOnDelete();
        });

        Schema::create('config_snapshots', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('deployment_id')->nullable()->index();
            $table->string('reason'); // deploy | adopt | manual | website_backup | pool_backup
            $table->string('label')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();

            $table->foreign('deployment_id')->references(columns: 'id')->on(table: 'deployment_history')->nullOnDelete();
            $table->foreign('user_id')->references(columns: 'id')->on(table: 'users')->nullOnDelete();
        });

        Schema::create('config_snapshot_files', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('config_snapshot_id')->index();
            $table->string('path')->index();
            $table->boolean('existed_before')->default(true);
            $table->longText('before_content')->nullable();
            $table->string('before_sha256', 64)->nullable();
            $table->boolean('exists_after')->default(true);
            $table->longText('after_content')->nullable();
            $table->string('after_sha256', 64)->nullable();
            $table->timestamps();

            $table->foreign('config_snapshot_id')->references(columns: 'id')->on(table: 'config_snapshots')->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('config_snapshot_files');
        Schema::dropIfExists('config_snapshots');
        Schema::dropIfExists('config_operations');
        Schema::dropIfExists('deployment_history');
    }
};
