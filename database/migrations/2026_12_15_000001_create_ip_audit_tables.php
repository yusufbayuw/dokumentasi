<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('ip_audit_runs', function (Blueprint $table): void {
            $table->id();
            $table->string('scope_type', 16);
            $table->json('scope');
            $table->string('status', 16)->default('queued')->index();
            $table->unsignedInteger('total');
            $table->string('requested_by')->nullable();
            $table->string('probe_host')->nullable();
            $table->text('message')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
        });
        Schema::create('ip_audit_results', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ip_audit_run_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('network_id');
            $table->string('segment', 32);
            $table->unsignedBigInteger('ip_address_id')->nullable();
            $table->string('ip', 45);
            $table->unsignedBigInteger('ip_numeric');
            $table->unsignedInteger('device_count')->default(0);
            $table->text('device_names')->nullable();
            $table->text('device_types')->nullable();
            $table->text('locations')->nullable();
            $table->text('interfaces')->nullable();
            $table->string('ping_status', 20)->default('pending');
            $table->string('classification', 30)->default('pending');
            $table->decimal('latency_ms', 12, 3)->nullable();
            $table->string('message', 500)->nullable();
            $table->timestamp('checked_at')->nullable();
            $table->unique(['ip_audit_run_id', 'network_id', 'ip_numeric'], 'ip_audit_run_ip_unique');
            $table->index(['ip_audit_run_id', 'ping_status', 'id'], 'ip_audit_pending_index');
            $table->index(['ip_audit_run_id', 'classification'], 'ip_audit_class_index');
        });
    }
    public function down(): void
    {
        Schema::dropIfExists('ip_audit_results');
        Schema::dropIfExists('ip_audit_runs');
    }
};
