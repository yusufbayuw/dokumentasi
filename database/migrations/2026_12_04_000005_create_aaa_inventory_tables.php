<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('aaa_backends', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('device_id')->nullable()->constrained('devices')->nullOnDelete();
            $table->string('name', 120);
            $table->string('mode', 24);
            $table->string('endpoint_key', 80);
            $table->string('username', 191);
            $table->text('password');
            $table->boolean('enabled')->default(false);
            $table->uuid('revision');
            $table->timestamp('last_success_at')->nullable();
            $table->string('last_status', 24)->nullable();
            $table->timestamps();
            $table->unique(['mode', 'endpoint_key']);
        });
        Schema::create('aaa_inventory_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('aaa_backend_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('backend_revision');
            $table->string('endpoint_digest', 64);
            $table->string('status', 24);
            $table->unsignedInteger('records')->default(0);
            $table->string('message', 255)->nullable();
            $table->timestamps();
            $table->index(['aaa_backend_id', 'status']);
        });
        Schema::create('aaa_inventory_entries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('aaa_backend_id')->constrained()->cascadeOnDelete();
            $table->string('category', 32);
            $table->string('external_key', 64);
            $table->string('name', 253);
            $table->string('profile', 253)->nullable();
            $table->boolean('disabled')->nullable();
            $table->timestamps();
            $table->unique(['aaa_backend_id', 'category', 'external_key'], 'aaa_inventory_identity_unique');
            $table->index(['aaa_backend_id', 'category']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('aaa_inventory_entries');
        Schema::dropIfExists('aaa_inventory_runs');
        Schema::dropIfExists('aaa_backends');
    }
};
