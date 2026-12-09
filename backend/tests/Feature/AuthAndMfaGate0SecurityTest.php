<?php

use App\Models\Organization;
use App\Models\User;
use App\Services\TotpService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;

beforeEach(function () {
    Cache::flush();

    $this->activeOrg = Organization::create([
        'nama' => 'HMIF Auth Gate 0',
        'jenis' => 'HMPS',
        'subdomain' => 'hmif-auth-g0',
        'status' => 'active',
    ]);

    $this->inactiveOrg = Organization::create([
        'nama' => 'UKM Suspended Auth Gate 0',
        'jenis' => 'UKM',
        'subdomain' => 'ukm-suspended-g0',
        'status' => 'inactive',
    ]);

    $this->mfaAdmin = User::factory()->create([
        'name' => 'Admin MFA Protected',
        'email' => 'mfa-admin-g0@iti.ac.id',
        'password' => Hash::make('StrongPass123!'),
        'organization_id' => $this->activeOrg->id,
        'status' => 'active',
        'two_factor_secret' => TotpService::generateSecret(),
        'two_factor_recovery_codes' => TotpService::hashRecoveryCodes(TotpService::generateRecoveryCodes(8)),
        'two_factor_confirmed_at' => now(),
    ]);
    $this->mfaAdmin->assignRole('Admin Organisasi');

    $this->inactiveOrgAdmin = User::factory()->create([
        'name' => 'Suspended Org Admin',
        'email' => 'suspended-admin-g0@iti.ac.id',
        'password' => Hash::make('StrongPass123!'),
        'organization_id' => $this->inactiveOrg->id,
        'status' => 'active',
    ]);
    $this->inactiveOrgAdmin->assignRole('Admin Organisasi');
});

test('AUD-C03: legacy Breeze web login cannot bypass active MFA', function () {
    $response = $this->post('/login', [
        'email' => $this->mfaAdmin->email,
        'password' => 'StrongPass123!',
    ]);

    $response->assertSessionHasErrors('email');
    $this->assertGuest();
});

test('AUD-C03: legacy Breeze web login and authenticated web routes block inactive organization users', function () {
    $loginRes = $this->post('/login', [
        'email' => $this->inactiveOrgAdmin->email,
        'password' => 'StrongPass123!',
    ]);
    $loginRes->assertSessionHasErrors('email');
    $this->assertGuest();

    // Even if session exists, active.org middleware blocks web routes
    $this->actingAs($this->inactiveOrgAdmin)
        ->get('/dashboard')
        ->assertStatus(403);
});

test('AUD-C08: active MFA cannot be silently disabled or overwritten via POST /api/mfa/setup without password', function () {
    $originalSecret = $this->mfaAdmin->two_factor_secret;
    $originalConfirmedAt = $this->mfaAdmin->two_factor_confirmed_at;

    // Attempt without password -> 422
    $this->actingAs($this->mfaAdmin, 'sanctum')
        ->postJson('/api/mfa/setup')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['password']);

    // Attempt with wrong password -> 422
    $this->actingAs($this->mfaAdmin->fresh(), 'sanctum')
        ->postJson('/api/mfa/setup', ['password' => 'WrongPass999!'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['password']);

    // Active MFA in DB remains completely intact
    $fresh = $this->mfaAdmin->fresh();
    expect($fresh->hasTwoFactorEnabled())->toBeTrue();
    expect($fresh->two_factor_secret)->toBe($originalSecret);
    expect($fresh->two_factor_confirmed_at->toIso8601String())->toBe($originalConfirmedAt->toIso8601String());

    // Even when password IS provided, abandoning setup before confirmMfa must NOT disable active MFA
    $this->actingAs($fresh, 'sanctum')
        ->postJson('/api/mfa/setup', ['password' => 'StrongPass123!'])
        ->assertStatus(200);

    $afterPending = $this->mfaAdmin->fresh();
    expect($afterPending->hasTwoFactorEnabled())->toBeTrue();
    expect($afterPending->two_factor_secret)->toBe($originalSecret);
});

test('AUD-H19: POST /api/mfa/setup never leaks current_otp even when APP_DEBUG is true', function () {
    config(['app.debug' => true]);

    $freshUser = User::factory()->create([
        'organization_id' => $this->activeOrg->id,
        'status' => 'active',
        'password' => Hash::make('StrongPass123!'),
    ]);
    $freshUser->assignRole('Editor');

    $res = $this->actingAs($freshUser, 'sanctum')
        ->postJson('/api/mfa/setup');

    $res->assertStatus(200);
    expect($res->json())->not->toHaveKey('current_otp');
});

test('AUD-M03: MFA disable and recovery code regeneration enforce password and revoke other tokens', function () {
    $otherToken = $this->mfaAdmin->createToken('other-device')->plainTextToken;
    $currentToken = $this->mfaAdmin->createToken('current-device')->plainTextToken;

    // Wrong password rejected on recovery code regeneration
    $this->withHeader('Authorization', "Bearer {$currentToken}")
        ->postJson('/api/mfa/recovery-codes', ['password' => 'WrongPass123'])
        ->assertStatus(422);

    // Valid password regenerates 8 recovery codes
    $regenRes = $this->withHeader('Authorization', "Bearer {$currentToken}")
        ->postJson('/api/mfa/recovery-codes', ['password' => 'StrongPass123!']);
    $regenRes->assertStatus(200);
    expect($regenRes->json('recovery_codes'))->toHaveCount(8);

    // Wrong password rejected on disable
    $this->withHeader('Authorization', "Bearer {$currentToken}")
        ->postJson('/api/mfa/disable', ['password' => 'WrongPass123'])
        ->assertStatus(422);
    expect($this->mfaAdmin->fresh()->hasTwoFactorEnabled())->toBeTrue();

    // Valid password disables MFA and revokes other tokens
    $this->withHeader('Authorization', "Bearer {$currentToken}")
        ->postJson('/api/mfa/disable', ['password' => 'StrongPass123!'])
        ->assertStatus(200);

    expect($this->mfaAdmin->fresh()->hasTwoFactorEnabled())->toBeFalse();
    expect($this->mfaAdmin->tokens()->count())->toBe(1);
});

test('AUD-M03: MFA challenge ticket is invalidated after 5 failed attempts', function () {
    $loginRes = $this->postJson('/api/login', [
        'email' => $this->mfaAdmin->email,
        'password' => 'StrongPass123!',
    ]);
    $loginRes->assertStatus(200);
    $mfaToken = $loginRes->json('mfa_token');

    expect(Cache::has('mfa_pending_' . $mfaToken))->toBeTrue();

    // Simulate distributed IP guesses to prove per-ticket invalidation works independently of IP throttling
    for ($i = 1; $i <= 5; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])
            ->postJson('/api/mfa/verify', [
                'mfa_token' => $mfaToken,
                'code' => '00000' . $i,
            ])->assertStatus(422);
    }

    expect(Cache::has('mfa_pending_' . $mfaToken))->toBeFalse();
});

test('AUD-M03: web password update and reset revoke existing Sanctum API tokens', function () {
    $user = User::factory()->create([
        'organization_id' => $this->activeOrg->id,
        'status' => 'active',
        'password' => Hash::make('StrongPass123!'),
    ]);
    $user->assignRole('Editor');
    $user->createToken('api-device-1');
    expect($user->tokens()->count())->toBe(1);

    // Web password update revokes PATs
    $this->actingAs($user)->put('/password', [
        'current_password' => 'StrongPass123!',
        'password' => 'UpdatedPass456!',
        'password_confirmation' => 'UpdatedPass456!',
    ])->assertRedirect();

    expect($user->fresh()->tokens()->count())->toBe(0);

    // Create another token, then web password reset revokes PATs
    $user->createToken('api-device-2');
    $resetToken = Password::createToken($user);

    $this->app['auth']->forgetGuards();
    $this->post('/reset-password', [
        'token' => $resetToken,
        'email' => $user->email,
        'password' => 'ResetPass789!',
        'password_confirmation' => 'ResetPass789!',
    ])->assertRedirect('/login');

    expect($user->fresh()->tokens()->count())->toBe(0);
});

test('AUD-M03: API password change enforces Password::defaults() rejecting weak numeric-only password', function () {
    $user = User::factory()->create([
        'organization_id' => $this->activeOrg->id,
        'status' => 'active',
        'password' => Hash::make('StrongPass123!'),
    ]);
    $user->assignRole('Editor');

    $this->actingAs($user, 'sanctum')
        ->putJson('/api/password', [
            'current_password' => 'StrongPass123!',
            'password' => '11111111',
            'password_confirmation' => '11111111',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['password']);
});
