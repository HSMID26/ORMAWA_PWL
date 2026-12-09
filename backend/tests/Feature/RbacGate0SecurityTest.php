<?php

use App\Models\Activity;
use App\Models\Announcement;
use App\Models\Category;
use App\Models\Organization;
use App\Models\Post;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->orgA = Organization::create([
        'nama' => 'HMIF RBAC Gate 0',
        'jenis' => 'HMPS',
        'subdomain' => 'hmif-rbac-g0',
        'status' => 'active',
        'modul_aktif' => ['public_website_enabled' => true, 'agenda' => true, 'posts' => true],
    ]);

    $this->orgB = Organization::create([
        'nama' => 'BEM RBAC Gate 0',
        'jenis' => 'BEM',
        'subdomain' => 'bem-rbac-g0',
        'status' => 'active',
        'modul_aktif' => ['public_website_enabled' => true, 'agenda' => true, 'posts' => true],
    ]);

    $this->superAdmin = User::factory()->create([
        'name' => 'Super Admin Gate0',
        'email' => 'sa-rbac-g0@iti.ac.id',
        'password' => Hash::make('StrongPass123!'),
        'organization_id' => null,
        'status' => 'active',
    ]);
    $this->superAdmin->assignRole('Super Admin');

    $this->adminA1 = User::factory()->create([
        'name' => 'Admin Org A1',
        'email' => 'admin-a1-rbac-g0@iti.ac.id',
        'password' => Hash::make('StrongPass123!'),
        'organization_id' => $this->orgA->id,
        'status' => 'active',
    ]);
    $this->adminA1->assignRole('Admin Organisasi');

    $this->adminA2 = User::factory()->create([
        'name' => 'Admin Org A2',
        'email' => 'admin-a2-rbac-g0@iti.ac.id',
        'password' => Hash::make('StrongPass123!'),
        'organization_id' => $this->orgA->id,
        'status' => 'active',
    ]);
    $this->adminA2->assignRole('Admin Organisasi');

    $this->editorA = User::factory()->create([
        'name' => 'Editor Org A',
        'email' => 'editor-a-rbac-g0@iti.ac.id',
        'password' => Hash::make('StrongPass123!'),
        'organization_id' => $this->orgA->id,
        'status' => 'active',
    ]);
    $this->editorA->assignRole('Editor');

    $this->contributorA = User::factory()->create([
        'name' => 'Kontributor Org A',
        'email' => 'contrib-a-rbac-g0@iti.ac.id',
        'password' => Hash::make('StrongPass123!'),
        'organization_id' => $this->orgA->id,
        'status' => 'active',
    ]);
    $this->contributorA->assignRole('Kontributor');

    $this->adminB = User::factory()->create([
        'name' => 'Admin Org B',
        'email' => 'admin-b-rbac-g0@iti.ac.id',
        'password' => Hash::make('StrongPass123!'),
        'organization_id' => $this->orgB->id,
        'status' => 'active',
    ]);
    $this->adminB->assignRole('Admin Organisasi');
});

test('AUD-C04: Kontributor cannot escalate privileges or modify settings/users/activities via legacy web controllers', function () {
    // 1. Self-escalation attempt via UserWebController PUT /users/{own_id}
    $this->actingAs($this->contributorA)
        ->put("/users/{$this->contributorA->id}", [
            'name' => $this->contributorA->name,
            'email' => $this->contributorA->email,
            'role' => 'Admin Organisasi',
            'status' => 'active',
        ])
        ->assertStatus(403);
    expect($this->contributorA->fresh()->hasRole('Admin Organisasi'))->toBeFalse();

    // 2. Create Admin Organisasi attempt via POST /users
    $this->actingAs($this->contributorA)
        ->post('/users', [
            'name' => 'Rogue Admin',
            'email' => 'rogue@iti.ac.id',
            'password' => 'StrongPass123!',
            'role' => 'Admin Organisasi',
            'status' => 'active',
        ])
        ->assertStatus(403);

    // 3. Organization settings web endpoint blocked
    $this->actingAs($this->contributorA)
        ->post('/organization/settings', [
            'nama' => 'Hijacked Org',
            'jenis' => 'HMPS',
            'warna_tema' => '#111111',
        ])
        ->assertStatus(403);

    // 4. Legacy Web activities/media/committees/backup blocked for Kontributor
    $this->actingAs($this->contributorA)->get('/activities-view')->assertStatus(403);
    $this->actingAs($this->contributorA)->get('/media')->assertStatus(403);
    $this->actingAs($this->contributorA)->get('/committees-view')->assertStatus(403);
    $this->actingAs($this->contributorA)->get('/backup-view')->assertStatus(403);
});

test('AUD-C07: non-AdminOrganisasi role granted users.manage CANNOT reset Super Admin password or edit other org users', function () {
    $editorRole = Role::where('name', 'Editor')->firstOrFail();
    $editorRole->givePermissionTo('users.manage');

    // Attempt to reset Super Admin password -> 403
    $this->actingAs($this->editorA->fresh(), 'sanctum')
        ->postJson("/api/users/{$this->superAdmin->id}/reset-password", [
            'password' => 'HijackedPass123!',
        ])
        ->assertStatus(403);

    // Attempt to edit Super Admin -> 403
    $this->actingAs($this->editorA->fresh(), 'sanctum')
        ->putJson("/api/users/{$this->superAdmin->id}", [
            'name' => 'Pwned Super Admin',
        ])
        ->assertStatus(403);

    // Attempt to edit user in Org B -> 403
    $this->actingAs($this->editorA->fresh(), 'sanctum')
        ->putJson("/api/users/{$this->adminB->id}", [
            'name' => 'Cross Tenant Edit',
        ])
        ->assertStatus(403);

    // Attempt to deactivate another Admin Organisasi in same org -> 403
    $this->actingAs($this->adminA1, 'sanctum')
        ->postJson("/api/users/{$this->adminA2->id}/deactivate")
        ->assertStatus(403);

    // Super Admin cannot delete self or last Super Admin -> 422
    $this->actingAs($this->superAdmin, 'sanctum')
        ->deleteJson("/api/users/{$this->superAdmin->id}")
        ->assertStatus(422);
});

test('AUD-H05: GET /api/organizations blocks unauthorized roles and scopes non-Super-Admin strictly to own org without leaking other orgs', function () {
    // Kontributor has neither organizations.view nor organizations.manage -> 403
    $this->actingAs($this->contributorA, 'sanctum')
        ->getJson('/api/organizations')
        ->assertStatus(403);

    // Admin Organisasi A only receives Org A (not Org B)
    $res = $this->actingAs($this->adminA1, 'sanctum')
        ->getJson('/api/organizations');
    $res->assertStatus(200);
    $orgIds = collect($res->json('data'))->pluck('id')->all();
    expect($orgIds)->toBe([$this->orgA->id]);
    expect($orgIds)->not->toContain($this->orgB->id);

    // Super Admin sees all orgs
    $saRes = $this->actingAs($this->superAdmin, 'sanctum')
        ->getJson('/api/organizations');
    $saRes->assertStatus(200);
    expect(collect($saRes->json('data'))->pluck('id')->all())->toContain($this->orgA->id, $this->orgB->id);
});

test('AUD-H06: BackupController::import prevents subdomain/status hijacking and cross-tenant post overwrite', function () {
    $postB = Post::withoutGlobalScopes()->create([
        'organization_id' => $this->orgB->id,
        'user_id' => $this->adminB->id,
        'judul' => 'Org B Original Post',
        'slug' => 'shared-protected-slug',
        'konten' => '<p>Org B Secret</p>',
        'status' => 'published',
    ]);

    $payload = [
        'meta' => ['cms_version' => '1.0.0'],
        'settings' => [
            'nama' => 'Hijacked Name',
            'subdomain' => 'hijacked-sub',
            'status' => 'inactive',
            'warna_tema' => '#123456',
        ],
        'posts' => [
            [
                'judul' => 'Attempted Overwrite',
                'slug' => 'shared-protected-slug',
                'konten' => '<p>Malicious Overwrite</p>',
                'status' => 'published',
            ],
        ],
    ];

    $backupFile = UploadedFile::fake()->createWithContent('backup.json', json_encode($payload));

    // Admin A imports backup -> must NOT alter Org A nama/subdomain/status AND must NOT touch Org B post
    $this->actingAs($this->adminA1, 'sanctum')
        ->postJson('/api/backup/import', ['backup_file' => $backupFile])
        ->assertStatus(200);

    $this->orgA->refresh();
    expect($this->orgA->nama)->toBe('HMIF RBAC Gate 0');
    expect($this->orgA->subdomain)->toBe('hmif-rbac-g0');
    expect($this->orgA->status)->toBe('active');
    expect($this->orgA->warna_tema)->toBe('#123456');

    $postB->refresh();
    expect($postB->organization_id)->toBe($this->orgB->id);
    expect($postB->judul)->toBe('Org B Original Post');
});

test('AUD-H07: public /calendar.ics exposes only published activities from active organizations', function () {
    Activity::withoutGlobalScopes()->create([
        'organization_id' => $this->orgA->id,
        'user_id' => $this->adminA1->id,
        'judul' => 'Agenda Internal Rahasia Draft',
        'title' => 'Agenda Internal Rahasia Draft',
        'deskripsi' => 'Draft only',
        'tanggal_pelaksanaan' => now()->addDays(2),
        'status' => 'draft',
    ]);

    Activity::withoutGlobalScopes()->create([
        'organization_id' => $this->orgA->id,
        'user_id' => $this->adminA1->id,
        'judul' => 'Agenda Publik Resmi Terbit',
        'title' => 'Agenda Publik Resmi Terbit',
        'deskripsi' => 'Public event',
        'tanggal_pelaksanaan' => now()->addDays(3),
        'status' => 'published',
    ]);

    $res = $this->get('/calendar.ics');
    $res->assertStatus(200);
    expect($res->getContent())->toContain('Agenda Publik Resmi Terbit');
    expect($res->getContent())->not->toContain('Agenda Internal Rahasia Draft');
});

test('AUD-H08: GET /api/global-search works via Sanctum Bearer token and respects module permissions', function () {
    Post::withoutGlobalScopes()->create([
        'organization_id' => $this->orgA->id,
        'user_id' => $this->adminA1->id,
        'judul' => 'Seminar Keamanan Informasi',
        'slug' => 'seminar-keamanan-' . Str::random(5),
        'konten' => '<p>Konten seminar</p>',
        'status' => 'draft',
    ]);

    Activity::withoutGlobalScopes()->create([
        'organization_id' => $this->orgA->id,
        'user_id' => $this->adminA1->id,
        'judul' => 'Seminar Internal Rahasia',
        'title' => 'Seminar Internal Rahasia',
        'deskripsi' => 'Internal agenda',
        'tanggal_pelaksanaan' => now()->addDays(1),
        'status' => 'draft',
    ]);

    // Kontributor accesses via Sanctum: sees posts (posts.view), does NOT see agendas (no agenda.view)
    $res = $this->actingAs($this->contributorA, 'sanctum')
        ->getJson('/api/global-search?q=Seminar');
    $res->assertStatus(200);
    $titles = collect($res->json('results'))->pluck('title')->all();
    expect($titles)->toContain('Seminar Keamanan Informasi');
    expect($titles)->not->toContain('Seminar Internal Rahasia');
});

test('AUD-H13 & AUD-H21: Kontributor cannot edit/delete published posts and cannot attach cross-tenant category_id', function () {
    $catOrgB = Category::withoutGlobalScopes()->create([
        'organization_id' => $this->orgB->id,
        'name' => 'Kategori Khusus Org B',
        'slug' => 'kategori-khusus-org-b-' . Str::random(4),
    ]);

    // Cross-tenant category_id rejected with 422
    $this->actingAs($this->contributorA, 'sanctum')
        ->postJson('/api/posts', [
            'judul' => 'Cross Tenant Cat Post',
            'konten' => '<p>Body</p>',
            'status' => 'draft',
            'category_id' => $catOrgB->id,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['category_id']);

    // Published post authored by contributor cannot be edited or deleted by contributor
    $publishedPost = Post::withoutGlobalScopes()->create([
        'organization_id' => $this->orgA->id,
        'user_id' => $this->contributorA->id,
        'judul' => 'Artikel Sudah Terbit',
        'slug' => 'artikel-sudah-terbit-' . Str::random(5),
        'konten' => '<p>Published content</p>',
        'status' => 'published',
        'published_at' => now(),
    ]);

    $this->actingAs($this->contributorA, 'sanctum')
        ->putJson("/api/posts/{$publishedPost->id}", ['judul' => 'Modified Published'])
        ->assertStatus(403);

    $this->actingAs($this->contributorA, 'sanctum')
        ->deleteJson("/api/posts/{$publishedPost->id}")
        ->assertStatus(403);

    // User without posts.create cannot create category or tag
    $noPermUser = User::factory()->create([
        'organization_id' => $this->orgA->id,
        'status' => 'active',
    ]);
    $this->actingAs($noPermUser, 'sanctum')
        ->postJson('/api/categories', ['name' => 'Unauthorized Cat'])
        ->assertStatus(403);
    $this->actingAs($noPermUser, 'sanctum')
        ->postJson('/api/tags', ['name' => 'Unauthorized Tag'])
        ->assertStatus(403);
    $this->actingAs($this->contributorA, 'sanctum')
        ->getJson('/api/analytics')
        ->assertStatus(403);
});
