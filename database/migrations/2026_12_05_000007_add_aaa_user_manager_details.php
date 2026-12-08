<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('aaa_inventory_entries', function (Blueprint $table): void {
            $table->json('um_details')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('aaa_inventory_entries', function (Blueprint $table): void {
            $table->dropColumn('um_details');
        });
    }
};
