<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('cctv_provisioning_limits', function (Blueprint $table): void {
            // A single row per inventory IP, shared across CLI processes.
            // No usernames, candidate passwords or password hashes.
            $table->string('address', 15)->primary();
            $table->timestamp('next_attempt_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cctv_provisioning_limits');
    }
};
