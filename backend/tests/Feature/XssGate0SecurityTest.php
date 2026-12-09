<?php

use App\Models\Announcement;
use App\Models\Organization;
use App\Models\Post;
use App\Models\User;
use App\Services\SecurityService;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    $this->orgA = Organization::create([
        'nama' => 'HMIF XSS Gate 0',
        'jenis' => 'HMPS',
        'subdomain' => 'hmif-xss-g0',
        'status' => 'active',
        'warna_tema' => '#00346F',
    ]);

    $this->adminA = User::factory()->create([
        'organization_id' => $this->orgA->id,
        'status' => 'active',
        'password' => Hash::make('StrongPass123!'),
    ]);
    $this->adminA->assignRole('Admin Organisasi');
});

test('AUD-C06: SecurityService::sanitizeHtml blocks script, svg, unquoted javascript:, data:text/html, style, and event handler bypasses', function () {
    $xssPayloads = [
        '<script>alert(1)</script><p>Safe</p>',
        '<a href=javascript:alert(1)>Unquoted JS</a>',
        '<a href="java&#x09;script:alert(1)">Encoded JS</a>',
        '<a href="data:text/html,<script>alert(1)</script>">Data HTML</a>',
        '<a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">Data Base64</a>',
        '<img src="x" onerror="alert(1)" />',
        '<img src="data:image/svg+xml,<svg onload=alert(1)>" />',
        '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><script>alert(1)</script></svg>',
        '<iframe src="https://evil.example"></iframe>',
        '<p style="background:url(javascript:alert(1))" onclick="alert(1)">Styled</p>',
        '<form action="https://evil.example"><button formaction="javascript:alert(1)">Go</button></form>',
    ];

    foreach ($xssPayloads as $payload) {
        $clean = SecurityService::sanitizeHtml($payload);
        expect($clean)->not->toMatch('/<script|<svg|<iframe|<form|onerror|onload|onclick|javascript:|data:text\/html|data:image\/svg|style=/i');
    }

    // Legitimate TipTap content is preserved and target="_blank" receives rel="noopener noreferrer"
    $validHtml = '<h2>Judul</h2><p>Paragraf <strong>tebal</strong> dan <a href="https://iti.ac.id" target="_blank">tautan</a>.</p><img src="/storage/gallery-images/test.webp" alt="Foto">';
    $sanitizedValid = SecurityService::sanitizeHtml($validHtml);
    expect($sanitizedValid)->toContain('<h2>Judul</h2>');
    expect($sanitizedValid)->toContain('<strong>tebal</strong>');
    expect($sanitizedValid)->toContain('href="https://iti.ac.id"');
    expect($sanitizedValid)->toContain('rel="noopener noreferrer"');
    expect($sanitizedValid)->toContain('src="/storage/gallery-images/test.webp"');
});

test('AUD-C06: Post and Announcement persistence automatically strips XSS payloads on save', function () {
    $postRes = $this->actingAs($this->adminA, 'sanctum')
        ->postJson('/api/posts', [
            'judul' => 'Berita Aman <script>alert(1)</script>',
            'konten' => '<p>Halo</p><a href=javascript:alert(document.cookie)>Klik</a><img src=x onerror=alert(1)>',
            'status' => 'published',
        ]);

    $postRes->assertStatus(201);
    $post = Post::findOrFail($postRes->json('data.id'));
    expect($post->judul)->not->toContain('<script>');
    expect($post->konten)->not->toMatch('/javascript:|onerror|<script/i');

    $annRes = $this->actingAs($this->adminA, 'sanctum')
        ->postJson('/api/announcements', [
            'title' => 'Pengumuman <svg onload=alert(1)>',
            'content' => '<p>Isi</p><a href="data:text/html;base64,PHNjcmlwdD4=">Bad</a>',
            'priority' => 'normal',
            'status' => 'published',
        ]);

    $annRes->assertStatus(201);
    $ann = Announcement::findOrFail($annRes->json('data.id'));
    expect($ann->title)->not->toContain('<svg');
    expect($ann->content)->not->toContain('data:text/html');
});

test('AUD-C05 & AUD-H18: Organization settings reject malicious ga_tracking_id, invalid warna_tema, and javascript: social URLs', function () {
    // 1. Malicious ga_tracking_id XSS payload rejected with 422
    $this->actingAs($this->adminA, 'sanctum')
        ->putJson("/api/organizations/{$this->orgA->id}", [
            'ga_tracking_id' => "');alert(localStorage.getItem('auth_token'));//",
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['ga_tracking_id']);

    // 2. Invalid warna_tema rejected with 422
    $this->actingAs($this->adminA, 'sanctum')
        ->putJson("/api/organizations/{$this->orgA->id}", [
            'warna_tema' => 'red; background:url(javascript:alert(1))',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['warna_tema']);

    // 3. javascript: URI in media_sosial rejected with 422
    $this->actingAs($this->adminA, 'sanctum')
        ->putJson("/api/organizations/{$this->orgA->id}", [
            'media_sosial' => [
                'youtube' => 'javascript:alert(1)',
            ],
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['media_sosial.youtube']);

    // 4. Valid GA4 ID, hex color, and safe social handles/URLs accepted
    $this->actingAs($this->adminA, 'sanctum')
        ->putJson("/api/organizations/{$this->orgA->id}", [
            'ga_tracking_id' => 'G-VALID12345',
            'warna_tema' => '#00346F',
            'media_sosial' => [
                'instagram' => '@hmif_iti',
                'youtube' => 'https://youtube.com/@hmif_iti',
            ],
        ])
        ->assertStatus(200);

    expect($this->orgA->fresh()->ga_tracking_id)->toBe('G-VALID12345');
});
