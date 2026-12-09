<?php

use App\Models\ActivityLog;
use App\Models\Committee;
use App\Models\Media;
use App\Models\Member;
use App\Models\Organization;
use App\Models\OrganizationPeriod;
use App\Models\OrganizationRegistration;
use App\Models\PageView;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    $this->org = Organization::create([
        'nama' => 'HMIF Integrity Gate 0B',
        'jenis' => 'HMPS',
        'subdomain' => 'hmif-g0b',
        'status' => 'active',
        'modul_aktif' => ['public_website_enabled' => true],
    ]);

    $this->superAdmin = User::factory()->create([
        'email' => 'sa-g0b@iti.ac.id',
        'password' => Hash::make('StrongPass123!'),
        'organization_id' => null,
        'status' => 'active',
    ]);
    $this->superAdmin->assignRole('Super Admin');

    $this->admin = User::factory()->create([
        'email' => 'admin-g0b@iti.ac.id',
        'password' => Hash::make('StrongPass123!'),
        'organization_id' => $this->org->id,
        'status' => 'active',
    ]);
    $this->admin->assignRole('Admin Organisasi');
});

test('AUD-H10: platform settings persist in database across Cache::flush()', function () {
    $payload = [
        'campusName' => 'Institut Teknologi Indonesia Persisten',
        'mainDomain' => 'ormawa.iti.ac.id',
        'defaultStorageLimit' => 50,
        'autoApproveNewOrg' => false,
        'maintenanceMode' => false,
        'footerEmail' => 'persisten@iti.ac.id',
    ];

    $this->actingAs($this->superAdmin, 'sanctum')
        ->putJson('/api/platform-settings', $payload)
        ->assertOk();

    // Hapus seluruh cache aplikasi — data tetap wajib tersedia dari DB
    Cache::flush();

    $this->getJson('/api/public/platform-settings')
        ->assertOk()
        ->assertJsonPath('data.campusName', 'Institut Teknologi Indonesia Persisten')
        ->assertJsonPath('data.footerEmail', 'persisten@iti.ac.id');
});

test('AUD-H11: organization registrations index works on SQLite and rejected subdomain can re-apply', function () {
    $reg = OrganizationRegistration::create([
        'organization_name' => 'UKM Robotika',
        'organization_type' => 'UKM',
        'organization_subdomain' => 'robotika-reapply',
        'admin_first_name' => 'Budi',
        'admin_last_name' => 'Santoso',
        'admin_email' => 'budi.robotika@iti.ac.id',
        'admin_password' => Hash::make('StrongPass123!'),
        'status' => 'rejected',
        'rejection_reason' => 'Dokumen kurang lengkap',
    ]);

    // Tanpa parameter ?status (sebelumnya FIELD() crash 500 di SQLite)
    $this->actingAs($this->superAdmin, 'sanctum')
        ->getJson('/api/organization-registrations')
        ->assertOk();

    // Pendaftar dengan subdomain yang pernah ditolak bisa mendaftar ulang (201, bukan 500)
    $this->postJson('/api/register/organization', [
        'organization_name' => 'UKM Robotika Revisi',
        'organization_type' => 'UKM',
        'organization_subdomain' => $reg->organization_subdomain,
        'admin_first_name' => 'Budi',
        'admin_last_name' => 'Santoso',
        'admin_email' => 'budi.revisi@iti.ac.id',
        'admin_password' => 'StrongPass123!',
        'admin_password_confirmation' => 'StrongPass123!',
    ])->assertCreated();
});

test('AUD-H14: DatabaseSeeder does not create hardcoded dummy accounts in production', function () {
    $originalEnv = app()->environment();
    app()->detectEnvironment(fn () => 'production');

    try {
        (new DatabaseSeeder())->run();

        expect(User::where('email', 'admin.pka@kampus.ac.id')->exists())->toBeFalse()
            ->and(User::where('email', 'admin@hmif.kampus.ac.id')->exists())->toBeFalse();
    } finally {
        app()->detectEnvironment(fn () => $originalEnv);
    }
});

test('AUD-H15: CommitteeController::store rolls back auto-member when leader validation fails', function () {
    $period = OrganizationPeriod::withoutGlobalScopes()->create([
        'organization_id' => $this->org->id,
        'period_name' => '2026/2027',
        'start_date' => now()->subMonth()->toDateString(),
        'end_date' => now()->addMonths(6)->toDateString(),
        'status' => 'active',
    ]);

    Committee::withoutGlobalScopes()->create([
        'organization_id' => $this->org->id,
        'organization_period_id' => $period->id,
        'name' => 'Ketua Eksisting',
        'position' => 'Ketua',
        'period' => '2026/2027',
        'status' => 'active',
    ]);

    $membersBefore = Member::withoutGlobalScopes()->where('organization_id', $this->org->id)->count();

    $this->actingAs($this->admin, 'sanctum')
        ->postJson('/api/committees', [
            'organization_period_id' => $period->id,
            'name' => 'Calon Ketua Duplikat',
            'position' => 'Ketua',
            'status' => 'active',
        ])
        ->assertStatus(422);

    $membersAfter = Member::withoutGlobalScopes()->where('organization_id', $this->org->id)->count();
    expect($membersAfter)->toBe($membersBefore);
});

test('AUD-H15: deactivated period immediately becomes non-ongoing and rejected period cannot be activated', function () {
    $period = OrganizationPeriod::withoutGlobalScopes()->create([
        'organization_id' => $this->org->id,
        'period_name' => 'Periode Berjalan 2026',
        'start_date' => now()->subMonth()->toDateString(),
        'end_date' => now()->addMonths(6)->toDateString(),
        'status' => 'active',
    ]);

    expect($period->isOngoing())->toBeTrue();

    $this->actingAs($this->superAdmin, 'sanctum')
        ->postJson("/api/organization-periods/{$period->id}/deactivate")
        ->assertOk();

    $period->refresh();
    expect($period->status)->toBe('expired')
        ->and($period->isOngoing())->toBeFalse()
        ->and($period->calculated_status)->toBe('expired');

    $rejected = OrganizationPeriod::withoutGlobalScopes()->create([
        'organization_id' => $this->org->id,
        'period_name' => 'Periode Ditolak',
        'start_date' => now()->addYear()->toDateString(),
        'end_date' => now()->addYears(2)->toDateString(),
        'status' => 'rejected',
    ]);

    $this->actingAs($this->superAdmin, 'sanctum')
        ->postJson("/api/organization-periods/{$rejected->id}/activate")
        ->assertStatus(422);
});

test('AUD-H20: long user_agent strings (>255 chars) persist cleanly on activity_logs and page_views', function () {
    $longUa = str_repeat('Mozilla/5.0 (CustomBot) ', 20); // 480 chars

    $log = ActivityLog::withoutGlobalScopes()->create([
        'organization_id' => $this->org->id,
        'action' => 'test_long_ua',
        'module' => 'security',
        'description' => 'Long UA test',
        'user_agent' => $longUa,
    ]);

    $pv = PageView::withoutGlobalScopes()->create([
        'organization_id' => $this->org->id,
        'url_path' => '/test',
        'user_agent' => $longUa,
    ]);

    expect(strlen($log->fresh()->user_agent))->toBe(strlen($longUa))
        ->and(strlen($pv->fresh()->user_agent))->toBe(strlen($longUa));
});

test('AUD-H12: MediaController::index avoids 2N LIKE queries on posts table', function () {
    for ($i = 1; $i <= 10; $i++) {
        Media::withoutGlobalScopes()->create([
            'organization_id' => $this->org->id,
            'user_id' => $this->admin->id,
            'filename' => "img-{$i}.webp",
            'path' => "media/img-{$i}.webp",
            'mime_type' => 'image/webp',
            'size' => 1024,
        ]);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();

    $this->actingAs($this->admin, 'sanctum')
        ->getJson('/api/media')
        ->assertOk();

    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    // Sebelumnya 10 item memicu >20 query (2N LIKE scan); sekarang konstan <= 10 query
    expect(count($queries))->toBeLessThanOrEqual(10);
});
