<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

class ResetUserPasswordCommand extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'user:reset-password {email : Email pengguna} {password? : Kata sandi baru}';

    /**
     * The console command description.
     */
    protected $description = 'Mereset kata sandi akun pengguna untuk keperluan pengembangan lokal';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if (app()->isProduction()) {
            $this->error('Perintah ini dilarang dijalankan pada lingkungan production.');
            return Command::FAILURE;
        }

        $email = $this->argument('email');
        $password = $this->argument('password') ?: $this->secret('Masukkan kata sandi baru (minimal 8 karakter)');

        if (empty($password) || strlen((string) $password) < 8) {
            $this->error('Kata sandi baru minimal 8 karakter.');
            return Command::FAILURE;
        }

        $user = User::where('email', $email)->first();
        if (!$user) {
            $this->error("Pengguna dengan email '{$email}' tidak ditemukan.");
            return Command::FAILURE;
        }

        $user->password = Hash::make($password);
        $user->save();
        $user->tokens()->delete();

        $this->info("Berhasil! Kata sandi akun {$email} telah diperbarui dan seluruh token aktif telah dicabut.");
        return Command::SUCCESS;
    }
}
