<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('fingerprint_device_snapshots', function (Blueprint $table): void {
            $table->string('protocol_state', 24)->nullable();
            $table->text('protocol_message')->nullable();
            $table->boolean('clock_ready')->nullable();
            $table->timestamp('clock_probe_at')->nullable();
            $table->text('clock_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('fingerprint_device_snapshots', function (Blueprint $table): void {
            $table->dropColumn(['protocol_state', 'protocol_message', 'clock_ready', 'clock_probe_at', 'clock_error']);
        });
    }
};
