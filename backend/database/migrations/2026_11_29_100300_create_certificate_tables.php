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
        Schema::create('dns_providers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('driver'); // cloudflare (more later)
            $table->text('credentials')->nullable(); // encrypted cast, never returned by the api
            $table->timestamps();
        });

        Schema::create('certificates', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('source')->default('discovered'); // acme | imported | discovered
            $table->string('status')->default('unknown')->index(); // valid | expiring | expired | pending | failed | unknown
            $table->json('domains')->nullable();
            $table->string('subject')->nullable();
            $table->string('issuer')->nullable();
            $table->string('serial')->nullable();
            $table->string('fingerprint_sha256', 95)->nullable();
            $table->string('key_type')->nullable();
            $table->timestamp('not_before')->nullable();
            $table->timestamp('not_after')->nullable()->index();
            $table->string('cert_path')->nullable();
            $table->string('key_path')->nullable();
            $table->string('chain_path')->nullable();
            $table->boolean('managed')->default(false); // files live in our certs dir
            $table->boolean('auto_renew')->default(false);
            $table->string('acme_challenge')->nullable(); // http-01 | dns-01
            $table->string('acme_directory')->nullable();
            $table->string('acme_email')->nullable();
            $table->string('acme_key_type')->nullable();
            $table->unsignedBigInteger('dns_provider_id')->nullable()->index();
            $table->timestamp('last_renewed_at')->nullable();
            $table->timestamp('last_renew_attempt_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->foreign('dns_provider_id')->references(columns: 'id')->on(table: 'dns_providers')->nullOnDelete();
        });

        Schema::create('certificate_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('certificate_id')->index();
            $table->string('action'); // issue | renew | import | assign | inspect
            $table->string('status'); // success | failure
            $table->text('message')->nullable();
            $table->json('log')->nullable();
            $table->timestamps();

            $table->foreign('certificate_id')->references(columns: 'id')->on(table: 'certificates')->cascadeOnDelete();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('certificate_events');
        Schema::dropIfExists('certificates');
        Schema::dropIfExists('dns_providers');
    }
};
