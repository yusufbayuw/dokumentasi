<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('fingerprint_settings', function (Blueprint $table): void {
            $table->unsignedInteger('id')->primary();
            $table->json('configuration');
            $table->timestamps();
        });
        Schema::create('fingerprint_fleet_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('source', 20);
            $table->string('operation', 32);
            $table->string('schedule_key', 100)->nullable()->unique();
            $table->json('configuration');
            $table->timestamps();
        });
        Schema::create('fingerprint_fleet_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('run_id')->constrained('fingerprint_fleet_runs')->cascadeOnDelete();
            $table->foreignId('device_id')->nullable()->constrained('devices')->nullOnDelete();
            $table->string('device_name');
            $table->string('target_ip', 15)->nullable();
            $table->string('status', 24)->default('queued');
            $table->unsignedInteger('records')->default(0);
            $table->unsignedInteger('generation')->default(0);
            $table->timestamp('available_at')->nullable();
            $table->integer('drift_before')->nullable();
            $table->integer('drift_after')->nullable();
            $table->timestamp('deadline_at')->nullable();
            $table->text('message')->nullable();
            $table->timestamps();
            $table->index(['device_id', 'status']);
            $table->index(['target_ip', 'status']);
            $table->index(['run_id', 'status']);
        });
        Schema::table('fingerprint_device_snapshots', function (Blueprint $table): void {
            $table->boolean('protocol_ok')->nullable();
            $table->timestamp('protocol_checked_at')->nullable();
            $table->integer('time_drift_seconds')->nullable();
            $table->timestamp('clock_checked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('fingerprint_device_snapshots', function (Blueprint $table): void {
            $table->dropColumn(['protocol_ok', 'protocol_checked_at', 'time_drift_seconds', 'clock_checked_at']);
        });
        Schema::dropIfExists('fingerprint_fleet_items');
        Schema::dropIfExists('fingerprint_fleet_runs');
        Schema::dropIfExists('fingerprint_settings');
    }
};
