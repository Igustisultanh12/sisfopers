<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Ingat saya" dihapus (menutup browser = logout). Cookie ingat-saya lama di browser
 * pengguna (berlaku ~400 hari) dibatalkan dengan mengosongkan remember_token.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['users', 'pjus'] as $table) {
            if (Schema::hasTable($table) && Schema::hasColumn($table, 'remember_token')) {
                DB::table($table)->update(['remember_token' => null]);
            }
        }
    }

    public function down(): void
    {
        // Tidak dapat dikembalikan (token lama sengaja dibuang).
    }
};
