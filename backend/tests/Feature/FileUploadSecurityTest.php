<?php

use App\Models\Media;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');

    $this->orgA = Organization::create([
        'nama' => 'HMIF Upload Security',
        'jenis' => 'HMPS',
        'subdomain' => 'hmif-upload-sec',
        'status' => 'active',
        'modul_aktif' => [
            'public_website_enabled' => true,
            'documents' => true,
            'galeri' => true,
        ],
    ]);

    $this->orgB = Organization::create([
        'nama' => 'BEM Upload Security',
        'jenis' => 'BEM',
        'subdomain' => 'bem-upload-sec',
        'status' => 'active',
        'modul_aktif' => [
            'public_website_enabled' => true,
            'documents' => true,
            'galeri' => true,
        ],
    ]);

    $this->adminA = User::factory()->create([
        'organization_id' => $this->orgA->id,
        'status' => 'active',
    ]);
    $this->adminA->assignRole('Admin Organisasi');

    $this->adminB = User::factory()->create([
        'organization_id' => $this->orgB->id,
        'status' => 'active',
    ]);
    $this->adminB->assignRole('Admin Organisasi');

    $this->contributorA = User::factory()->create([
        'organization_id' => $this->orgA->id,
        'status' => 'active',
    ]);
    $this->contributorA->assignRole('Kontributor');
});

test('AUD-C01: post cover_image rejects php, html, svg, and polyglot base64 payloads with 422', function () {
    $phpTag = '<' . '?php echo "blocked"; ?' . '>';
    $payloads = [
        'php' => 'data:image/php;base64,' . base64_encode($phpTag),
        'phtml' => 'data:image/phtml;base64,' . base64_encode($phpTag),
        'html' => 'data:image/html;base64,' . base64_encode('<script>alert(1)</script>'),
        'svg' => 'data:image/svg+xml;base64,' . base64_encode('<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>'),
        'polyglot-jpeg' => 'data:image/jpeg;base64,' . base64_encode($phpTag),
        'fake-bytes' => 'data:image/png;base64,' . base64_encode('not-a-real-png-binary'),
    ];

    foreach ($payloads as $label => $coverImage) {
        $this->actingAs($this->contributorA, 'sanctum')
            ->postJson('/api/posts', [
                'judul' => 'Attempt ' . $label,
                'konten' => '<p>Konten uji</p>',
                'cover_image' => $coverImage,
                'status' => 'draft',
            ])
            ->assertStatus(422);
    }

    expect(Storage::disk('public')->allFiles('posts/covers'))->toBeEmpty();
});

test('AUD-C01: post cover_image rejects oversize base64 payload exceeding 5MB', function () {
    $oversize = 'data:image/png;base64,' . base64_encode(str_repeat('A', 5 * 1024 * 1024 + 1024));

    $this->actingAs($this->contributorA, 'sanctum')
        ->postJson('/api/posts', [
            'judul' => 'Oversize Cover',
            'konten' => '<p>Konten</p>',
            'cover_image' => $oversize,
            'status' => 'draft',
        ])
        ->assertStatus(422);

    expect(Storage::disk('public')->allFiles('posts/covers'))->toBeEmpty();
});

test('AUD-C01: post cover_image accepts valid raster base64 image and stores server-generated webp', function () {
    $validPng = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    $res = $this->actingAs($this->contributorA, 'sanctum')
        ->postJson('/api/posts', [
            'judul' => 'Valid Cover Post',
            'konten' => '<p>Valid</p>',
            'cover_image' => $validPng,
            'status' => 'draft',
        ]);

    $res->assertStatus(201);
    $coverPath = $res->json('data.cover_image');
    expect($coverPath)->toStartWith('/storage/posts/covers/');
    expect($coverPath)->toEndWith('.webp');
    Storage::disk('public')->assertExists(str_replace('/storage/', '', $coverPath));
});

test('AUD-C02: media upload rejects SVG, executable, MIME mismatch, and corrupt polyglot without raw fallback', function () {
    $phpTag = '<' . '?php echo "blocked"; ?' . '>';
    $svgFile = UploadedFile::fake()->createWithContent('xss.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
    $phpAsJpg = UploadedFile::fake()->createWithContent('shell.jpg', $phpTag);
    $htmlWithImageExt = UploadedFile::fake()->createWithContent('evil.png', '<html><script>alert(1)</script></html>');
    $corruptJpg = UploadedFile::fake()->createWithContent('broken.jpg', "\xFF\xD8\xFF\xE0not-a-valid-jpeg-body");

    foreach ([$svgFile, $phpAsJpg, $htmlWithImageExt, $corruptJpg] as $badFile) {
        $this->actingAs($this->adminA, 'sanctum')
            ->postJson('/api/upload-image', ['image' => $badFile])
            ->assertStatus(422);
    }

    expect(Storage::disk('public')->allFiles('gallery-images'))->toBeEmpty();
    expect(Storage::disk('public')->allFiles('media-gallery'))->toBeEmpty();
});

test('AUD-H03 & AUD-H02: organization logo rejects SVG and update rejects directory traversal path injection', function () {
    $svgLogo = UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>');

    $this->actingAs($this->adminA, 'sanctum')
        ->postJson("/api/organizations/{$this->orgA->id}/upload-logo", ['logo' => $svgLogo])
        ->assertStatus(422);

    Storage::disk('public')->put('organizations/logos/org-b-protected.webp', 'protected-logo-bytes');

    $this->actingAs($this->adminA, 'sanctum')
        ->putJson("/api/organizations/{$this->orgA->id}", [
            'hero_image' => '/storage/organizations/heroes/../../organizations/logos/org-b-protected.webp',
        ])
        ->assertStatus(422);

    $this->orgA->update(['hero_image' => '/storage/organizations/heroes/../../organizations/logos/org-b-protected.webp']);
    $this->actingAs($this->adminA, 'sanctum')
        ->deleteJson("/api/organizations/{$this->orgA->id}/hero")
        ->assertStatus(200);

    Storage::disk('public')->assertExists('organizations/logos/org-b-protected.webp');
});

test('AUD-H04: internal documents are stored on private local disk and unpublished media images cannot be downloaded via public document endpoint', function () {
    $internalPdf = UploadedFile::fake()->create('Rahasia_LPJ.pdf', 120, 'application/pdf');

    $uploadRes = $this->actingAs($this->adminA, 'sanctum')
        ->postJson('/api/documents', [
            'name' => 'LPJ Rahasia Internal',
            'file' => $internalPdf,
            'category' => 'LPJ',
            'visibility' => 'internal',
        ]);

    $uploadRes->assertStatus(201);
    $docId = $uploadRes->json('data.id');
    $doc = Media::withoutGlobalScopes()->findOrFail($docId);

    Storage::disk('local')->assertExists($doc->path);
    Storage::disk('public')->assertMissing($doc->path);
    expect($uploadRes->json('data.download_url'))->toContain("/api/documents/{$docId}/download");

    // Reset auth guards so guest checks are truly unauthenticated
    $this->app['auth']->forgetGuards();

    $this->getJson("/api/public/organizations/{$this->orgA->subdomain}/documents/{$docId}/download")->assertStatus(403);
    $this->getJson("/api/documents/{$docId}/download")->assertStatus(401);

    $this->actingAs($this->adminB, 'sanctum')
        ->getJson("/api/documents/{$docId}/download")
        ->assertStatus(403);

    $this->actingAs($this->adminA, 'sanctum')
        ->getJson("/api/documents/{$docId}/download")
        ->assertStatus(200);

    $imgRes = $this->actingAs($this->adminA, 'sanctum')
        ->postJson('/api/upload-image', [
            'image' => UploadedFile::fake()->image('draft_photo.png', 200, 200),
            'is_published_to_gallery' => false,
        ]);
    $imgRes->assertStatus(200);
    $imgId = $imgRes->json('id');

    $this->getJson("/api/public/organizations/{$this->orgA->subdomain}/documents/{$imgId}/download")
        ->assertStatus(404);
});

test('AUD-H04: document upload rejects PHP script disguised with .pdf extension', function () {
    $phpTag = '<' . '?php echo "blocked"; ?' . '>';
    $evilPdf = UploadedFile::fake()->createWithContent('shell.pdf', $phpTag);

    $this->actingAs($this->adminA, 'sanctum')
        ->postJson('/api/documents', [
            'name' => 'Malicious PDF',
            'file' => $evilPdf,
            'visibility' => 'public',
        ])
        ->assertStatus(422);

    expect(Storage::disk('public')->allFiles('documents'))->toBeEmpty();
    expect(Storage::disk('local')->allFiles('documents'))->toBeEmpty();
});
