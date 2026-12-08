<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('aaa_inventory_entries', function (Blueprint $table): void {
            $table->dateTime('accounting_updated_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('aaa_inventory_entries', function (Blueprint $table): void {
            $table->dropColumn('accounting_updated_at');
        });
    }
};
