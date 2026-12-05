<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('aaa_local_writers', function (Blueprint $table): void {
            $table->foreignId('aaa_backend_id')->primary()->constrained('aaa_backends')->cascadeOnDelete();
            $table->string('username', 191);
            $table->text('password');
            $table->boolean('enabled')->default(false);
            $table->uuid('revision');
            $table->timestamps();
        });
        Schema::create('aaa_local_changes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('aaa_backend_id')->constrained('aaa_backends')->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('backend_revision');
            $table->uuid('writer_revision');
            $table->string('policy_digest', 64);
            $table->string('category', 32);
            $table->string('operation', 24);
            $table->string('target_name', 253);
            $table->json('payload');
            $table->text('secret')->nullable();
            $table->string('status', 24);
            $table->timestamp('expires_at');
            $table->string('message', 255)->nullable();
            $table->timestamps();
            $table->index(['aaa_backend_id', 'status']);
            $table->index(['status', 'expires_at']);
        });
        Schema::table('aaa_inventory_entries', function (Blueprint $table): void {
            $table->string('rate_limit', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('aaa_inventory_entries', function (Blueprint $table): void {
            $table->dropColumn('rate_limit');
        });
        Schema::dropIfExists('aaa_local_changes');
        Schema::dropIfExists('aaa_local_writers');
    }
};
