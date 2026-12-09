<?php

namespace App\Http\Controllers;

use App\Models\Organization;
use App\Models\OrganizationPeriod;
use App\Models\OrganizationRegistration;
use App\Models\User;
use App\Services\ActivityLogService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SuperAdminController extends Controller
{
    /**
     * Helper to verify Super Admin role
     */
    protected function authorizeSuperAdmin(): void
    {
        if (!auth()->user() || !auth()->user()->hasRole('Super Admin')) {
            abort(403, 'Akses ditolak. Tindakan ini hanya dapat dilakukan oleh Super Admin.');
        }
    }

    /**
     * Tampilkan daftar pengajuan registrasi Ormawa yang masuk (Pending & Riwayat)
     */
    public function pendingRegistrations()
    {
        $this->authorizeSuperAdmin();

        $requests = OrganizationRegistration::where('status', 'pending')->latest()->get();
        $history  = OrganizationRegistration::whereIn('status', ['approved', 'rejected'])->latest()->take(20)->get();

        return view('superadmin.pending_registrations', compact('requests', 'history'));
    }

    /**
     * Setujui Pengajuan Pendaftaran Ormawa & Aktifkan Akun Admin
     */
    public function approve($id)
    {
        $this->authorizeSuperAdmin();

        $alreadyHandled = false;

        DB::transaction(function () use ($id, &$alreadyHandled) {
            $pending = OrganizationRegistration::whereKey($id)->lockForUpdate()->firstOrFail();
            if ($pending->status !== 'pending') {
                $alreadyHandled = true;
                return;
            }

            if (Organization::where('subdomain', $pending->organization_subdomain)->exists() || User::where('email', $pending->admin_email)->exists()) {
                abort(422, 'Subdomain organisasi atau email admin sudah digunakan.');
            }

            // 1. Buat Organisasi Baru
            $org = Organization::create([
                'nama'        => $pending->organization_name,
                'jenis'       => $pending->organization_type,
                'subdomain'   => $pending->organization_subdomain,
                'email'       => $pending->admin_email,
                'status'      => 'active',
                'modul_aktif' => [
                    'posts'         => true,
                    'agenda'        => true,
                    'announcements' => true,
                    'galeri'        => true,
                    'documents'     => true,
                    'structure'     => true,
                ],
                'warna_tema'  => '#1d4ed8',
            ]);

            // Provision default baseline categories
            \App\Http\Controllers\CategoryController::ensureDefaultCategories($org->id);

            // 2. Buat Akun Admin Organisasi
            $user = User::create([
                'name'            => trim($pending->admin_first_name . ' ' . $pending->admin_last_name),
                'email'           => $pending->admin_email,
                'password'        => $pending->admin_password,
                'organization_id' => $org->id,
                'status'          => 'active',
            ]);

            // 3. Assign Role Spatie
            $user->assignRole('Admin Organisasi');

            // 4. Buat Periode Default
            $currentYear = Carbon::now()->year;
            $periodName = "Periode {$currentYear}/" . ($currentYear + 1);
            OrganizationPeriod::create([
                'organization_id' => $org->id,
                'period_name'     => $periodName,
                'start_date'      => Carbon::now()->toDateString(),
                'end_date'        => Carbon::now()->addYear()->toDateString(),
                'status'          => 'active',
                'approved_by'     => auth()->id(),
                'approved_at'     => now(),
            ]);

            // 5. Update status pengajuan
            $pending->update([
                'status'      => 'approved',
                'reviewed_by' => auth()->id(),
                'reviewed_at' => now(),
            ]);

            // 6. Catat Log Aktivitas
            ActivityLogService::log('approve', 'organization_registrations', "Menyetujui pendaftaran organisasi: {$org->nama}", $pending);
        });

        if ($alreadyHandled) {
            return back()->with('error', 'Pendaftaran ini sudah diproses sebelumnya.');
        }

        return back()->with('success', 'Pendaftaran Ormawa & Akun Admin berhasil disetujui dan diaktifkan!');
    }

    /**
     * Tolak Pengajuan Pendaftaran Ormawa
     */
    public function reject(Request $request, $id)
    {
        $this->authorizeSuperAdmin();

        $pending = OrganizationRegistration::findOrFail($id);
        if ($pending->status !== 'pending') {
            return back()->with('error', 'Hanya pendaftaran dengan status pending yang dapat ditolak.');
        }
        
        $alasan = $request->input('alasan_penolakan', $request->input('rejection_reason', 'Pengajuan pendaftaran tidak memenuhi kriteria dan persyaratan.'));

        $pending->update([
            'status'           => 'rejected',
            'rejection_reason' => $alasan,
            'reviewed_by'      => auth()->id(),
            'reviewed_at'      => now(),
        ]);

        ActivityLogService::log('reject', 'organization_registrations', "Menolak pendaftaran: {$pending->organization_name}. Alasan: {$alasan}", $pending);

        return back()->with('success', 'Pengajuan pendaftaran Ormawa berhasil ditolak.');
    }
}
