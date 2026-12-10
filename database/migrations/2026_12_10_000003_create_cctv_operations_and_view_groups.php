<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('cctv_operations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('batch_id')->index();
            $table->foreignId('device_id')->nullable()->constrained('devices')->nullOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('device_name');
            $table->string('operation', 20);
            $table->string('source', 12);
            $table->string('status', 16);
            $table->string('target_ip', 45);
            $table->uuid('target_revision');
            $table->string('message')->nullable();
            $table->timestamp('available_at');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['device_id', 'status']);
            $table->index(['status', 'available_at']);
            $table->index(['device_id', 'operation', 'created_at']);
        });
        Schema::create('cctv_view_groups', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 100);
            $table->json('device_ids');
            $table->timestamps();
            $table->unique(['user_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cctv_view_groups');
        Schema::dropIfExists('cctv_operations');
    }
};
