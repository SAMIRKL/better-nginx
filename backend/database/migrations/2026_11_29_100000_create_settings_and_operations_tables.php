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
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->json('value')->nullable();
            $table->timestamps();
        });

        // generic background work (discovery, deploys, ssl, backups...)
        Schema::create('operations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type')->index();
            $table->string('status')->default('queued')->index();
            $table->unsignedTinyInteger('progress')->default(0);
            $table->json('log')->nullable();
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->nullableMorphs('subject');
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->foreign('user_id')->references(columns: 'id')->on(table: 'users')->nullOnDelete();
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('action')->index();
            $table->string('status')->default('success');
            $table->nullableMorphs('subject');
            $table->string('ip', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->json('context')->nullable();
            $table->timestamp('created_at')->nullable()->index();

            $table->foreign('user_id')->references(columns: 'id')->on(table: 'users')->nullOnDelete();
        });

        // NOTE: not laravel's database-notification table, we don't use that channel
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->string('level')->default('info');
            $table->string('title');
            $table->text('message')->nullable();
            $table->string('category')->nullable()->index();
            $table->json('context')->nullable();
            $table->timestamp('read_at')->nullable()->index();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('operations');
        Schema::dropIfExists('settings');
    }
};
