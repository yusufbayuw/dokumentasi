<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('cctv_profiles', function (Blueprint $table): void {
            $table->foreignId('device_id')->primary()->constrained('devices')->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->string('scheme', 5)->default('https');
            $table->unsignedSmallInteger('port')->default(443);
            $table->boolean('verify_tls')->default(true);
            $table->boolean('live_enabled')->default(false);
            $table->unsignedSmallInteger('rtsp_port')->default(554);
            $table->unsignedSmallInteger('channel')->default(1);
            $table->uuid('revision');
            $table->json('summary')->nullable();
            $table->string('state')->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cctv_profiles');
    }
};
