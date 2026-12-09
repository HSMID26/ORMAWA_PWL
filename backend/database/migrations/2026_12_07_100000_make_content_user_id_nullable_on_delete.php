<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AUD-C10: Menghapus akun penulis tidak boleh memusnahkan konten organisasi.
 * Mengubah FK user_id (cascade) menjadi nullable + ON DELETE SET NULL secara aditif.
 */
return new class extends Migration
{
    private const TABLES = ['posts', 'activities', 'media', 'announcements'];

    public function up(): void
    {
        foreach (self::TABLES as $tableName) {
            if (!Schema::hasTable($tableName) || !Schema::hasColumn($tableName, 'user_id')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) {
                $table->dropForeign(['user_id']);
            });

            Schema::table($tableName, function (Blueprint $table) {
                $table->unsignedBigInteger('user_id')->nullable()->change();
                $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        // Sengaja tidak mengembalikan ON DELETE CASCADE: perilaku lama menyebabkan kehilangan data
        // dan baris dengan user_id NULL tidak dapat dikembalikan menjadi NOT NULL secara aman.
    }
};
