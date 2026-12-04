<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('fingerprint_connection_profiles', function (Blueprint $table): void {
            $table->foreignId('device_id')->primary()->constrained('devices')->cascadeOnDelete();
            $table->unsignedSmallInteger('port')->default(4370);
            $table->text('comm_key')->nullable();
            $table->uuid('revision');
            $table->timestamps();
        });
        Schema::table('fingerprint_fleet_items', function (Blueprint $table): void {
            $table->unsignedSmallInteger('target_port')->default(4370);
            $table->uuid('target_config_revision')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('fingerprint_fleet_items', function (Blueprint $table): void {
            $table->dropColumn(['target_port', 'target_config_revision']);
        });
        Schema::dropIfExists('fingerprint_connection_profiles');
    }
};
