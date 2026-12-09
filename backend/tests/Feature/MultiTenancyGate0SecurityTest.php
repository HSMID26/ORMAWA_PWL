<?php

use App\Models\Activity;
use App\Models\ActivityLog;
use App\Models\Member;
use App\Models\Organization;
use App\Models\OrganizationPeriod;
use App\Models\PageView;
use App\Models\Post;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    $this->orgA = Organization::create([
        'nama' => 'HMIF Tenant Gate 0',
        'jenis' => 'HMPS',
        'subdomain' => 'hmif-tenant-g0',
        'status' => 'active',
        'modul_aktif' => ['public_website_enabled' => true, 'agenda' => true, 'posts' => true, 'structure' => true],
    ]);

    $this->orgB = Organization::create([
        'nama' => 'BEM Tenant Gate 0',
        'jenis' => 'BEM',
        'subdomain' => 'bem-tenant-g0',
        'status' => 'active',
        'modul_aktif' => ['public_website_enabled' => true, 'agenda' => true, 'posts' => true, 'structure' => true],
    ]);

    $makeUser = function (string $email, ?int $orgId, string $role) {
        $user = User::factory()->create([
            'email' => $email,
            'password' => Hash::make('StrongPass123!'),
            'organization_id' => $orgId,
            'status' => 'active',
        ]);
        $user->assignRole($role);

        return $user;
    };

    $this->superAdmin = $makeUser('sa-tenant-g0@iti.ac.id', null, 'Super Admin');
    $this->adminA = $makeUser('admin-a-tenant-g0@iti.ac.id', $this->orgA->id, 'Admin Organisasi');
    $this->editorA = $makeUser('editor-a-tenant-g0@iti.ac.id', $this->orgA->id, 'Editor');
    $this->editorNoOrg = $makeUser('editor-null-tenant-g0@iti.ac.id', null, 'Editor');

    $makePost = fn (int $orgId, int $userId, string $title) => Post::withoutGlobalScopes()->create([
        'organization_id' => $orgId,
        'user_id' => $userId,
        'judul' => $title,
        'slug' => Str::slug($title) . '-' . Str::random(5),
        'konten' => '<p>Konten.</p>',
        'status' => 'published',
    ]);

    $this->postA = $makePost($this->orgA->id, $this->editorA->id, 'Artikel Org A');
    $this->postB = $makePost($this->orgB->id, $this->adminA->id, 'Artikel Org B');

    Member::withoutGlobalScopes()->create(['organization_id' => $this->orgA->id, 'nim' => '1001', 'name' => 'Anggota A']);
    Member::withoutGlobalScopes()->create(['organization_id' => $this->orgB->id, 'nim' => '2001', 'name' => 'Anggota B']);
    ActivityLog::withoutGlobalScopes()->create([
        'organization_id' => $this->orgB->id,
        'action' => 'test',
        'module' => 'test',
        'description' => 'Log Org B',
    ]);
});

test('AUD-C09: OrganizationScope fail-closed for non-Super-Admin without organization', function () {
    $this->actingAs($this->editorNoOrg);

    expect(Post::count())->toBe(0)
        ->and(Member::count())->toBe(0)
        ->and(ActivityLog::count())->toBe(0);

    // Super Admin tetap melihat seluruh data lintas tenant.
    $this->actingAs($this->superAdmin);
    expect(Post::count())->toBe(2)
        ->and(Member::count())->toBe(2);

    // Tenant user hanya melihat data organisasinya sendiri.
    $this->actingAs($this->adminA);
    expect(Post::pluck('id')->all())->toBe([$this->postA->id]);
});

test('AUD-H22: non-Super-Admin cannot move a record to another tenant via update', function () {
    $this->actingAs($this->adminA);

    $this->postA->update(['organization_id' => $this->orgB->id, 'judul' => 'Judul Baru']);

    $fresh = Post::withoutGlobalScopes()->find($this->postA->id);
    expect((int) $fresh->organization_id)->toBe($this->orgA->id)
        ->and($fresh->judul)->toBe('Judul Baru');
});

test('AUD-H22: logged-in visitor from Org A records PageView for visited Org B', function () {
    $this->actingAs($this->adminA);

    $this->getJson("/api/public/organizations/{$this->orgB->subdomain}")->assertOk();

    expect(PageView::withoutGlobalScopes()->where('organization_id', $this->orgB->id)->count())->toBe(1)
        ->and(PageView::withoutGlobalScopes()->where('organization_id', $this->orgA->id)->count())->toBe(0);
});

test('AUD-C10: deleting organization with periods returns controlled 422 without data loss', function () {
    OrganizationPeriod::withoutGlobalScopes()->create([
        'organization_id' => $this->orgB->id,
        'period_name' => 'Kepengurusan 2026',
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
        'status' => 'active',
    ]);

    $this->actingAs($this->superAdmin, 'sanctum')
        ->deleteJson("/api/organizations/{$this->orgB->id}")
        ->assertStatus(422);

    expect(Organization::find($this->orgB->id))->not->toBeNull()
        ->and(Post::withoutGlobalScopes()->find($this->postB->id))->not->toBeNull();
});

test('AUD-C10: deleting organization without periods cleans page views and branding files', function () {
    Storage::fake('public');
    Storage::disk('public')->put('organizations/logos/orgb-logo.webp', 'logo');
    Storage::disk('public')->put('organizations/heroes/orgb-hero.webp', 'hero');
    Storage::disk('public')->put('organizations/logos/orga-logo.webp', 'keep');

    $this->orgB->update([
        'logo' => '/storage/organizations/logos/orgb-logo.webp',
        'hero_image' => '/storage/organizations/heroes/orgb-hero.webp',
    ]);
    DB::table('page_views')->insert([
        'organization_id' => $this->orgB->id,
        'url_path' => '/x',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $this->actingAs($this->superAdmin, 'sanctum')
        ->deleteJson("/api/organizations/{$this->orgB->id}")
        ->assertOk();

    expect(Organization::find($this->orgB->id))->toBeNull()
        ->and(DB::table('page_views')->where('organization_id', $this->orgB->id)->count())->toBe(0);
    Storage::disk('public')->assertMissing('organizations/logos/orgb-logo.webp');
    Storage::disk('public')->assertMissing('organizations/heroes/orgb-hero.webp');
    Storage::disk('public')->assertExists('organizations/logos/orga-logo.webp');
});

test('AUD-C10: deleting an author keeps organization content with null user_id', function () {
    $activity = Activity::withoutGlobalScopes()->create([
        'organization_id' => $this->orgA->id,
        'user_id' => $this->editorA->id,
        'judul' => 'Agenda Editor',
        'deskripsi' => 'Deskripsi.',
        'tanggal_pelaksanaan' => '2026-12-20',
        'status' => 'published',
    ]);

    $this->editorA->delete();

    $post = Post::withoutGlobalScopes()->find($this->postA->id);
    $keptActivity = Activity::withoutGlobalScopes()->find($activity->id);

    expect($post)->not->toBeNull()
        ->and($post->user_id)->toBeNull()
        ->and($keptActivity)->not->toBeNull()
        ->and($keptActivity->user_id)->toBeNull();
});

test('AUD-H16: public structure hides pending and rejected periods', function () {
    $make = fn (string $name, string $status, string $start, string $end) => OrganizationPeriod::withoutGlobalScopes()->create([
        'organization_id' => $this->orgA->id,
        'period_name' => $name,
        'start_date' => $start,
        'end_date' => $end,
        'status' => $status,
    ]);

    $active = $make('Periode Aktif', 'active', '2026-01-01', '2026-12-31');
    $pending = $make('Periode Pending', 'pending', '2027-01-01', '2027-12-31');
    $rejected = $make('Periode Ditolak', 'rejected', '2028-01-01', '2028-12-31');

    $response = $this->getJson("/api/public/organizations/{$this->orgA->subdomain}/structure")->assertOk();
    $ids = collect($response->json('data.available_periods'))->pluck('id')->all();

    expect($ids)->toContain($active->id)
        ->not->toContain($pending->id)
        ->not->toContain($rejected->id);

    $this->getJson("/api/public/organizations/{$this->orgA->subdomain}/structure?period_id={$pending->id}")->assertNotFound();
    $this->getJson("/api/public/organizations/{$this->orgA->subdomain}/structure?period_id={$rejected->id}")->assertNotFound();
});

test('AUD-M02: member CSV export neutralizes spreadsheet formulas', function () {
    Member::withoutGlobalScopes()->create([
        'organization_id' => $this->orgA->id,
        'nim' => '1002',
        'name' => '=HYPERLINK("http://evil.test","klik")',
    ]);

    $response = $this->actingAs($this->adminA, 'sanctum')->get('/api/members/export');
    $response->assertOk();
    $csv = $response->streamedContent();

    expect($csv)->toContain("'=HYPERLINK")
        ->not->toContain(',"=HYPERLINK');
});

test('Member linking rejects orphan users without organization for non-Super-Admin', function () {
    $orphan = User::factory()->create(['organization_id' => null, 'status' => 'active']);

    $this->actingAs($this->adminA, 'sanctum')
        ->postJson('/api/members', ['nim' => '1003', 'name' => 'Anggota Baru', 'user_id' => $orphan->id])
        ->assertStatus(422);

    expect(Member::withoutGlobalScopes()->where('nim', '1003')->exists())->toBeFalse();
});

test('AUD-M05: activity log and notification pagination are capped at 100', function () {
    $this->actingAs($this->adminA, 'sanctum')
        ->getJson('/api/activity-logs?per_page=999999')
        ->assertOk()
        ->assertJsonPath('meta.per_page', 100);

    $this->actingAs($this->adminA, 'sanctum')
        ->getJson('/api/notifications?limit=999999')
        ->assertOk();
});

test('AUD-H09: password reset URL uses config frontend_url (config:cache safe)', function () {
    config(['app.frontend_url' => 'https://ormawa.example.test']);

    $mail = (new ResetPassword('reset-token-sample'))->toMail($this->adminA);

    expect($mail->actionUrl)->toStartWith('https://ormawa.example.test/reset-password?token=reset-token-sample');
});

test('AUD-C11: public agenda search uses location column without SQL error', function () {
    Activity::withoutGlobalScopes()->create([
        'organization_id' => $this->orgA->id,
        'user_id' => $this->adminA->id,
        'judul' => 'Seminar Teknologi',
        'deskripsi' => 'Seminar tahunan.',
        'location' => 'Auditorium Utama',
        'tanggal_pelaksanaan' => now()->addDays(3)->toDateString(),
        'status' => 'published',
    ]);

    $response = $this->getJson('/api/public/agenda?search=Auditorium')->assertOk();

    expect(collect($response->json('data'))->pluck('tempat')->all())->toContain('Auditorium Utama');
});
