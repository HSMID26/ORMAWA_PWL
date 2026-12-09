<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AUD-H11: Izinkan pendaftar yang sebelumnya ditolak (rejected) mengajukan ulang subdomain yang sama.
 * Keunikan subdomain terhadap organisasi aktif & pengajuan pending tetap dijaga di controller.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('organization_registrations')) {
            return;
        }

        Schema::table('organization_registrations', function (Blueprint $table) {
            $table->dropUnique(['organization_subdomain']);
            $table->index('organization_subdomain');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('organization_registrations')) {
            return;
        }

        Schema::table('organization_registrations', function (Blueprint $table) {
            $table->dropIndex(['organization_subdomain']);
            $table->unique('organization_subdomain');
        });
    }
};
