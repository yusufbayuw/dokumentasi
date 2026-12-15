<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pengaturans', function (Blueprint $table): void {
            $table->text('nilai')->change();
        });
    }

    public function down(): void
    {
        if (DB::table('pengaturans')->whereRaw('LENGTH(nilai) > 255')->exists()) {
            throw new \RuntimeException('Kurangi nilai pengaturan menjadi maksimal 255 byte sebelum rollback.');
        }

        Schema::table('pengaturans', function (Blueprint $table): void {
            $table->string('nilai')->change();
        });
    }
};
