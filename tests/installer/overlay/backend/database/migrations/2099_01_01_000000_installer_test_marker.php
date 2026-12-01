<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// only in the 1.0.1 package scripts/installer-test.sh builds
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installer_test_marker', function (Blueprint $table) {
            $table->id();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('installer_test_marker');
    }
};
