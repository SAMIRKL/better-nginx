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
        Schema::create('backups', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name');
            $table->string('type')->default('manual'); // manual | scheduled | pre_deploy | pre_update | pre_restore
            $table->string('status')->default('pending')->index(); // pending | completed | failed | restored
            $table->string('path')->nullable();
            $table->unsignedBigInteger('size')->nullable();
            $table->string('sha256', 64)->nullable();
            $table->json('includes')->nullable();
            $table->json('manifest')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();

            $table->foreign('user_id')->references(columns: 'id')->on(table: 'users')->nullOnDelete();
        });

        Schema::create('monitoring_metrics', function (Blueprint $table) {
            $table->id();
            $table->string('metric', 64); // cpu.usage, mem.used, net.rx_rate, nginx.active ...
            $table->string('label', 64)->nullable(); // interface / mount / pool name
            $table->double('value');
            $table->timestamp('recorded_at');

            $table->index(['metric', 'recorded_at']);
            $table->index('recorded_at');
        });

        Schema::create('update_history', function (Blueprint $table) {
            $table->id();
            $table->string('from_version');
            $table->string('to_version');
            $table->string('status'); // succeeded | failed | rolled_back
            $table->json('log')->nullable();
            $table->unsignedBigInteger('backup_id')->nullable();
            $table->timestamps();

            $table->foreign('backup_id')->references(columns: 'id')->on(table: 'backups')->nullOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('update_history');
        Schema::dropIfExists('monitoring_metrics');
        Schema::dropIfExists('backups');
    }
};
