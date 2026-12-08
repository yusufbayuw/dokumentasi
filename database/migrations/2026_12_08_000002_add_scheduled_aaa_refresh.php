<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('aaa_backends', function (Blueprint $table): void {
            // Null means no standing approval for scheduled read-only refresh.
            $table->foreignId('auto_refresh_by')->nullable()->constrained('users')->nullOnDelete();
        });
        Schema::table('aaa_inventory_runs', function (Blueprint $table): void {
            $table->string('source', 16)->default('manual');
            $table->index(['aaa_backend_id', 'backend_revision', 'created_at'], 'aaa_inventory_refresh_due');
        });
    }

    public function down(): void
    {
        Schema::table('aaa_inventory_runs', function (Blueprint $table): void {
            $table->dropIndex('aaa_inventory_refresh_due');
            $table->dropColumn('source');
        });
        Schema::table('aaa_backends', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('auto_refresh_by');
        });
    }
};
