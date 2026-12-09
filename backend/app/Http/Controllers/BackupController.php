<?php

namespace App\Http\Controllers;

use App\Models\Activity;
use App\Models\Committee;
use App\Models\Media;
use App\Models\Organization;
use App\Models\Post;
use App\Services\ActivityLogService;
use App\Services\SecureFileUploadService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BackupController extends Controller
{
    // 1. Ekspor Seluruh Data Konten ke File JSON
    public function export(Request $request)
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();
        if (!$user || (!$user->hasRole('Super Admin') && !$user->can('organizations.manage'))) {
            abort(403, 'Unauthorized. Anda tidak memiliki izin untuk mengelola cadangan/arsip data.');
        }

        if ($user->hasRole('Super Admin')) {
            $orgId = $request->filled('organization_id') ? (int)$request->organization_id : ($user->organization_id ? (int)$user->organization_id : 0);
            if (!$orgId || !Organization::whereKey($orgId)->exists()) {
                abort(422, 'Super Admin wajib menentukan organization_id yang valid untuk ekspor.');
            }
        } else {
            $orgId = (int)$user->organization_id;
            if (!$orgId) {
                abort(403, 'Unauthorized. Akun tidak terasosiasi dengan organisasi.');
            }
        }

        $organization = Organization::find($orgId);

        $exportData = [
            'meta' => [
                'exported_at'      => now()->toDateTimeString(),
                'exported_by'      => $user->name,
                'organization_id'  => $orgId,
                'cms_version'      => '1.0.0',
            ],
            'posts'        => Post::where('organization_id', $orgId)->get(),
            'activities'   => Activity::where('organization_id', $orgId)->get(),
            'committees'   => Committee::where('organization_id', $orgId)->get(),
            'media'        => Media::where('organization_id', $orgId)->get(),
            'settings'     => $organization ? $organization->only([
                'nama',
                'jenis',
                'subdomain',
                'logo',
                'warna_tema',
                'modul_aktif',
                'label_menu',
                'status',
            ]) : null,
        ];

        $jsonContent = json_encode($exportData, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
        $filename    = 'backup-cms-ormawa-' . date('Y-m-d_H-i-s') . '.json';

        // Catat ke Audit Log
        ActivityLogService::log('EXPORT', 'Backup', "Mengekspor data arsip konten organisasi ke {$filename}");

        return response($jsonContent, 200, [
            'Content-Type'        => 'application/json',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    // 2. Impor Data Konten dari File JSON
    public function import(Request $request)
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();
        if (!$user || (!$user->hasRole('Super Admin') && !$user->can('organizations.manage'))) {
            abort(403, 'Unauthorized. Anda tidak memiliki izin untuk mengelola cadangan/arsip data.');
        }

        $request->validate([
            'backup_file' => 'required|file|mimes:json,txt|max:10240', // Max 10MB
        ]);

        $file    = $request->file('backup_file');
        $content = json_decode(file_get_contents($file->getRealPath()), true);

        if (!$content || !isset($content['meta'])) {
            return response()->json([
                'status'  => 'error',
                'message' => 'Format file backup JSON tidak valid!'
            ], 422);
        }

        $isSuperAdmin = $user->hasRole('Super Admin');
        if ($isSuperAdmin) {
            $orgId = $request->filled('organization_id') ? (int)$request->organization_id : ($user->organization_id ? (int)$user->organization_id : 0);
            if (!$orgId || !Organization::whereKey($orgId)->exists()) {
                abort(422, 'Super Admin wajib menentukan organization_id yang valid untuk impor.');
            }
        } else {
            $orgId = (int)$user->organization_id;
            if (!$orgId) {
                abort(403, 'Unauthorized. Akun tidak terasosiasi dengan organisasi.');
            }
        }

        $canPublishPosts = $isSuperAdmin || $user->can('posts.publish');
        $canPublishAgenda = $isSuperAdmin || $user->can('agenda.publish');

        DB::transaction(function () use ($content, $orgId, $user, $isSuperAdmin, $canPublishPosts, $canPublishAgenda) {
            if (!empty($content['settings']) && is_array($content['settings']) && $organization = Organization::find($orgId)) {
                $settings = $content['settings'];
                $orgPayload = [];

                if (!empty($settings['warna_tema']) && is_string($settings['warna_tema']) && preg_match('/^#[0-9a-fA-F]{3,8}$/', $settings['warna_tema'])) {
                    $orgPayload['warna_tema'] = $settings['warna_tema'];
                }
                if (isset($settings['modul_aktif']) && is_array($settings['modul_aktif'])) {
                    $orgPayload['modul_aktif'] = $settings['modul_aktif'];
                }
                if (isset($settings['label_menu']) && is_array($settings['label_menu'])) {
                    $orgPayload['label_menu'] = $settings['label_menu'];
                }
                if (isset($settings['logo']) && is_string($settings['logo']) && SecureFileUploadService::extractSafeRelativePath($settings['logo'], 'organizations/logos') !== null) {
                    $orgPayload['logo'] = $settings['logo'];
                }

                // Governance protection: non-Super Admin CANNOT self-reactivate org or hijack nama/subdomain via backup JSON
                if ($isSuperAdmin) {
                    if (!empty($settings['nama']) && is_string($settings['nama'])) {
                        $orgPayload['nama'] = Str::limit(trim($settings['nama']), 255, '');
                    }
                    if (!empty($settings['jenis']) && in_array($settings['jenis'], ['HMPS', 'UKM', 'BEM', 'Senat', 'Lainnya'], true)) {
                        $orgPayload['jenis'] = $settings['jenis'];
                    }
                }

                if (!empty($orgPayload)) {
                    $organization->fill($orgPayload);
                    $organization->save();
                }
            }

            // Restore Posts / Artikel (strictly scoped by organization_id to prevent cross-tenant overwrite)
            if (!empty($content['posts']) && is_array($content['posts'])) {
                foreach ($content['posts'] as $p) {
                    if (!is_array($p)) {
                        continue;
                    }
                    $rawSlug = (string) ($p['slug'] ?? Str::slug($p['judul'] ?? ($p['title'] ?? 'post')));
                    $slug = Str::slug($rawSlug) ?: ('post-' . Str::random(6));

                    $belongsToOtherOrg = Post::withoutGlobalScopes()
                        ->where('slug', $slug)
                        ->where('organization_id', '!=', $orgId)
                        ->exists();
                    if ($belongsToOtherOrg) {
                        $slug .= '-' . $orgId . '-' . Str::random(4);
                    }

                    $coverImage = null;
                    if (!empty($p['cover_image']) && is_string($p['cover_image']) && SecureFileUploadService::extractSafeRelativePath($p['cover_image'], 'posts/covers') !== null) {
                        $coverImage = $p['cover_image'];
                    }

                    $allowedPostStatuses = $canPublishPosts ? ['draft', 'review', 'published', 'archived', 'rejected'] : ['draft', 'review'];
                    $postStatus = in_array($p['status'] ?? 'draft', $allowedPostStatuses, true) ? $p['status'] : 'draft';

                    Post::withoutGlobalScopes()->updateOrCreate(
                        ['organization_id' => $orgId, 'slug' => $slug],
                        [
                            'organization_id' => $orgId,
                            'user_id'         => $user->id,
                            'judul'           => Str::limit((string) ($p['judul'] ?? $p['title'] ?? 'Judul belum diisi'), 255, ''),
                            'slug'            => $slug,
                            'konten'          => (string) ($p['konten'] ?? $p['content'] ?? ''),
                            'excerpt'         => isset($p['excerpt']) ? (string) $p['excerpt'] : null,
                            'cover_image'     => $coverImage,
                            'status'          => $postStatus,
                            'published_at'    => $postStatus === 'published' ? ($p['published_at'] ?? now()) : null,
                        ]
                    );
                }
            }

            // Restore Activities / Agenda (strictly scoped by organization_id)
            if (!empty($content['activities']) && is_array($content['activities'])) {
                foreach ($content['activities'] as $act) {
                    if (!is_array($act)) {
                        continue;
                    }
                    $judul = Str::limit((string) ($act['judul'] ?? $act['title'] ?? 'Agenda'), 255, '');
                    $allowedActStatuses = $canPublishAgenda ? ['draft', 'review', 'published', 'rejected', 'revision_requested'] : ['draft', 'review'];
                    $actStatus = in_array($act['status'] ?? 'draft', $allowedActStatuses, true) ? $act['status'] : 'draft';

                    Activity::withoutGlobalScopes()->updateOrCreate(
                        ['organization_id' => $orgId, 'judul' => $judul],
                        [
                            'organization_id'      => $orgId,
                            'user_id'              => $user->id,
                            'judul'                => $judul,
                            'deskripsi'            => $act['deskripsi'] ?? $act['description'] ?? null,
                            'description'          => $act['description'] ?? $act['deskripsi'] ?? null,
                            'location'             => $act['location'] ?? null,
                            'tanggal_pelaksanaan'  => $act['tanggal_pelaksanaan'] ?? $act['start_time'] ?? now()->toDateString(),
                            'start_time'           => $act['start_time'] ?? ($act['tanggal_pelaksanaan'] ?? now()),
                            'end_time'             => $act['end_time'] ?? ($act['tanggal_pelaksanaan'] ?? now()),
                            'status'               => $actStatus,
                        ]
                    );
                }
            }

            // Restore Committees / Pengurus (strictly scoped & safe photo validation)
            if (!empty($content['committees']) && is_array($content['committees'])) {
                foreach ($content['committees'] as $c) {
                    if (!is_array($c)) {
                        continue;
                    }
                    $safePhoto = null;
                    if (!empty($c['photo']) && is_string($c['photo']) && SecureFileUploadService::extractSafeRelativePath($c['photo'], 'committees') !== null) {
                        $safePhoto = $c['photo'];
                    }

                    Committee::withoutGlobalScopes()->updateOrCreate(
                        [
                            'organization_id' => $orgId,
                            'name'            => Str::limit((string) ($c['name'] ?? 'Nama belum diisi'), 255, ''),
                            'position'        => Str::limit((string) ($c['position'] ?? 'Anggota'), 255, ''),
                        ],
                        [
                            'organization_id' => $orgId,
                            'user_id'         => $user->id,
                            'name'            => Str::limit((string) ($c['name'] ?? 'Nama belum diisi'), 255, ''),
                            'position'        => Str::limit((string) ($c['position'] ?? 'Anggota'), 255, ''),
                            'department'      => $c['department'] ?? null,
                            'period'          => $c['period'] ?? date('Y'),
                            'photo'           => $safePhoto,
                            'status'          => in_array($c['status'] ?? 'active', ['active', 'inactive'], true) ? $c['status'] : 'active',
                        ]
                    );
                }
            }
        });

        // Catat ke Audit Log
        ActivityLogService::log('IMPORT', 'Backup', 'Mengimpor dan memulihkan data konten arsip dari file JSON');

        return response()->json([
            'status'  => 'success',
            'message' => 'Data arsip konten berhasil diimpor dan dipulihkan!'
        ]);
    }
}