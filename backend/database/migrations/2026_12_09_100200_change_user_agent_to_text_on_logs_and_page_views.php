<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AUD-H20: Ubah user_agent dari VARCHAR(255) menjadi TEXT untuk mencegah SQLSTATE[22001] di MySQL strict mode.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['activity_logs', 'page_views'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'user_agent')) {
                Schema::table($tableName, function (Blueprint $table) {
                    $table->text('user_agent')->nullable()->change();
                });
            }
        }
    }

    public function down(): void
    {
        // Tidak memotong kembali ke VARCHAR(255) demi keamanan data panjang yang sudah tersimpan.
    }
};
